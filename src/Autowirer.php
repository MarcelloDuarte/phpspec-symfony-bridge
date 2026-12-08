<?php

namespace Symfony\Bridge\PhpSpec;

use LogicException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\Attribute\Autowire as SymfonyAutowire;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Builds spec helpers: plain classes under spec/ whose constructor arguments come from the test container, the bridge
 * (the browser, the application helper) or other helpers. They are never registered in the application's container.
 */
final readonly class Autowirer
{
    public function __construct(private App $app) {}

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function build(string $class): object
    {
        $constructor = (new ReflectionClass($class))->getConstructor();

        return new $class(...array_map(fn(ReflectionParameter $parameter): mixed => $this->argument($class, $parameter), $constructor?->getParameters() ?? []));
    }

    private function argument(string $class, ReflectionParameter $parameter): mixed
    {
        $symfony = ($parameter->getAttributes(SymfonyAutowire::class)[0] ?? null)?->newInstance();
        if ($symfony !== null) {
            return $symfony->value instanceof Reference ? $this->app->get((string) $symfony->value) : $this->resolved($symfony->value);
        }

        $type = $parameter->getType();
        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            $name = $type->getName();

            if ($name === KernelBrowser::class) {
                return $this->app->client();
            }
            if ($name === App::class) {
                return $this->app;
            }
            if ($this->app->container()->has($name)) {
                return $this->app->get($name);
            }
            if ((new ReflectionClass($name))->isInstantiable()) {
                return $this->build($name);
            }
        }

        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }
        if ($parameter->allowsNull()) {
            return null;
        }

        throw new LogicException(sprintf('Cannot autowire $%s of %s::__construct(): the container has no such service. Name it with #[Autowire].', $parameter->getName(), $class));
    }

    /**
     * Resolves the %parameter% and %env(NAME)% placeholders of an #[Autowire] value.
     */
    private function resolved(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match('/^%([^%\s]+)%$/', $value, $whole) === 1 && !str_starts_with($whole[1], 'env(')) {
            return $this->app->container()->getParameter($whole[1]);
        }

        return preg_replace_callback('/%env\((?:[\w-]+:)*(\w+)\)%|%([^%\s]+)%/', function (array $match): string {
            if (($match[2] ?? '') !== '') {
                return (string) $this->app->container()->getParameter($match[2]);
            }

            return (string) ($_SERVER[$match[1]] ?? $_ENV[$match[1]] ?? getenv($match[1]) ?: '');
        }, $value);
    }
}
