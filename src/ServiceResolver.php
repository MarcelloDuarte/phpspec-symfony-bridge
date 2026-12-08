<?php

namespace Symfony\Bridge\PhpSpec;

use LogicException;
use PhpSpec\Extensions\ParameterResolver;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Bridge\PhpSpec\Attribute\Autowire;
use Symfony\Bridge\PhpSpec\Attribute\Replace;
use Symfony\Bridge\PhpSpec\Attribute\Service;

/**
 * Hands #[Service], #[Replace] and #[Autowire] parameters of an integration spec what they ask for, and leaves every
 * other parameter to phpspec's doubles (unless resolve_services is by_type).
 */
final readonly class ServiceResolver implements ParameterResolver
{
    public function __construct(private App $app, private Autowirer $autowirer) {}

    public function resolve(ReflectionParameter $parameter): ?object
    {
        $service = self::attribute($parameter, Service::class);
        $replace = self::attribute($parameter, Replace::class);
        $autowire = self::attribute($parameter, Autowire::class);
        $type = $parameter->getType();
        $class = $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
        $integration = $this->app->settings->isIntegration($parameter->getDeclaringFunction()->getFileName() ?: null);

        if ($service === null && $replace === null && $autowire === null) {
            return $this->app->settings->resolveServices === 'by_type' && $integration && $class !== null && $this->app->container()->has($class)
                ? $this->app->get($class)
                : null;
        }

        if (!$integration) {
            throw new LogicException(sprintf(
                '$%s asks the container for a service, which a unit spec has none of. Move this example to a *%s file.',
                $parameter->getName(),
                $this->app->settings->integrationSuffix,
            ));
        }

        if ($autowire !== null) {
            return $this->autowirer->build($class ?? throw new LogicException(sprintf('#[Autowire] $%s needs a class type.', $parameter->getName())));
        }

        $id = ($service ?? $replace)->id ?? $class ?? throw new LogicException(sprintf('$%s needs a type or a service id.', $parameter->getName()));

        if ($replace !== null) {
            $double = mock($class ?? throw new LogicException(sprintf('#[Replace] $%s needs a type to double.', $parameter->getName())));
            $this->app->replace($id, $double);

            return $double;
        }

        return $this->service($id);
    }

    public function service(string $id): object
    {
        $container = $this->app->container();

        if (!$container->has($id)) {
            $ids = method_exists($container, 'getServiceIds') ? $container->getServiceIds() : [];
            // Case and punctuation aside, so app.booking.booking_desk finds App\Booking\BookingDesk.
            $plain = static fn(string $s): string => strtolower((string) preg_replace('/[^a-z0-9]/i', '', $s));
            usort($ids, static fn(string $a, string $b): int => levenshtein($plain($id), $plain($a)) <=> levenshtein($plain($id), $plain($b)));

            throw new LogicException(sprintf('The container has no service "%s"%s.', $id, $ids === [] ? '' : sprintf('; the nearest is "%s"', $ids[0])));
        }

        return $container->get($id);
    }

    /**
     * @template T of object
     * @param class-string<T> $attribute
     * @return T|null
     */
    private static function attribute(ReflectionParameter $parameter, string $attribute): ?object
    {
        return ($parameter->getAttributes($attribute)[0] ?? null)?->newInstance();
    }
}
