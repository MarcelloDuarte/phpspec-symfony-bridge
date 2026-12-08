<?php

namespace PhpSpec\Symfony;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use ReflectionClass;
use WeakMap;
use Psr\Cache\CacheItemPoolInterface;
use PhpSpec\Symfony\Database\Database;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The Symfony kernel the specs share, one at a time: booted on first use, rebooted between requests, shut down after
 * each example. Services replaced with replace() are set again on every boot until the example ends.
 */
final class App
{
    private static ?self $current = null;

    private ?KernelInterface $kernel = null;

    private ?KernelBrowser $client = null;

    private bool $requested = false;

    private bool $reboot;

    /** @var array<string, object> the services replaced for the current example, by id */
    private array $replacements = [];

    /** @var WeakMap<object, array{ReflectionClass<object>, string}> the services handed out that follow the kernel */
    private WeakMap $following;

    /** The spec file whose example (or seed) is running, which decides whether the kernel may boot. */
    private ?string $running = null;

    public readonly Database $database;

    public function __construct(public readonly Settings $settings)
    {
        $this->reboot = $settings->rebootBetweenRequests;
        $this->following = new WeakMap();
        $this->database = new Database($this, $settings);
    }

    public static function current(): self
    {
        return self::$current ?? throw new LogicException('The Symfony bridge is not loaded: install phpspec/symfony-bridge, or list PhpSpec\Symfony\Extension under "extensions: load" in phpspec.yml.');
    }

    public static function use(self $app): void
    {
        self::$current = $app;
    }

    public function kernel(): KernelInterface
    {
        if ($this->kernel === null) {
            $this->guard();
            $class = $this->settings->kernel ?? $_SERVER['KERNEL_CLASS'] ?? $_ENV['KERNEL_CLASS'] ?? 'App\Kernel';
            $this->kernel = new $class($this->settings->environment, $this->settings->debug);
            $this->kernel->boot();
            $this->applyReplacements();
        }

        return $this->kernel;
    }

    public function booted(): bool
    {
        return $this->kernel !== null;
    }

    /**
     * The test container: private services included.
     */
    public function container(): ContainerInterface
    {
        return $this->kernel()->getContainer()->get('test.service_container');
    }

    public function get(string $id): mixed
    {
        return $this->container()->get($id);
    }

    public function em(): EntityManagerInterface
    {
        return $this->get('doctrine.orm.entity_manager');
    }

    public function connection(): Connection
    {
        return $this->get('doctrine.dbal.' . $this->settings->connection . '_connection');
    }

    /**
     * The service $id as something that holds it may keep: a proxy that reaches the service of the kernel running when
     * it is used, however many times the kernel reboots. A service held as it is would answer from the kernel that made
     * it: an in-memory transport would miss what the next kernel sent.
     *
     * Needs PHP 8.4's lazy objects; on PHP 8.3, and for a class PHP cannot make lazy, the service itself.
     */
    public function follow(string $id): object
    {
        $service = $this->get($id);
        if (!method_exists(ReflectionClass::class, 'newLazyProxy')) {
            return $service;
        }

        $class = new ReflectionClass($service);
        if ($class->isInternal()) {
            return $service;
        }

        $proxy = $class->newLazyProxy(fn(): object => $this->real($id));
        $this->following[$proxy] = [$class, $id];

        return $proxy;
    }

    /**
     * The browser in use, made on first use on the kernel already running, if one is: what a helper built from that
     * kernel's services keeps working for the first request.
     */
    public function client(): KernelBrowser
    {
        if ($this->client === null) {
            $this->client = $this->kernel()->getContainer()->get('test.client');
            // The bridge reboots the kernel itself, so the replacements are set again after every boot.
            $this->client->disableReboot();
        }

        return $this->client;
    }

    /**
     * A fresh kernel and browser.
     *
     * @param array<string, mixed> $server
     */
    public function newClient(array $server = []): KernelBrowser
    {
        $this->shutdown();
        $client = $this->client();
        $client->setServerParameters($server);

        return $client;
    }

    /**
     * Keeps one kernel across the requests of the current example.
     */
    public function disableReboot(): void
    {
        $this->reboot = false;
    }

    /**
     * What the browser calls before each request: a fresh kernel after the first request, as KernelBrowser does.
     */
    public function beforeRequest(): KernelBrowser
    {
        $client = $this->client();

        if ($this->requested && $this->reboot) {
            $this->reboot();
        }
        $this->requested = true;

        return $client;
    }

    public function shutdown(): void
    {
        $this->kernel?->shutdown();
        $this->unfollow();
        $this->kernel = null;
        $this->client = null;
        $this->requested = false;
    }

    /**
     * Puts $service in place of the container's $id for the rest of the example, across reboots.
     */
    public function replace(string $id, object $service): void
    {
        $this->replacements[$id] = $service;

        if ($this->kernel === null) {
            return;
        }

        try {
            $this->container()->set($id, $service);
        } catch (InvalidArgumentException) {
            // Already made by this kernel: a fresh one makes it from the replacement.
            $this->reboot();
        }
    }

    /**
     * Tidies away what one example left: the cache pools a rollback cannot reach, the kernel, and the replacements.
     */
    public function endExample(): void
    {
        if ($this->kernel !== null) {
            $container = $this->container();
            if ($container->has('doctrine.orm.entity_manager')) {
                $this->em()->getConfiguration()->getResultCache()?->clear();
            }
            foreach ($this->settings->resetAfterExample as $id) {
                $pool = $container->get($id);
                match (true) {
                    $pool instanceof CacheItemPoolInterface => $pool->clear(),
                    $pool instanceof ResetInterface => $pool->reset(),
                    default => throw new LogicException(sprintf('"%s" in reset_after_example is neither a cache pool nor resettable.', $id)),
                };
            }
        }

        $this->shutdown();
        $this->replacements = [];
        $this->reboot = $this->settings->rebootBetweenRequests;
    }

    /**
     * @internal tells the guard which spec file is running, null between examples
     */
    public function running(?string $file): void
    {
        $this->running = $file;
    }

    public function runningFile(): ?string
    {
        return $this->running;
    }

    private function guard(): void
    {
        if ($this->settings->unitOnly() || ($this->running !== null && !$this->settings->isIntegration($this->running))) {
            throw new LogicException(sprintf('The kernel was booted from a unit spec. Move this example to a *%s file.', $this->settings->integrationSuffix));
        }
    }

    private function reboot(): void
    {
        $this->kernel?->shutdown();
        $this->unfollow();
        $this->kernel?->boot();
        $this->applyReplacements();
    }

    /**
     * Makes every service handed out lazy again, so each reaches the next kernel's on its next use.
     */
    private function unfollow(): void
    {
        foreach ($this->following as $proxy => [$class, $id]) {
            if (!$class->isUninitializedLazyObject($proxy)) {
                $class->resetAsLazyProxy($proxy, fn(): object => $this->real($id), ReflectionClass::SKIP_DESTRUCTOR);
            }
        }
    }

    /**
     * The service $id, made if the container made it lazy (Doctrine's entity manager is): a lazy proxy stands in for
     * an object that is already real.
     */
    private function real(string $id): object
    {
        $service = $this->get($id);
        $class = new ReflectionClass($service);

        return $class->isUninitializedLazyObject($service) ? $class->initializeLazyObject($service) : $service;
    }

    private function applyReplacements(): void
    {
        if ($this->replacements === []) {
            return;
        }

        $container = $this->container();
        foreach ($this->replacements as $id => $service) {
            $container->set($id, $service);
        }
    }
}
