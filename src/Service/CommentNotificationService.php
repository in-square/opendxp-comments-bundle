<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Service;

use InSquare\OpendxpCommentsBundle\Message\CommentNotification;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

final readonly class CommentNotificationService
{
    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function dispatch(int $commentId, string $type): void
    {
        try {
            $this->bus->dispatch(new CommentNotification($commentId, $type));
        } catch (Throwable $exception) {
            $this->logger->error('Could not dispatch a comment notification.', [
                'commentId' => $commentId,
                'notificationType' => $type,
                'exception' => $exception,
            ]);
        }
    }
}
