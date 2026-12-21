<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle;

use InSquare\OpendxpCommentsBundle\Service\CommentsConfig;
use OpenDxp\Extension\Bundle\Installer\SettingsStoreAwareInstaller;
use OpenDxp\Helper\Mail as MailHelper;
use OpenDxp\Model\DataObject;
use OpenDxp\Model\DataObject\ClassDefinition;
use OpenDxp\Model\DataObject\ClassDefinition\Data;
use OpenDxp\Model\DataObject\ClassDefinition\Layout\Panel;
use OpenDxp\Model\DataObject\Folder;
use OpenDxp\Model\DataObject\Service as DataObjectService;
use OpenDxp\Model\Document\Email;
use OpenDxp\Model\User\Permission\Definition;
use OpenDxp\Model\WebsiteSetting;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\Mime\Address;

final class Installer extends SettingsStoreAwareInstaller
{
    public const COMMENT_CLASS_NAME = 'Comment';
    public const COMMENT_CLASS_ID = 'insquare_comment';

    private const LEGACY_FIELDS = [
        'targetObjectId',
        'targetClassId',
        'targetClassName',
        'username',
        'email',
        'status',
        'isAdminAnswer',
        'adminDisplayName',
    ];

    public function __construct(BundleInterface $bundle, private readonly CommentsConfig $config)
    {
        parent::__construct($bundle);
    }

    public function install(): void
    {
        $this->ensureCommentClass();
        $this->ensureConfiguration();

        parent::install();
    }

    public function ensureCommentClass(bool $allowLegacyUpgrade = false): ClassDefinition
    {
        $class = ClassDefinition::getByName(self::COMMENT_CLASS_NAME);
        $fields = $this->buildFields();

        if ($class instanceof ClassDefinition) {
            if (self::COMMENT_CLASS_ID !== $class->getId()) {
                throw new RuntimeException('A different Comment class already exists. The installer will not modify it.');
            }

            $existing = $class->getFieldDefinitions();

            foreach ($fields as $field) {
                $present = $existing[$field->getName()] ?? null;

                if (null !== $present && $present::class !== $field::class) {
                    throw new RuntimeException(sprintf('The Comment field "%s" has an incompatible type.', $field->getName()));
                }
            }

            $missing = array_filter($fields, static fn (Data $field): bool => !isset($existing[$field->getName()]));

            if ([] === $missing) {
                $changed = $this->translateDefaultLabels($class, $fields);

                if ($existing['moderationStatus']->getNoteditable()) {
                    $existing['moderationStatus']->setNoteditable(false);
                    $changed = true;
                }

                if ($changed) {
                    $class->save();
                }

                return $class;
            }

            if ([] !== array_diff(self::LEGACY_FIELDS, array_keys($existing)) || !$allowLegacyUpgrade) {
                throw new RuntimeException('The Comment class requires the explicit insquare:comments:upgrade command.');
            }

            $root = $class->getLayoutDefinitions();

            if (null === $root) {
                throw new RuntimeException('The legacy Comment class has no layout definition.');
            }

            foreach (self::LEGACY_FIELDS as $name) {
                $existing[$name]->setMandatory(false)->setInvisible(true);
            }

            if (isset($existing['parentComment'])) {
                $existing['parentComment']->setIndex(true)->setNoteditable(true);
            }

            if (isset($existing['publishedAt'])) {
                $existing['publishedAt']->setNoteditable(true);
            }

            if (isset($existing['moderationStatus'])) {
                $existing['moderationStatus']->setNoteditable(false);
            }

            $panel = (new Panel())->setName('Discussion')->setTitle('Discussion');
            $panel->setChildren(array_values($missing));
            $root->addChild($panel);
            $class->setLayoutDefinitions($root);

            $this->translateDefaultLabels($class, $fields);
            $class->save();

            return $class;
        }

        if (ClassDefinition::getById(self::COMMENT_CLASS_ID) instanceof ClassDefinition) {
            throw new RuntimeException('The Comment class ID is already in use by another class.');
        }

        $root = (new Panel())->setName('pimcore_root');
        $panel = (new Panel())->setName('Comments')->setTitle('Comments');
        $panel->setChildren($fields);
        $root->addChild($panel);

        $class = new ClassDefinition();
        $class->setName(self::COMMENT_CLASS_NAME);
        $class->setId(self::COMMENT_CLASS_ID);
        $class->setTitle('Comment');
        $class->setGroup('Comments');
        $class->setLayoutDefinitions($root);
        $this->translateDefaultLabels($class, $fields);
        $class->save();

        return $class;
    }

