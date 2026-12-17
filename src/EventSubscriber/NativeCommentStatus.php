<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\EventSubscriber;

use Doctrine\DBAL\Connection;
use DomainException;
use InSquare\OpendxpCommentsBundle\Installer;
use InSquare\OpendxpCommentsBundle\Service\CommentFieldAccessor;
use InSquare\OpendxpCommentsBundle\Service\CommentNotificationService;
use InSquare\OpendxpCommentsBundle\Service\CommentService;
use OpenDxp\Bundle\AdminBundle\Service\Admin\AdminUserContextInterface;
use OpenDxp\Event\DataObjectEvents;
use OpenDxp\Event\Model\DataObjectEvent;
use OpenDxp\Model\DataObject\Concrete;
use OpenDxp\Model\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class NativeCommentStatus
{
    private const PUBLICATION = 'insquareCommentsPublication';
    private const ADMIN_ROUTES = [
        'opendxp_admin_dataobject_dataobject_save',
        'opendxp_admin_dataobject_dataobject_update',
        'opendxp_admin_dataobject_dataobject_gridproxy',
    ];

    public function __construct(
        private RequestStack $requests,
        private AdminUserContextInterface $users,
        private Connection $connection,
        private CommentFieldAccessor $fields,
        private CommentNotificationService $notifications,
    ) {
    }

    #[AsEventListener(event: DataObjectEvents::PRE_UPDATE)]
    public function beforeUpdate(DataObjectEvent $event): void
    {
        $comment = $event->getObject();

        if (!$comment instanceof Concrete || Installer::COMMENT_CLASS_ID !== $comment->getClassId()
            || null === $comment->getId() || null === $comment->getClass()->getFieldDefinition('moderationStatus')
            || !in_array($this->requests->getCurrentRequest()?->attributes->get('_route'), self::ADMIN_ROUTES, true)) {
            return;
        }

        $status = $this->fields->getString($comment, 'moderationStatus');

        if (!in_array($status, [CommentService::STATUS_PENDING, CommentService::STATUS_APPROVED, CommentService::STATUS_REJECTED], true)) {
            throw new DomainException('Invalid comment moderation status.');
        }

        if ($event->getArguments()['saveVersionOnly'] ?? false) {
            return;
        }

        $previous = $this->connection->fetchAssociative(
            'SELECT moderationStatus, published FROM object_' . Installer::COMMENT_CLASS_ID . ' WHERE oo_id = ?',
            [$comment->getId()],
        );

        if (false === $previous) {
            return;
        }

        $approved = CommentService::STATUS_APPROVED === $status;
        $statusChanged = $status !== $previous['moderationStatus'];
        $publication = $statusChanged ? $approved : $comment->isPublished();

        if ($statusChanged || $publication !== (bool) $previous['published']) {
            $user = $this->users->getAdminUser();
            $permission = $publication ? 'publish' : 'unpublish';

            if (!$user instanceof User || !$user->isAllowed('insquare_comments_moderate')
                || !$comment->isAllowed($permission, $user)) {
                throw new AccessDeniedHttpException();
            }
        }

        if ($publication && !$approved) {
            throw new DomainException('Only approved comments can be published.');
        }

        $comment->setPublished($publication);

        if ($publication && (!$previous['published'] || CommentService::STATUS_APPROVED !== $previous['moderationStatus'])) {
            $event->setArgument(self::PUBLICATION, true);
        }
    }

    #[AsEventListener(event: DataObjectEvents::POST_UPDATE)]
    public function afterUpdate(DataObjectEvent $event): void
    {
        $comment = $event->getObject();

        if ($comment instanceof Concrete && ($event->getArguments()[self::PUBLICATION] ?? false) && $comment->isPublished()) {
            $this->notifications->dispatch((int) $comment->getId(), 'publication');
        }
    }
}
