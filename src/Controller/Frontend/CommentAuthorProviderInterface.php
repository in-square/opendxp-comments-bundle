<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Controller\Frontend;

use Symfony\Component\HttpFoundation\Request;

interface CommentAuthorProviderInterface
{
    /** Returns the authenticated storefront customer, or null for a guest. */
    public function resolve(Request $request): ?CommentAuthor;
}