    /** @param list<Data> $defaults */
    private function translateDefaultLabels(ClassDefinition $class, array $defaults): bool
    {
        $changed = false;

        if ('Comment' === $class->getTitle()) {
            $class->setTitle('insquare_comments_class');
            $changed = true;
        }

        foreach ($class->getLayoutDefinitions()?->getChildren() ?? [] as $panel) {
            if ($panel instanceof Panel && in_array($panel->getName(), ['Comments', 'Discussion'], true)
                && $panel->getName() === $panel->getTitle()) {
                $panel->setTitle('insquare_comments_folder');
                $changed = true;
            }
        }

        $fields = $class->getFieldDefinitions();

        foreach ($defaults as $default) {
            $name = $default->getName();
            $field = $fields[$name] ?? null;

            if ($field instanceof Data && $field->getTitle() === $default->getTitle()) {
                $field->setTitle('insquare_comments_field_' . $name);
                $changed = true;
            }

            if (!$default instanceof Data\Select || !$field instanceof Data\Select) {
                continue;
            }

            $existingOptions = $field->getOptions() ?? [];
            $defaultLabels = array_column($default->getOptions() ?? [], 'key', 'value');
            $translatedOptions = $existingOptions;

            foreach ($translatedOptions as &$option) {
                $value = $option['value'];

                if (isset($defaultLabels[$value]) && $defaultLabels[$value] === $option['key']) {
                    $option['key'] = 'insquare_comments_option_' . $value;
                }
            }
            unset($option);

            if ($translatedOptions !== $existingOptions) {
                $field->setOptions($translatedOptions);
                $changed = true;
            }
        }

        return $changed;
    }

    /** @return list<Data> */
    private function buildFields(): array
    {
        $publishedAt = (new Data\Datetime())->setName('publishedAt')->setTitle('First Publication');
        $publishedAt->setUseCurrentDate(false);
        $publishedAt->setColumnType('datetime');
        $publishedAt->setNoteditable(true);

        return [
            (new Data\ManyToOneRelation())
                ->setName('subject')->setTitle('Subject')
                ->setObjectsAllowed(true)->setIndex(true)->setNoteditable(true),
            (new Data\ManyToOneRelation())
                ->setName('parentComment')->setTitle('Parent Comment')
                ->setObjectsAllowed(true)->setClasses([['classes' => self::COMMENT_CLASS_NAME]])
                ->setIndex(true)->setNoteditable(true),
            $this->input('locale', 'Language', 32)->setIndex(true)->setNoteditable(true),
            $this->input('authorName', 'Author Name', 190),
            $this->input('authorEmail', 'Author Email', 255),
            $this->input('authorId', 'Author Account ID', 190)->setNoteditable(true),
            $this->input('adminUserId', 'Admin User ID', 64)->setNoteditable(true),
            (new Data\Select())->setName('authorType')->setTitle('Author Type')
                ->setOptions([
                    ['key' => 'Guest', 'value' => 'guest'],
                    ['key' => 'User', 'value' => 'user'],
                    ['key' => 'Administrator', 'value' => 'admin'],
                ])->setNoteditable(true),
            (new Data\Textarea())->setName('content')->setTitle('Content')->setMandatory(true),
            (new Data\Select())->setName('moderationStatus')->setTitle('Moderation Status')
                ->setOptions([
                    ['key' => 'Pending', 'value' => 'pending'],
                    ['key' => 'Approved', 'value' => 'approved'],
                    ['key' => 'Rejected', 'value' => 'rejected'],
                ])->setIndex(true),
            $publishedAt,
            (new Data\Checkbox())->setName('subscribeToReplies')->setTitle('Subscribe to Replies')->setDefaultValue(1),
        ];
    }

    private function input(string $name, string $title, int $length): Data\Input
    {
        return (new Data\Input())->setName($name)->setTitle($title)->setColumnLength($length);
    }

    public function ensureConfiguration(): void
    {
        $path = $this->config->getCommentsRootPath();
        $folder = DataObject::getByPath($path) ?? DataObjectService::createFolderByPath($path);

        if (!$folder instanceof Folder) {
            throw new RuntimeException(sprintf('The configured comments root "%s" must be a data object folder.', $path));
        }

        foreach ([
            'insquare_comments_view',
            'insquare_comments_moderate',
            'insquare_comments_reply',
            'insquare_comments_delete',
        ] as $permission) {
            Definition::create($permission);
        }

        foreach ([
            'comments_publish_email_document',
            'comments_pending_email_document',
            'comments_reply_email_document',
        ] as $name) {
            $setting = WebsiteSetting::getByName($name) ?? (new WebsiteSetting())->setName($name);

            if ('document' !== $setting->getType()) {
                $legacyPath = 'text' === $setting->getType() ? trim((string) $setting->getData()) : '';
                $document = '' !== $legacyPath ? Email::getByPath($legacyPath) : null;
                $setting->setType('document')->setData($document)->save();
            }
        }

        $legacyRecipients = WebsiteSetting::getByName('comments_admin_emails');
        $pendingEmail = WebsiteSetting::getByName('comments_pending_email_document')?->getData();

        if (null !== $legacyRecipients
            && ('' === trim((string) $legacyRecipients->getData())
                || ($pendingEmail instanceof Email && $this->hasValidToRecipients($pendingEmail)))) {
            $legacyRecipients->delete();
        }

        $projectRoot = \defined('OPENDXP_PROJECT_ROOT') ? (string) OPENDXP_PROJECT_ROOT : dirname(__DIR__, 4);
        $target = $projectRoot . '/config/packages/in_square_opendxp_comments.yaml';

        if (!is_file($target)) {
            (new Filesystem())->copy(__DIR__ . '/Resources/config/install/default_config.yaml', $target);
        }
    }

    private function hasValidToRecipients(Email $document): bool
    {
        $recipients = MailHelper::parseEmailAddressField($document->getTo());

        try {
            foreach ($recipients as $recipient) {
                new Address($recipient['email'], $recipient['name']);
            }
        } catch (\InvalidArgumentException) {
            return false;
        }

        return [] !== $recipients;
    }
}
