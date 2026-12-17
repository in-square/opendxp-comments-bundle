<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Service;

use Carbon\Carbon;
use Doctrine\DBAL\Connection;
use DomainException;
use InSquare\OpendxpCommentsBundle\Installer;
use InSquare\OpendxpCommentsBundle\Model\AdminActor;
use InSquare\OpendxpCommentsBundle\Subject\CommentSubjectResolver;
use InvalidArgumentException;
use OpenDxp\Model\DataObject\Concrete;
use OpenDxp\Model\DataObject\Service as DataObjectService;
use RuntimeException;

final class CommentService
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    public function __construct(
        private readonly Connection $connection,
        private readonly CommentsConfig $commentsConfig,
        private readonly CommentRepository $commentRepository,
        private readonly CommentFieldAccessor $fieldAccessor,
        private readonly CommentNotificationService $notificationService,
        private readonly CommentSubjectResolver $subjects,
    ) {
    }

    public function create(
        Concrete $subject,
        string $locale,
        string $authorName,
        ?string $authorEmail,
        string $authorType,
        bool $subscribeToReplies,
        string $content,
        ?int $parentId = null,
        ?string $authorId = null,
    ): Concrete {
        if (!in_array($authorType, ['guest', 'user'], true)) {
            throw new InvalidArgumentException('Invalid comment author type.');
        }

        $locale = trim($locale);
        $authorName = trim($authorName);
        $authorEmail = null === $authorEmail ? null : trim($authorEmail);
        $authorEmail = '' === $authorEmail ? null : $authorEmail;
        $content = $this->validatedContent($content);
        $this->validateAuthor($authorName, $authorEmail, $authorType, $authorId);

        if (null === $subject->getId() || !$this->isEnabledForObject($subject)
            || !preg_match('/^[a-zA-Z0-9_-]{1,32}$/D', $locale)
            || !$this->subjects->isPubliclyAvailable($subject, $locale)) {
            throw new DomainException('The comment subject is not available.');
        }

        $requiresModeration = $this->commentsConfig->requiresModeration($authorType);
        $comment = $this->connection->transactional(function () use (
            $subject, $locale, $authorName, $authorEmail, $authorType, $content,
            $subscribeToReplies, $parentId, $authorId, $requiresModeration,
        ): Concrete {
            $parent = null;

            if (null !== $parentId) {
                if (!$this->commentsConfig->allowsReplies((string) $subject->getClassName())) {
                    throw new DomainException('Replies are disabled.');
                }

                $parent = $this->lockedComment($parentId);

                if (null === $this->commentRepository->publicComment($subject, $locale, $parentId)) {
                    throw new DomainException('The parent comment is not available.');
                }

                // Every reply inherits the language of its discussion, even in a shared discussion.
                $locale = $this->fieldAccessor->getString($parent, 'locale');
            }

            return $this->saveNewComment(
                $subject,
                $parent,
                $locale,
                $authorName,
                $authorEmail,
                $authorType,
                $content,
                $requiresModeration ? self::STATUS_PENDING : self::STATUS_APPROVED,
                !$requiresModeration,
                $subscribeToReplies && null !== $authorEmail,
                $authorId,
            );
        });

        if ($requiresModeration) {
            if ($this->commentsConfig->shouldNotifyAdmins()) {
                $this->notificationService->dispatch((int) $comment->getId(), 'pending');
            }
        } else {
            $this->dispatchPublication($comment);
        }

        return $comment;
    }

    /** @return array{reply: Concrete, auto_published_parent: bool} */
    public function addAdminReply(
        int $commentId,
        string $content,
        AdminActor $adminActor,
        bool $allowParentAutoPublish = true,
    ): array {
        $content = $this->validatedContent($content);
        $name = $this->commentsConfig->adminSignature() ?? $adminActor->displayName;
        $this->validateAuthor($name, null, 'admin', null);

        [$reply, $parent, $parentPublished] = $this->connection->transactional(
            function () use ($commentId, $content, $adminActor, $name, $allowParentAutoPublish): array {
                $parent = $this->lockedComment($commentId);
                $subject = $this->fieldAccessor->getObjectRelation($parent, 'subject');

                if (null === $subject || !$this->isEnabledForObject($subject)) {
                    throw new DomainException('The comment subject is not available.');
                }

                $locale = $this->fieldAccessor->getString($parent, 'locale');
                $parentPublished = $allowParentAutoPublish && $this->shouldPublishParent($parent)
                    && $this->publish($parent);

                if (null === $this->commentRepository->publicComment($subject, $locale, $commentId)) {
                    throw new DomainException('The parent comment is not public.');
                }

                $reply = $this->saveNewComment(
                    $subject,
                    $parent,
                    $locale,
                    $name,
                    null,
                    'admin',
                    $content,
                    self::STATUS_APPROVED,
                    true,
                    false,
                    adminUserId: (string) $adminActor->id,
                );

                return [$reply, $parent, $parentPublished];
            },
        );

        if ($parentPublished) {
            $this->dispatchPublication($parent);
        }

        $this->dispatchPublication($reply);

        return ['reply' => $reply, 'auto_published_parent' => $parentPublished];
    }

    public function isEnabledForObject(Concrete $object): bool
    {
        return $this->commentsConfig->isEnabledForClass((string) $object->getClassName());
    }

    private function saveNewComment(
        Concrete $subject,
        ?Concrete $parent,
        string $locale,
        string $authorName,
        ?string $authorEmail,
        string $authorType,
        string $content,
        string $status,
        bool $published,
        bool $subscribeToReplies,
        ?string $authorId = null,
        ?string $adminUserId = null,
    ): Concrete {
        $class = 'OpenDxp\\Model\\DataObject\\' . Installer::COMMENT_CLASS_NAME;

        if (!class_exists($class)) {
            throw new RuntimeException('Install the Comments bundle before creating comments.');
        }

        /** @var Concrete $comment */
        $comment = new $class();

        if (Installer::COMMENT_CLASS_ID !== $comment->getClassId()) {
            throw new RuntimeException('A different Comment class already exists.');
        }

        $now = Carbon::now();
        $path = sprintf(
            '%s/%s/%s/comment',
            rtrim($this->commentsConfig->getCommentsRootPath(), '/'),
            $subject->getClassId(),
            $now->format('Y/m/d'),
        );
        $folder = DataObjectService::createFolderByPath($path);

        if (null === $folder) {
            throw new RuntimeException('Unable to create the comments folder.');
        }

        $comment->setParent($folder);
        $comment->setKey('comment-' . bin2hex(random_bytes(16)));
        $comment->setPublished($published);

        foreach ([
            'subject' => $subject,
            'parentComment' => $parent,
            'locale' => $locale,
            'authorName' => $authorName,
            'authorEmail' => $authorEmail,
            'authorType' => $authorType,
            'authorId' => $authorId,
            'adminUserId' => $adminUserId,
            'content' => $content,
            'moderationStatus' => $status,
            'publishedAt' => null,
            'subscribeToReplies' => $subscribeToReplies,
        ] as $field => $value) {
            $this->fieldAccessor->setField($comment, $field, $value);
        }

        return $comment->save();
    }

    private function lockedComment(int $id): Concrete
    {
        return $this->commentRepository->lockComment($id) ?? throw new DomainException('The comment is not available.');
    }

    private function shouldPublishParent(Concrete $parent): bool
    {
        return $this->commentsConfig->shouldAutoPublishParentOnAdminReply()
            && self::STATUS_PENDING === $this->fieldAccessor->getString($parent, 'moderationStatus');
    }

    private function publish(Concrete $comment): bool
    {
        if ($comment->isPublished() && self::STATUS_APPROVED === $this->fieldAccessor->getString($comment, 'moderationStatus')) {
            return false;
        }

        $this->fieldAccessor->setField($comment, 'moderationStatus', self::STATUS_APPROVED);
        $comment->setPublished(true)->save();

        return true;
    }

    private function dispatchPublication(Concrete $comment): void
    {
        $this->notificationService->dispatch((int) $comment->getId(), 'publication');
    }

    private function validatedContent(string $content): string
    {
        $content = trim($content);

        if ('' === $content || !mb_check_encoding($content, 'UTF-8')
            || mb_strlen($content) > $this->commentsConfig->maxContentLength()) {
            throw new InvalidArgumentException('Invalid comment content.');
        }

        return $content;
    }

    private function validateAuthor(string $name, ?string $email, string $type, ?string $id): void
    {
        if ('' === $name || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 190) {
            throw new InvalidArgumentException('Invalid author name.');
        }

        if ((null === $email && 'guest' === $type)
            || (null !== $email && (strlen($email) > 255 || false === filter_var($email, FILTER_VALIDATE_EMAIL)))) {
            throw new InvalidArgumentException('Invalid author email.');
        }

        if (null !== $id && (!mb_check_encoding($id, 'UTF-8') || mb_strlen($id) > 190)) {
            throw new InvalidArgumentException('Invalid author account ID.');
        }
    }
}
