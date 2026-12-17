<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle;

use InSquare\OpendxpCommentsBundle\DependencyInjection\InSquareOpendxpCommentsExtension;
use OpenDxp\Extension\Bundle\AbstractOpenDxpBundle;
use OpenDxp\Extension\Bundle\Installer\InstallerInterface;
use OpenDxp\Extension\Bundle\OpenDxpBundleAdminClassicInterface;
use OpenDxp\Extension\Bundle\Traits\BundleAdminClassicTrait;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;

final class InSquareOpendxpCommentsBundle extends AbstractOpenDxpBundle implements OpenDxpBundleAdminClassicInterface
{
    use BundleAdminClassicTrait;

    public function getJsPaths(): array
    {
        return [
            '/bundles/insquareopendxpcomments/js/opendxp/startup.js',
        ];
    }

    public function getInstaller(): ?InstallerInterface
    {
        $installer = $this->container?->get(Installer::class);

        return $installer instanceof InstallerInterface ? $installer : null;
    }

    public function getContainerExtension(): ?ExtensionInterface
    {
        if (null === $this->extension) {
            $this->extension = new InSquareOpendxpCommentsExtension();
        }

        return $this->extension instanceof ExtensionInterface ? $this->extension : null;
    }
}
