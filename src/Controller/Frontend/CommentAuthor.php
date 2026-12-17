<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Controller\Frontend;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class CommentAuthor
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $email,
    ) {
    }
}
