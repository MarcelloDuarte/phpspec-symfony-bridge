<?php

namespace Symfony\Bridge\PhpSpec;

use PhpSpec\Browser\BrowserRegistry;
use PhpSpec\Extensions\Extension as PhpSpecExtension;
use PhpSpec\Extensions\Registrar;
use Symfony\Bridge\PhpSpec\Command\SchemaCommand;
use Symfony\Component\Dotenv\Dotenv;

/**
 * Reads extensions: symfony in phpspec.yml and registers the bridge's parts.
 */
final class Extension implements PhpSpecExtension
{
    public function name(): string
    {
        return 'symfony';
    }

    public function load(array $settings, Registrar $phpspec): void
    {
        $settings = Settings::from($settings);

        $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = $settings->environment;
        putenv('APP_ENV=' . $settings->environment);
        // After the process environment, which Dotenv never overrides: restores what a parent process dropped.
        $files = array_values(array_filter($settings->envFiles, 'is_file'));
        if ($files !== []) {
            (new Dotenv())->load(...$files);
        }

        $app = new App($settings);
        App::use($app);
        $autowirer = new Autowirer($app);
        $resolver = new ServiceResolver($app, $autowirer);
        $app->database->resolveSeedArgumentsWith(static fn(\Closure $seed): array => array_map(
            static fn(\ReflectionParameter $parameter): ?object => $resolver->resolve($parameter)
                ?? throw new \LogicException(sprintf('A seed() takes only #[Service], #[Replace] or #[Autowire] parameters, not $%s.', $parameter->getName())),
            (new \ReflectionFunction($seed))->getParameters(),
        ));

        $phpspec->resolver($resolver);
        $phpspec->hooks(new ExampleLifecycle($app));
        $phpspec->command(new SchemaCommand($app));

        if ($settings->browser) {
            $phpspec->browser(new InProcessBrowser($app));
            // A base_url in phpspec.yml still wins: phpspec sets it after the extensions load.
            BrowserRegistry::init('http://localhost');
        }
        if ($settings->cacheWarmup) {
            $phpspec->listener(new CacheWarmer($settings));
        }
    }
}
