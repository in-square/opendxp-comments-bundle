<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Form;

use OpenDxp\Model\DataObject\Concrete;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;

#[Exclude]
final readonly class CommentSubmissionEvent
{
    public function __construct(
        public Request $request,
        public Concrete $subject,
        public FormInterface $form,
    ) {
    }
}
