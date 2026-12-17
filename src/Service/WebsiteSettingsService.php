<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Service;

use OpenDxp\Model\WebsiteSetting;

final class WebsiteSettingsService
{
    /** @return list<string> */
    public function getAdminEmails(): array
    {
        $list = $this->getStringValue('comments_admin_emails');
        $emails = null !== $list
            ? preg_split('/[\s,;]+/', $list, -1, PREG_SPLIT_NO_EMPTY)
            : [$this->getStringValue('email1'), $this->getStringValue('email2')];

        $valid = [];

        foreach ($emails ?: [] as $email) {
            if (null !== $email && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $valid[strtolower($email)] = $email;
            }
        }

        return array_values($valid);
    }

    public function getEmailDocumentPath(string $type): ?string
    {
        return match ($type) {
            'pending' => $this->getStringValue('comments_pending_email_document'),
            'published' => $this->getStringValue('comments_publish_email_document'),
            'reply' => $this->getStringValue('comments_reply_email_document'),
            default => null,
        };
    }

    private function getStringValue(string $key): ?string
    {
        $value = WebsiteSetting::getByName($key)?->getData();

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return '' === $value ? null : $value;
    }
}
