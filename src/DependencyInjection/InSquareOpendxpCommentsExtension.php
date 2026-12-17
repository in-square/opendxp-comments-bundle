<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

final class InSquareOpendxpCommentsExtension extends Extension implements PrependExtensionInterface
{
    public function prepend(ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(
            new Configuration(),
            $container->getExtensionConfig($this->getAlias()),
        );

        $limit = $config['rate_limit'];
        $container->prependExtensionConfig('framework', [
            'rate_limiter' => [
                'insquare_comments' => $limit > 0
                    ? ['policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 minute']
                    : ['policy' => 'no_limit'],
            ],
        ]);
    }

    public function getAlias(): string
    {
        return 'in_square_opendxp_comments';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $container->setParameter('in_square_opendxp_comments', $config);

        foreach ($config as $key => $value) {
            $container->setParameter(sprintf('in_square_opendxp_comments.%s', $key), $value);
        }

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');
    }
}
