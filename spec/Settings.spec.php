<?php

use Symfony\Bridge\PhpSpec\Settings;

describe(Settings::class, function () {
    it('fills in every default the measurements chose', function () {
        $settings = Settings::from([]);

        expect($settings->environment)->toBe('test');
        expect($settings->debug)->toBeFalse();
        expect($settings->envFiles)->toBe(['.env', '.env.test']);
        expect($settings->isolation)->toBe('rollback');
        expect($settings->schemaSource)->toBe('dump');
        expect($settings->schemaFile)->toBe('tests/schema.sql');
        expect($settings->resolveServices)->toBe('by_attribute');
        expect($settings->integrationSuffix)->toBe('Integration.spec.php');
    });

    it('takes a nested setting and keeps its siblings', function () {
        $settings = Settings::from(['database' => ['schema' => ['file' => 'db/schema.sql']]]);

        expect($settings->schemaFile)->toBe('db/schema.sql');
        expect($settings->schemaSource)->toBe('dump');
    });

    it('refuses a setting it does not know, naming the ones it does', function () {
        expect(fn () => Settings::from(['database' => ['per_worker' => true]]))->toThrow(
            InvalidArgumentException::class,
            'Unknown setting "extensions.symfony.database.per_worker": expected one of connection, schema, isolation, reset_after_example.',
        );
    });

    it('refuses a value outside its choices', function () {
        expect(fn () => Settings::from(['database' => ['isolation' => 'truncate']]))->toThrow(
            InvalidArgumentException::class,
            '"extensions.symfony.database.isolation" must be one of rollback, reset, not "truncate".',
        );
    });

    it('refuses a scalar where a map belongs', function () {
        expect(fn () => Settings::from(['database' => 'mysql']))->toThrow(InvalidArgumentException::class, '"extensions.symfony.database" must be a map.');
    });

    it('tells an integration spec file by its suffix', function () {
        $settings = Settings::from([]);

        expect($settings->isIntegration('/app/spec/BookingIntegration.spec.php'))->toBeTrue();
        expect($settings->isIntegration('/app/spec/Booking.spec.php'))->toBeFalse();
        expect($settings->isIntegration(null))->toBeFalse();
    });
});
