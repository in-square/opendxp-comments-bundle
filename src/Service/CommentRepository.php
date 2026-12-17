<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Service;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use InSquare\OpendxpCommentsBundle\Installer;
use InSquare\OpendxpCommentsBundle\Subject\CommentSubjectResolver;
use InvalidArgumentException;
use OpenDxp\Model\DataObject;
use OpenDxp\Model\DataObject\ClassDefinition;
use OpenDxp\Model\DataObject\Concrete;

final class CommentRepository
{
    private const VIEW = 'object_' . Installer::COMMENT_CLASS_ID;
    private const PUBLIC_COLUMNS = 'c.oo_id AS id, c.parentComment__id AS parentId, c.authorName, c.authorType,
        c.content, c.locale, c.creationDate, c.publishedAt';
    private const PUBLIC_STATE = "c.published = 1 AND c.moderationStatus = 'approved'
        AND c.subject__type = 'object' AND c.type = 'object'";

    public function __construct(
        private readonly Connection $connection,
        private readonly CommentsConfig $config,
        private readonly CommentSubjectResolver $subjects,
    ) {
    }

    public function findById(int $id, bool $force = false): ?Concrete
    {
        $object = DataObject::getById($id, ['force' => $force]);

        return $object instanceof Concrete && Installer::COMMENT_CLASS_ID === $object->getClassId() ? $object : null;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function publicPage(
        Concrete $subject,
        string $locale,
        ?int $parentId,
        bool $rootsOnly,
        int $page,
        int $limit,
        string $order,
    ): array {
        if (!$this->isPublicSubject($subject, $locale)) {
            return ['items' => [], 'total' => 0];
        }

        $params = ['subjectId' => (int) $subject->getId()];
        $where = self::PUBLIC_STATE . ' AND c.subject__id = :subjectId';

        if (!$this->config->sharedDiscussion()) {
            $where .= ' AND c.locale = :locale';
            $params['locale'] = $locale;
        }

        $cte = '';
        $from = ' FROM ' . self::VIEW . ' c';

        if (null !== $parentId) {
            $params['parentId'] = $parentId;
            $seed = $where . ' AND c.oo_id = :parentId';
            // Check the whole parent chain and select only immediate children of the same thread.
            $cte = $this->ancestorCte($seed);
            $where = self::PUBLIC_STATE . " AND c.parentComment__type = 'object'
                AND EXISTS (SELECT 1 FROM chain WHERE parentId IS NULL)
                AND c.parentComment__id = :childParentId
                AND EXISTS (SELECT 1 FROM chain WHERE id = c.parentComment__id
                    AND subjectId = c.subject__id AND locale = c.locale)";
            $params['childParentId'] = $parentId;
        } elseif ($rootsOnly) {
            $where .= ' AND c.parentComment__id IS NULL';
        } else {
            // Start at public roots. A reply is reachable only through public ancestors.
            $view = self::VIEW;
            $cte = <<<SQL
                WITH RECURSIVE visible (id, subjectId, locale) AS (
                    SELECT c.oo_id, c.subject__id, c.locale FROM $view c
                    WHERE $where AND c.parentComment__id IS NULL
                    UNION DISTINCT
                    SELECT c.oo_id, c.subject__id, c.locale FROM $view c
                    JOIN visible v ON v.id = c.parentComment__id AND v.subjectId = c.subject__id AND v.locale = c.locale
                    WHERE c.parentComment__type = 'object' AND
                SQL;
            $cte .= ' ' . self::PUBLIC_STATE . ') ';
            $from .= ' JOIN visible v ON v.id = c.oo_id';
            $where = '1 = 1';
        }

        $direction = 'asc' === strtolower($order) ? 'ASC' : 'DESC';
        $where = $from . ' WHERE ' . $where;
        $total = (int) $this->connection->fetchOne($cte . 'SELECT COUNT(*)' . $where, $params);
        $items = $total > 0
            ? $this->connection->fetchAllAssociative($cte . 'SELECT ' . self::PUBLIC_COLUMNS . $where
                . " ORDER BY c.creationDate $direction, c.oo_id $direction" . $this->limit($page, $limit), $params)
            : [];

        return ['items' => array_map($this->publicRow(...), $items), 'total' => $total];
    }

    /** @return list<int> */
    public function publicPath(Concrete $subject, string $locale, int $id): array
    {
        if (!$this->isPublicSubject($subject, $locale)) {
            return [];
        }

        [$cte, $params] = $this->focusQuery($subject, $locale, $id);
        $rows = $this->connection->fetchAllAssociative($cte . 'SELECT id, parentId FROM chain', $params);
        $parents = [];

        foreach ($rows as $row) {
            $parents[(int) $row['id']] = null === $row['parentId'] ? null : (int) $row['parentId'];
        }

        $path = [];

        while (null !== $id && array_key_exists($id, $parents)) {
            $path[] = $id;
            $parentId = $parents[$id];
            unset($parents[$id]);
            $id = $parentId;
        }

        return null === $id ? array_reverse($path) : [];
    }

    /** @return array<string, mixed>|null */
    public function publicComment(Concrete $subject, string $locale, int $id): ?array
    {
        if (!$this->isPublicSubject($subject, $locale)) {
            return null;
        }

        [$cte, $params] = $this->focusQuery($subject, $locale, $id);
        $params['focusId'] = $id;
        $row = $this->connection->fetchAssociative(
            $cte . 'SELECT ' . self::PUBLIC_COLUMNS . ' FROM ' . self::VIEW . ' c WHERE c.oo_id = :focusId'
            . ' AND EXISTS (SELECT 1 FROM chain WHERE parentId IS NULL)',
            $params,
        );

        return false === $row ? null : $this->publicRow($row);
    }

    /** @return list<int> */
    public function visibleUnstampedInSubtree(Concrete $subject, string $locale, int $rootId, int $afterId, int $limit): array
    {
        if (!$this->isPublicSubject($subject, $locale)) {
            return [];
        }

        [$cte, $params] = $this->focusQuery($subject, $locale, $rootId);
        $params['rootId'] = $rootId;
        $params['afterId'] = $afterId;
        $view = self::VIEW;
        $public = self::PUBLIC_STATE;
        $sql = <<<SQL
            , visible_subtree (id, subjectId, locale) AS (
                SELECT id, subjectId, locale FROM chain
                WHERE id = :rootId AND EXISTS (SELECT 1 FROM chain WHERE parentId IS NULL)
                UNION DISTINCT
                SELECT c.oo_id, c.subject__id, c.locale FROM $view c
                JOIN visible_subtree subtree ON subtree.id = c.parentComment__id
                    AND subtree.subjectId = c.subject__id AND subtree.locale = c.locale
                WHERE c.parentComment__type = 'object' AND $public
            )
            SELECT subtree.id FROM visible_subtree subtree
            JOIN $view c ON c.oo_id = subtree.id
            WHERE c.publishedAt IS NULL AND subtree.id > :afterId
            ORDER BY subtree.id
            SQL;

        return array_map(intval(...), $this->connection->fetchFirstColumn($cte . $sql . $this->limit(1, $limit), $params));
    }

    public function hasReplies(int $commentId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM object_query_' . Installer::COMMENT_CLASS_ID
            . " WHERE parentComment__id = ? AND parentComment__type = 'object' LIMIT 1 FOR UPDATE",
            [$commentId],
        );
    }

    public function lockComment(int $commentId): ?Concrete
    {
        $found = $this->connection->fetchOne('SELECT id FROM objects WHERE id = ? AND classId = ? FOR UPDATE', [
            $commentId,
            Installer::COMMENT_CLASS_ID,
        ]);

        return false === $found ? null : $this->findById($commentId, true);
    }

    private function hasSchema(): bool
    {
        $class = ClassDefinition::getByName(Installer::COMMENT_CLASS_NAME);

        return Installer::COMMENT_CLASS_ID === $class?->getId() && null !== $class->getFieldDefinition('moderationStatus');
    }

    private function isPublicSubject(Concrete $subject, string $locale): bool
    {
        return null !== $subject->getId() && $this->hasSchema()
            && $this->config->isEnabledForClass((string) $subject->getClassName())
            && $this->subjects->isPubliclyAvailable($subject, $locale);
    }

    /** @return array{string, array<string, int|string>} */
    private function focusQuery(Concrete $subject, string $locale, int $id): array
    {
        $where = self::PUBLIC_STATE . ' AND c.subject__id = :subjectId AND c.oo_id = :commentId';
        $params = ['subjectId' => (int) $subject->getId(), 'commentId' => $id];

        if (!$this->config->sharedDiscussion()) {
            $where .= ' AND c.locale = :locale';
            $params['locale'] = $locale;
        }

        return [$this->ancestorCte($where), $params];
    }

    private function ancestorCte(string $seed): string
    {
        $view = self::VIEW;
        $public = self::PUBLIC_STATE;

        return <<<SQL
            WITH RECURSIVE chain (id, parentId, parentType, subjectId, locale) AS (
                SELECT c.oo_id, c.parentComment__id, c.parentComment__type, c.subject__id, c.locale
                FROM $view c WHERE $seed
                UNION DISTINCT
                SELECT c.oo_id, c.parentComment__id, c.parentComment__type, c.subject__id, c.locale
                FROM $view c
                JOIN chain ON chain.parentId = c.oo_id AND chain.parentType = 'object'
                    AND chain.subjectId = c.subject__id AND chain.locale = c.locale
                WHERE $public
            )
            SQL . ' ';
    }

    private function limit(int $page, int $limit): string
    {
        if ($limit < 1 || $page < 1 || $page - 1 > intdiv(PHP_INT_MAX, $limit)) {
            throw new InvalidArgumentException('Invalid comment pagination.');
        }

        $offset = ($page - 1) * $limit;

        return sprintf(' LIMIT %d OFFSET %d', $limit, $offset);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function publicRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'parentId' => null === $row['parentId'] ? null : (int) $row['parentId'],
            'authorName' => (string) $row['authorName'],
            'authorType' => (string) $row['authorType'],
            'content' => (string) $row['content'],
            'locale' => (string) $row['locale'],
            'createdAt' => self::creationDate($row['creationDate']),
            'publishedAt' => null === $row['publishedAt'] ? null : (new DateTimeImmutable((string) $row['publishedAt']))->format(DATE_ATOM),
        ];
    }

    private static function creationDate(mixed $value): ?string
    {
        return null === $value ? null : gmdate(DATE_ATOM, (int) $value);
    }
}
