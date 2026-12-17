<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\MessageHandler;

use Carbon\Carbon;
use Doctrine\DBAL\Connection;
use InSquare\OpendxpCommentsBundle\Message\CommentNotification;
use InSquare\OpendxpCommentsBundle\Service\CommentFieldAccessor;
use InSquare\OpendxpCommentsBundle\Service\CommentNotificationService;
use InSquare\OpendxpCommentsBundle\Service\CommentRepository;
use InSquare\OpendxpCommentsBundle\Service\CommentsConfig;
use InSquare\OpendxpCommentsBundle\Service\WebsiteSettingsService;
use InSquare\OpendxpCommentsBundle\Subject\CommentSubjectResolver;
use OpenDxp\Cache\RuntimeCache;
use OpenDxp\Mail;
use OpenDxp\Model\DataObject\Concrete;
use OpenDxp\Model\Document\Email;
use OpenDxp\Model\Version;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsMessageHandler]
final readonly class CommentNotificationHandler
{
    private const PUBLICATION_BATCH_SIZE = 50;

    public function __construct(
        private CommentRepository $repository,
        private CommentFieldAccessor $fields,
        private WebsiteSettingsService $settings,
        private CommentsConfig $config,
        private CommentSubjectResolver $subjects,
        private UrlGeneratorInterface $urls,
        private UriSigner $signer,
        private LoggerInterface $logger,
        private Connection $connection,
        private CommentNotificationService $notifications,
    ) {
    }

    public function __invoke(CommentNotification $notification): void
    {
        $comment = $this->repository->findById($notification->commentId, true);

        if (!$comment instanceof Concrete) {
            return;
        }

        $type = $notification->type;
        $locale = $this->fields->getString($comment, 'locale');

        if ('publication' === $type) {
            $this->notifyNewlyVisibleComments($comment, $locale);

            return;
        }

        $parameters = [
            'commentId' => $comment->getId(),
            'authorName' => $this->fields->getString($comment, 'authorName'),
            'content' => $this->fields->getString($comment, 'content'),
            'locale' => $locale,
        ];

        if ('pending' === $type) {
            if (!$this->config->shouldNotifyAdmins() || 'pending' !== $this->fields->getString($comment, 'moderationStatus')) {
                return;
            }

            $emails = $this->settings->getAdminEmails();

            if ([] === $emails) {
                $this->logger->debug('Comment notification has no configured administrator recipients.');

                return;
            }

            $parameters['adminPath'] = '/admin/login/deeplink?object_' . $comment->getId() . '_object';
            $this->send($type, $emails, $parameters);

            return;
        }

        $subject = $this->fields->getField($comment, 'subject');

        if (!$subject instanceof Concrete
            || !$this->subjects->isPubliclyAvailable($subject, $locale)
            || null === $this->repository->publicComment($subject, $locale, (int) $comment->getId())) {
            return;
        }

        $parameters['commentUrl'] = $this->urls->generate('insquare_opendxp_comments_focus', [
            'objectId' => $subject->getId(),
            'commentId' => $comment->getId(),
            'locale' => $locale,
        ], UrlGeneratorInterface::ABSOLUTE_URL);

        if ('published' === $type && 'admin' !== $this->fields->getString($comment, 'authorType')) {
            $email = $this->email($comment);

            if (null !== $email) {
                $this->send($type, [$email], $parameters);
            }

            return;
        }

        if ('reply' !== $type) {
            return;
        }

        $parent = $this->fields->getField($comment, 'parentComment');

        if (!$parent instanceof Concrete) {
            return;
        }

        $parent = $this->repository->findById((int) $parent->getId(), true);

        if (null === $parent || !$this->fields->getField($parent, 'subscribeToReplies')) {
            return;
        }

        $email = $this->email($parent);

        if (null === $email || 0 === strcasecmp($email, $this->email($comment) ?? '')) {
            return;
        }

        $parameters['unsubscribeUrl'] = $this->signer->sign($this->urls->generate(
            'insquare_opendxp_comments_unsubscribe',
            ['commentId' => $parent->getId()],
            UrlGeneratorInterface::ABSOLUTE_URL,
        ));
        $this->send($type, [$email], $parameters);
    }

    private function notifyNewlyVisibleComments(Concrete $root, string $locale): void
    {
        $subject = $this->fields->getObjectRelation($root, 'subject');

        if (!$subject instanceof Concrete) {
            return;
        }

        $runtimeCacheEnabled = RuntimeCache::isEnabled();
        RuntimeCache::disable();

        try {
            $this->notifyInBatches($subject, $locale, (int) $root->getId());
        } finally {
            if ($runtimeCacheEnabled) {
                RuntimeCache::enable();
            }
        }
    }

    private function notifyInBatches(Concrete $subject, string $locale, int $rootId): void
    {
        $afterId = 0;
        do {
            $ids = $this->repository->visibleUnstampedInSubtree(
                $subject,
                $locale,
                $rootId,
                $afterId,
                self::PUBLICATION_BATCH_SIZE,
            );

            foreach ($ids as $id) {
                $afterId = $id;
                $notifications = $this->connection->transactional(function () use ($subject, $locale, $id): array {
                    $comment = $this->repository->lockComment($id);

                    if (null === $comment
                        || null !== $this->fields->getField($comment, 'publishedAt')
                        || null === $this->repository->publicComment($subject, $locale, $id)) {
                        return [];
                    }

                    $this->fields->setField($comment, 'publishedAt', Carbon::now());
                    Version::withDisabledVersioning(static fn () => $comment->save());

                    $types = 'admin' === $this->fields->getString($comment, 'authorType') ? [] : ['published'];

                    if (null !== $this->fields->getObjectRelation($comment, 'parentComment')) {
                        $types[] = 'reply';
                    }

                    return $types;
                });

                foreach ($notifications as $type) {
                    $this->notifications->dispatch($id, $type);
                }
            }
        } while (self::PUBLICATION_BATCH_SIZE === count($ids));
    }

    private function email(Concrete $comment): ?string
    {
        $email = $this->fields->getNullableString($comment, 'authorEmail');

        return null !== $email && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** @param list<string> $emails */
    private function send(string $type, array $emails, array $parameters): void
    {
        $path = $this->settings->getEmailDocumentPath($type);
        $document = null !== $path ? Email::getByPath($path) : null;

        if (!$document instanceof Email) {
            $this->logger->debug('Comment notification has no configured email document.', ['notificationType' => $type]);

            return;
        }

        foreach ($emails as $email) {
            (new Mail())
                ->clearRecipients()
                ->setDocument($document)
                ->setParams($parameters)
                ->addTo($email)
                ->send();
        }
    }
}
