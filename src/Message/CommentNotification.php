<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Message;

final readonly class CommentNotification
{
    public function __construct(
        public int $commentId,
        public string $type,
    ) {
    }
}
