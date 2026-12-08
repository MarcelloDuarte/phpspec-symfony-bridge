<?php

namespace Symfony\Bridge\PhpSpec;

use PhpSpec\Extensions\ExampleHooks;
use PhpSpec\Extensions\RunningExample;

/**
 * Around every example, in the process that runs it: isolates an integration example's database, and afterwards
 * resets the caches a rollback cannot reach, shuts the kernel down and drops the service replacements.
 */
final class ExampleLifecycle extends ExampleHooks
{
    public function __construct(private readonly App $app) {}

    public function beforeExample(RunningExample $example): void
    {
        $this->app->running($example->file);

        if ($this->app->settings->isIntegration($example->file) && !$this->app->settings->unitOnly()) {
            $this->app->database->beforeExample();
        }
    }

    public function afterExample(RunningExample $example): void
    {
        try {
            if ($this->app->settings->isIntegration($example->file) && !$this->app->settings->unitOnly()) {
                $this->app->database->afterExample();
            }
        } finally {
            $this->app->endExample();
            $this->app->running(null);
        }
    }
}
