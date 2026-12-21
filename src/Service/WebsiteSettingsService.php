<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Service;

use OpenDxp\Model\Document\Email;
use OpenDxp\Model\WebsiteSetting;

final class WebsiteSettingsService
{
    public function getEmailDocument(string $type): ?Email
    {
        $name = match ($type) {
            'pending' => 'comments_pending_email_document',
            'published' => 'comments_publish_email_document',
            'reply' => 'comments_reply_email_document',
            default => null,
        };
        $document = null !== $name ? WebsiteSetting::getByName($name)?->getData() : null;

        return $document instanceof Email ? $document : null;
    }
}
