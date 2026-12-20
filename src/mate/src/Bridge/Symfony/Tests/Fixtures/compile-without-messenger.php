<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Composer\Autoload\ClassLoader;
use Symfony\AI\Mate\Bridge\Symfony\Capability\MessengerFailedTool;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// Make symfony/messenger invisible, as in a project that does not require it.
foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    spl_autoload_unregister([$loader, 'loadClass']);
    spl_autoload_register(static function (string $class) use ($loader): void {
        if (!str_starts_with($class, 'Symfony\Component\Messenger\\')) {
            $loader->loadClass($class);
        }
    });
}

if (class_exists('Symfony\Component\Messenger\Envelope')) {
    fwrite(\STDERR, "symfony/messenger is still visible\n");
    exit(2);
}

$container = new ContainerBuilder();
$container->setParameter('mate.root_dir', sys_get_temp_dir());

(new PhpFileLoader($container, new FileLocator(dirname(__DIR__, 2).'/config')))->load('config.php');

// Like Mate's ContainerFactory, which registers every discovered handler class as an autowired service.
if (!$container->has(MessengerFailedTool::class)) {
    $container->register(MessengerFailedTool::class, MessengerFailedTool::class)
        ->setAutowired(true)
        ->setPublic(true);
}
$container->getDefinition(MessengerFailedTool::class)->setPublic(true);

$container->compile();

echo 'compiled';
