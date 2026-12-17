<?php

declare(strict_types=1);

use InSquare\OpendxpCommentsBundle\Controller\Admin\CommentAdminController;
use InSquare\OpendxpCommentsBundle\Controller\Frontend\CommentController;
use InSquare\OpendxpCommentsBundle\Controller\Subscription\UnsubscribeController;
use InSquare\OpendxpCommentsBundle\DependencyInjection\InSquareOpendxpCommentsExtension;
use InSquare\OpendxpCommentsBundle\InSquareOpendxpCommentsBundle;
use InSquare\OpendxpCommentsBundle\Installer;
use InSquare\OpendxpCommentsBundle\Service\CommentsConfig;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\FrameworkExtension;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Routing\Loader\AttributeDirectoryLoader;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Yaml\Yaml;

$root = dirname(__DIR__);
$vendorDir = getenv('COMPOSER_VENDOR_DIR') ?: $root . '/vendor';
require $vendorDir . '/autoload.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$bundle = new InSquareOpendxpCommentsBundle();
$extension = $bundle->getContainerExtension();
check($extension instanceof InSquareOpendxpCommentsExtension, 'The bundle must register its configuration extension.');

$container = new ContainerBuilder();
$container->registerExtension(new FrameworkExtension());
$container->registerExtension($extension);
$defaultConfig = Yaml::parseFile($root . '/src/Resources/config/install/default_config.yaml');
$config = $defaultConfig[$extension->getAlias()];
$container->loadFromExtension($extension->getAlias(), $config);
$extension->prepend($container);
$extension->load([$config], $container);

$settings = new CommentsConfig($container->getParameter($extension->getAlias()));
check($settings->getCommentsRootPath() === '/comments', 'The installer defaults must use the /comments folder.');
check($settings->getEnabledClasses() === [], 'Public comments must be opt-in by class.');
check($container->getDefinition(Installer::class)->isPublic(), 'OpenDXP must be able to fetch the bundle installer.');
check(
    $container->getExtensionConfig('framework')[0]['rate_limiter']['insquare_comments']['limit'] === $settings->rateLimit(),
    'The public rate limiter must use the bundle configuration.',
);

$locator = new FileLocator($root . '/src/Resources/config/pimcore');
$routing = new YamlFileLoader($locator);
$routing->setResolver(new LoaderResolver([$routing, new AttributeDirectoryLoader($locator, new AttributeRouteControllerLoader())]));
$routes = $routing->load('routing.yaml');
$expectedRoutes = [
    'admin_queue' => ['GET', '/admin/bundle/insquare-comments/', CommentAdminController::class . '::folder'],
    'admin_reply' => ['POST', '/admin/bundle/insquare-comments/{commentId}/reply', CommentAdminController::class . '::reply'],
    'widget' => ['GET', '/comments/widget/{objectId}', CommentController::class . '::widgetAction'],
    'list' => ['GET', '/comments/{objectId}', CommentController::class . '::listAction'],
    'focus' => ['GET', '/comments/{objectId}/comment/{commentId}', CommentController::class . '::focusAction'],
    'submit' => ['POST', '/comments/{objectId}/submit', CommentController::class . '::submitAction'],
    'unsubscribe' => ['GET|POST', '/comments/unsubscribe/{commentId}', UnsubscribeController::class],
];

foreach ($expectedRoutes as $key => [$methods, $path, $controller]) {
    $route = $routes->get('insquare_opendxp_comments_' . $key);
    check(null !== $route, "Missing route: $key");
    check($route->getPath() === $path && implode('|', $route->getMethods()) === $methods, "Unexpected route contract: $key");
    check($route->getDefault('_controller') === $controller, "Unexpected route controller: $key");

    if (str_starts_with($key, 'admin_')) {
        check($route->getOption('expose') === true, "The admin script must be able to generate the $key route.");
    }
}

echo "Bundle configuration and routes passed the standalone smoke test.\n";
