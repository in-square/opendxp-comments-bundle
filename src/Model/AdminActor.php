<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Model;

final class AdminActor
{
    public function __construct(
        public readonly int $id,
        public readonly string $displayName,
        public readonly ?string $email,
    ) {
    }
}
