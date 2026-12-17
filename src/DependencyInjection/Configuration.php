<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('in_square_opendxp_comments');
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->addDefaultsIfNotSet()
            ->children()
                ->arrayNode('enabled_classes')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->booleanNode('notify_admins')
                    ->defaultTrue()
                ->end()
                ->booleanNode('auto_publish_parent_on_admin_reply')
                    ->defaultTrue()
                ->end()
                ->booleanNode('moderate_guests')->defaultTrue()->end()
                ->booleanNode('moderate_users')->defaultTrue()->end()
                ->booleanNode('shared_discussion')->defaultFalse()->end()
                ->arrayNode('disable_replies_for')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->integerNode('max_content_length')->min(1)->max(10000)->defaultValue(5000)->end()
                ->integerNode('rate_limit')->min(0)->defaultValue(5)->end()
                ->scalarNode('admin_signature')->defaultNull()->end()
                ->scalarNode('comments_root_path')
                    ->defaultValue('/comments')
                    ->cannotBeEmpty()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
