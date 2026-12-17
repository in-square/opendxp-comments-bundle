<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Service;

use OpenDxp\Model\DataObject\Concrete;
use RuntimeException;

final class CommentFieldAccessor
{
    public function setField(Concrete $comment, string $fieldName, mixed $value): void
    {
        $setter = 'set' . ucfirst($fieldName);

        if (!method_exists($comment, $setter)) {
            throw new RuntimeException(sprintf('Missing setter "%s" on %s.', $setter, $comment::class));
        }

        $comment->{$setter}($value);
    }

    public function getField(Concrete $comment, string $fieldName): mixed
    {
        $getter = 'get' . ucfirst($fieldName);

        if (!method_exists($comment, $getter)) {
            return null;
        }

        return $comment->{$getter}();
    }

    public function getString(Concrete $comment, string $fieldName): string
    {
        $value = $this->getField($comment, $fieldName);

        return is_scalar($value) ? (string) $value : '';
    }

    public function getNullableString(Concrete $comment, string $fieldName): ?string
    {
        $value = $this->getField($comment, $fieldName);

        if (!is_scalar($value)) {
            return null;
        }

        $string = trim((string) $value);

        return '' === $string ? null : $string;
    }

    public function getObjectRelation(Concrete $comment, string $fieldName): ?Concrete
    {
        $hideUnpublished = Concrete::getHideUnpublished();
        Concrete::setHideUnpublished(false);

        try {
            $object = $this->getField($comment, $fieldName);
        } finally {
            Concrete::setHideUnpublished($hideUnpublished);
        }

        return $object instanceof Concrete ? $object : null;
    }
}
