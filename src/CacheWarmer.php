<?php

namespace Symfony\Bridge\PhpSpec;

use PhpSpec\Extensions\ListenerExtension;
use RuntimeException;

/**
 * Warms the test cache (container and Doctrine proxies) once, in the process that starts the --parallel workers and
 * before it starts them, so workers never race to build it. In a process of its own, so coverage does not count it.
 */
final class CacheWarmer extends ListenerExtension
{
    public function __construct(private readonly Settings $settings) {}

    public function beforeSuite(): void
    {
        if ($this->settings->unitOnly()) {
            return;
        }

        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'pcov.enabled=0',
            dirname(__DIR__) . '/bin/warm-cache.php',
            getcwd() . '/vendor/autoload.php',
            $this->settings->kernel ?? '',
            $this->settings->environment,
            $this->settings->debug ? '1' : '0',
        ]));
        passthru($command, $exitCode);

        if ($exitCode !== 0) {
            throw new RuntimeException("Warming the test cache failed ($command exited $exitCode).");
        }
    }
}
