<?php

// Builds the test cache once, before the --parallel workers start: the container, and the Doctrine proxies that
// auto_generate_proxy_classes: FILE_NOT_EXISTS then never rewrites. Run by Symfony\Bridge\PhpSpec\CacheWarmer.
//
// A kernel without debug never checks its container is fresh, so this does, once per run: a cache older than the
// project's config, code or environment files is cleared first.

use Symfony\Component\Filesystem\Filesystem;

[, $autoload, $kernelClass, $environment, $debug] = $argv;
require $autoload;

$kernelClass = $kernelClass !== '' ? $kernelClass : ($_SERVER['KERNEL_CLASS'] ?? $_ENV['KERNEL_CLASS'] ?? 'App\Kernel');
$kernel = new $kernelClass($environment, $debug === '1');
$marker = $kernel->getCacheDir() . '/phpspec-bridge.warm';

if (is_file($marker) && newest($kernel->getProjectDir()) > filemtime($marker)) {
    (new Filesystem())->remove($kernel->getCacheDir());
}

$kernel->boot();
$container = $kernel->getContainer();
if ($container->has('doctrine')) {
    foreach ($container->get('doctrine')->getManagers() as $em) {
        if (method_exists($em->getConfiguration(), 'isNativeLazyObjectsEnabled') && $em->getConfiguration()->isNativeLazyObjectsEnabled()) {
            continue;
        }
        $em->getProxyFactory()->generateProxyClasses($em->getMetadataFactory()->getAllMetadata());
    }
}
$kernel->shutdown();
touch($marker);

// shortcut: mtimes of config/, src/, .env* and composer.lock only; a project wiring services from elsewhere clears var/cache/test itself.
function newest(string $project): int
{
    $newest = 0;
    foreach (['config', 'src'] as $dir) {
        if (!is_dir("$project/$dir")) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$project/$dir", FilesystemIterator::SKIP_DOTS)) as $file) {
            $newest = max($newest, $file->getMTime());
        }
    }
    foreach ([...glob("$project/.env*") ?: [], "$project/composer.lock"] as $file) {
        $newest = max($newest, is_file($file) ? (int) filemtime($file) : 0);
    }

    return $newest;
}
