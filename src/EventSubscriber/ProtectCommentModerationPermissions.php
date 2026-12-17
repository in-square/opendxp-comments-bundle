<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\EventSubscriber;

use InSquare\OpendxpCommentsBundle\Installer;
use OpenDxp\Event\ElementEvents;
use OpenDxp\Event\Model\ElementEvent;
use OpenDxp\Model\DataObject\Concrete;
use OpenDxp\Model\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;

#[AsEventListener(event: ElementEvents::ELEMENT_PERMISSION_IS_ALLOWED, priority: PHP_INT_MIN)]
final readonly class ProtectCommentModerationPermissions
{
    private const PERMISSIONS = [
        'save' => 'insquare_comments_moderate',
        'publish' => 'insquare_comments_moderate',
        'unpublish' => 'insquare_comments_moderate',
        'delete' => 'insquare_comments_delete',
    ];

    public function __construct(private RequestStack $requests)
    {
    }

    public function __invoke(ElementEvent $event): void
    {
        $object = $event->getElement();
        $type = $event->getArgument('permissionType');

        if (!$object instanceof Concrete || Installer::COMMENT_CLASS_ID !== $object->getClassId()) {
            return;
        }

        $user = $event->getArgument('user');

        if ('list' === $type || 'view' === $type) {
            // The native grid includes field values for records with list permission.
            if (!$user instanceof User || !$user->isAllowed('insquare_comments_view')
                || ('list' === $type && $event->getArgument('isAllowed') && !$object->isAllowed('view', $user))) {
                $event->setArgument('isAllowed', false);
            }

            return;
        }

        $permission = self::PERMISSIONS[$type] ?? null;

        if (null === $permission) {
            return;
        }

        if ($user instanceof User && ($user->isAllowed($permission)
            || (in_array($type, ['save', 'publish'], true)
                && $user->isAllowed('insquare_comments_reply') && $this->isReplyPermissionCheck($object)))) {
            return;
        }

        $event->setArgument('isAllowed', false);
    }

    private function isReplyPermissionCheck(Concrete $object): bool
    {
        $request = $this->requests->getCurrentRequest();

        if (null === $request || (int) $request->attributes->get('commentId') !== $object->getId()) {
            return false;
        }

        // The reply route checks native save and publish rights on the parent.
        // The controller separately checks moderation rights before auto-publishing the parent itself.
        return 'insquare_opendxp_comments_admin_reply' === $request->attributes->get('_route');
    }
}
