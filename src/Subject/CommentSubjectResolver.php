<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Subject;

use OpenDxp\Model\DataObject\Concrete;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class CommentSubjectResolver
{
    /** @param iterable<CommentSubjectAdapterInterface> $adapters */
    public function __construct(
        #[AutowireIterator('insquare.comments.subject_adapter')]
        private iterable $adapters,
    ) {
    }

    public function isPubliclyAvailable(Concrete $subject, string $locale): bool
    {
        return $subject->isPublished() && ($this->adapterFor($subject)?->isPubliclyAvailable($subject, $locale) ?? true);
    }

    public function publicUrl(Concrete $subject, string $locale): ?string
    {
        if (!$this->isPubliclyAvailable($subject, $locale)) {
            return null;
        }

        $generator = $this->adapterFor($subject)?->getLinkGenerator($subject) ?? $subject->getClass()->getLinkGenerator();
        $url = $generator?->generate($subject, ['locale' => $locale, '_locale' => $locale]);

        return '' !== $url ? $url : null;
    }

    private function adapterFor(Concrete $subject): ?CommentSubjectAdapterInterface
    {
        foreach ($this->adapters as $adapter) {
            if ($adapter->supports($subject)) {
                return $adapter;
            }
        }

        return null;
    }
}
