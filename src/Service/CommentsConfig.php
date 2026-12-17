<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Service;

final class CommentsConfig
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private array $config)
    {
    }

    /**
     * @return array<int, string>
     */
    public function getEnabledClasses(): array
    {
        $classes = $this->config['enabled_classes'] ?? [];

        if (!is_array($classes)) {
            return [];
        }

        $filtered = [];

        foreach ($classes as $className) {
            if (!is_string($className)) {
                continue;
            }

            $className = trim($className);

            if ('' === $className) {
                continue;
            }

            $filtered[] = $className;
        }

        return array_values(array_unique($filtered));
    }

    public function isEnabledForClass(string $className): bool
    {
        $enabled = $this->getEnabledClasses();

        return in_array($className, $enabled, true);
    }

    public function shouldNotifyAdmins(): bool
    {
        return (bool) ($this->config['notify_admins'] ?? true);
    }

    public function shouldAutoPublishParentOnAdminReply(): bool
    {
        return (bool) ($this->config['auto_publish_parent_on_admin_reply'] ?? true);
    }

    public function getCommentsRootPath(): string
    {
        $path = (string) ($this->config['comments_root_path'] ?? '/comments');

        return '/' . trim($path, '/');
    }

    public function requiresModeration(string $authorType): bool
    {
        return 'guest' === $authorType
            ? (bool) ($this->config['moderate_guests'] ?? true)
            : (bool) ($this->config['moderate_users'] ?? true);
    }

    public function sharedDiscussion(): bool
    {
        return (bool) ($this->config['shared_discussion'] ?? false);
    }

    public function allowsReplies(string $class): bool
    {
        return !in_array($class, $this->config['disable_replies_for'] ?? [], true);
    }

    /** @return positive-int */
    public function maxContentLength(): int
    {
        return max(1, (int) ($this->config['max_content_length'] ?? 5000));
    }

    public function rateLimit(): int
    {
        return (int) ($this->config['rate_limit'] ?? 5);
    }

    public function adminSignature(): ?string
    {
        $signature = trim((string) ($this->config['admin_signature'] ?? ''));

        return '' === $signature ? null : $signature;
    }
}
