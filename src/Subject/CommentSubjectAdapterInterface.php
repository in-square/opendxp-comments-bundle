<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Subject;

use OpenDxp\Model\DataObject\ClassDefinition\LinkGeneratorInterface;
use OpenDxp\Model\DataObject\Concrete;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('insquare.comments.subject_adapter')]
interface CommentSubjectAdapterInterface
{
    public function supports(Concrete $subject): bool;

    public function isPubliclyAvailable(Concrete $subject, string $locale): bool;

    public function getLinkGenerator(Concrete $subject): ?LinkGeneratorInterface;
}
