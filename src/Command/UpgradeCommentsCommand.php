<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Command;

use Carbon\Carbon;
use Doctrine\DBAL\Connection;
use InSquare\OpendxpCommentsBundle\Installer;
use InSquare\OpendxpCommentsBundle\Service\CommentFieldAccessor;
use InSquare\OpendxpCommentsBundle\Service\CommentRepository;
use InSquare\OpendxpCommentsBundle\Service\CommentService;
use OpenDxp\Cache\RuntimeCache;
use OpenDxp\Model\DataObject;
use OpenDxp\Model\DataObject\Concrete;
use OpenDxp\Model\Version;
use OpenDxp\Tool;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'insquare:comments:upgrade', description: 'Upgrade an existing InSquare Comment class without removing legacy fields.')]
final class UpgradeCommentsCommand extends Command
{
    private const BATCH_SIZE = 100;

    public function __construct(
        private readonly Installer $installer,
        private readonly Connection $connection,
        private readonly CommentRepository $comments,
        private readonly CommentFieldAccessor $fields,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('legacy-locale', InputArgument::REQUIRED, 'The language to assign to existing comments.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $locale = (string) $input->getArgument('legacy-locale');
        $languages = Tool::getValidLanguages();

        if (!preg_match('/^[a-zA-Z]{2,8}(?:[-_][a-zA-Z0-9]{1,8}){0,3}$/D', $locale)
            || strlen($locale) > 32 || ([] !== $languages && !in_array($locale, $languages, true))) {
            $output->writeln('<error>Provide a valid locale, for example pl or en_GB.</error>');

            return Command::INVALID;
        }

        $class = $this->installer->ensureCommentClass(true);
        $this->installer->ensureConfiguration();

        if (null === $class->getFieldDefinition('targetObjectId')) {
            $output->writeln('The Comment class already uses the new model.');

            return Command::SUCCESS;
        }

        $converted = 0;
        $missingSubject = 0;
        $lastId = 0;
        $runtimeCacheEnabled = RuntimeCache::isEnabled();
        RuntimeCache::disable();

        try {
            do {
                $ids = $this->connection->fetchFirstColumn(
                    'SELECT oo_id FROM object_query_' . Installer::COMMENT_CLASS_ID
                    . ' WHERE moderationStatus IS NULL AND oo_id > ? ORDER BY oo_id LIMIT ' . self::BATCH_SIZE,
                    [$lastId],
                );

                foreach ($ids as $id) {
                    $lastId = (int) $id;
                    $comment = $this->comments->findById($lastId, true);

                    if (null === $comment) {
                        continue;
                    }

                    $subject = $this->resolveSubject($comment);
                    $this->migrateComment($comment, $subject, $locale);
                    ++$converted;
                    $missingSubject += null === $subject ? 1 : 0;
                }
            } while (self::BATCH_SIZE === count($ids));
        } finally {
            if ($runtimeCacheEnabled) {
                RuntimeCache::enable();
            }
        }

        $output->writeln(sprintf('Migrated %d comments, including %d without a valid subject.', $converted, $missingSubject));

        return Command::SUCCESS;
    }

    private function resolveSubject(Concrete $comment): ?Concrete
    {
        $subject = DataObject::getById((int) $this->fields->getString($comment, 'targetObjectId'));

        return $subject instanceof Concrete
            && $subject->getClassId() === $this->fields->getString($comment, 'targetClassId')
            ? $subject
            : null;
    }

    private function migrateComment(Concrete $comment, ?Concrete $subject, string $locale): void
    {
        $oldStatus = $this->fields->getString($comment, 'status');
        $status = match ($oldStatus) {
            'published' => CommentService::STATUS_APPROVED,
            'rejected' => CommentService::STATUS_REJECTED,
            default => CommentService::STATUS_PENDING,
        };
        $isAdmin = (bool) $this->fields->getField($comment, 'isAdminAnswer');

        $this->fields->setField($comment, 'subject', $subject);
        $this->fields->setField($comment, 'locale', $locale);
        $this->fields->setField($comment, 'authorName', $this->fields->getString($comment, 'username'));
        $this->fields->setField($comment, 'authorEmail', $isAdmin ? null : $this->fields->getNullableString($comment, 'email'));
        $this->fields->setField($comment, 'authorType', $isAdmin ? 'admin' : 'guest');
        $this->fields->setField($comment, 'moderationStatus', $status);
        $this->fields->setField($comment, 'subscribeToReplies', false);

        if (CommentService::STATUS_APPROVED === $status && null === $this->fields->getField($comment, 'publishedAt')) {
            $this->fields->setField($comment, 'publishedAt', Carbon::createFromTimestamp($comment->getCreationDate() ?? time()));
        }

        $comment->setPublished(CommentService::STATUS_APPROVED === $status && $comment->isPublished());
        // Legacy imports may contain incomplete historical records. Preserve them for moderation.
        $comment->setOmitMandatoryCheck(true);
        Version::withDisabledVersioning(static fn () => $comment->save());
    }
}
