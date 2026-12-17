<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\EventSubscriber;

use Doctrine\DBAL\Connection;
use DomainException;
use InSquare\OpendxpCommentsBundle\Installer;
use InSquare\OpendxpCommentsBundle\Service\CommentRepository;
use OpenDxp\Bundle\AdminBundle\Handler\DataObject\DeleteDataObject\DeleteDataObjectPayload;
use OpenDxp\Event\DataObjectEvents;
use OpenDxp\Event\Model\DataObjectEvent;
use OpenDxp\Model\DataObject\ClassDefinition\Data\ManyToOneRelation;
use OpenDxp\Model\DataObject\Concrete;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\KernelEvents;

#[AsEventListener(event: DataObjectEvents::PRE_DELETE)]
final readonly class ProtectCommentThreadOnDelete
{
    public function __construct(
        private CommentRepository $comments,
        private Connection $connection,
    ) {
    }

    public function __invoke(DataObjectEvent $event): void
    {
        $object = $event->getObject();

        if (!$object instanceof Concrete
            || Installer::COMMENT_CLASS_ID !== $object->getClassId()
            || null === $object->getId()
            || !$object->getClass()->getFieldDefinition('parentComment') instanceof ManyToOneRelation) {
            return;
        }

        if (!$this->connection->isTransactionActive()) {
            throw new DomainException('Delete comments individually from the OpenDXP object tree.');
        }

        $id = $object->getId();
        $this->comments->lockComment($id);

        if ($this->comments->hasReplies($id)) {
            throw new DomainException('A comment with replies cannot be deleted.');
        }
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -255)]
    public function wrapNativeDelete(ControllerArgumentsEvent $event): void
    {
        if ('opendxp_admin_dataobject_dataobject_delete' !== $event->getRequest()->attributes->get('_route')) {
            return;
        }

        foreach ($event->getArguments() as $argument) {
            if ($argument instanceof DeleteDataObjectPayload
                && 'children' !== $argument->type
                && $argument->id > 0
                && null !== $this->comments->findById($argument->id)) {
                // OpenDXP dispatches PRE_DELETE before starting its own transaction.
                $controller = $event->getController();
                $event->setController(fn (mixed ...$arguments): mixed => $this->connection
                    ->transactional(static fn (): mixed => $controller(...$arguments)));

                return;
            }
        }
    }
}
