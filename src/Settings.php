<?php

namespace Symfony\Bridge\PhpSpec;

use InvalidArgumentException;

/**
 * What phpspec.yml holds under extensions: symfony, with every default filled in.
 */
final readonly class Settings
{
    private const DEFAULTS = [
        'kernel' => null,
        'environment' => 'test',
        'debug' => false,
        'env_files' => ['.env', '.env.test'],
        'browser' => true,
        'reboot_between_requests' => true,
        'cache_warmup' => true,
        'resolve_services' => 'by_attribute',
        'database' => [
            'connection' => 'default',
            'schema' => [
                'source' => 'dump',
                'file' => 'tests/schema.sql',
                'migrations' => 'migrations',
            ],
            'isolation' => 'rollback',
            'reset_after_example' => [],
        ],
        'unit_guard' => [
            'integration_suffix' => 'Integration.spec.php',
            'env' => 'SPEC_UNIT',
        ],
    ];

    /**
     * @param list<string> $envFiles
     * @param list<string> $resetAfterExample
     */
    public function __construct(
        public ?string $kernel,
        public string $environment,
        public bool $debug,
        public array $envFiles,
        public bool $browser,
        public bool $rebootBetweenRequests,
        public bool $cacheWarmup,
        public string $resolveServices,
        public string $connection,
        public string $schemaSource,
        public string $schemaFile,
        public string $migrations,
        public string $isolation,
        public array $resetAfterExample,
        public string $integrationSuffix,
        public string $unitEnv,
    ) {}

    /**
     * @param array<mixed> $given
     */
    public static function from(array $given): self
    {
        $s = self::merged(self::DEFAULTS, $given, 'extensions.symfony');

        self::oneOf($s['resolve_services'], ['by_attribute', 'by_type'], 'resolve_services');
        self::oneOf($s['database']['schema']['source'], ['dump', 'migrations', 'orm'], 'database.schema.source');
        self::oneOf($s['database']['isolation'], ['rollback', 'reset'], 'database.isolation');

        return new self(
            $s['kernel'],
            $s['environment'],
            (bool) $s['debug'],
            array_values($s['env_files']),
            (bool) $s['browser'],
            (bool) $s['reboot_between_requests'],
            (bool) $s['cache_warmup'],
            $s['resolve_services'],
            $s['database']['connection'],
            $s['database']['schema']['source'],
            $s['database']['schema']['file'],
            $s['database']['schema']['migrations'],
            $s['database']['isolation'],
            array_values($s['database']['reset_after_example']),
            $s['unit_guard']['integration_suffix'],
            $s['unit_guard']['env'],
        );
    }

    public function isIntegration(?string $file): bool
    {
        return $file !== null && str_ends_with($file, $this->integrationSuffix);
    }

    public function unitOnly(): bool
    {
        return getenv($this->unitEnv) === '1';
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<mixed> $given
     * @return array<string, mixed>
     */
    private static function merged(array $defaults, array $given, string $path): array
    {
        foreach ($given as $key => $value) {
            if (!array_key_exists($key, $defaults)) {
                throw new InvalidArgumentException(sprintf('Unknown setting "%s.%s": expected one of %s.', $path, $key, implode(', ', array_keys($defaults))));
            }
            if (is_array($defaults[$key]) && !array_is_list($defaults[$key]) && $defaults[$key] !== []) {
                if (!is_array($value)) {
                    throw new InvalidArgumentException(sprintf('"%s.%s" must be a map.', $path, $key));
                }
                $value = self::merged($defaults[$key], $value, "$path.$key");
            }
            $defaults[$key] = $value;
        }

        return $defaults;
    }

    /**
     * @param list<string> $allowed
     */
    private static function oneOf(mixed $value, array $allowed, string $key): void
    {
        if (!in_array($value, $allowed, true)) {
            throw new InvalidArgumentException(sprintf('"extensions.symfony.%s" must be one of %s, not "%s".', $key, implode(', ', $allowed), get_debug_type($value) === 'string' ? $value : get_debug_type($value)));
        }
    }
}
