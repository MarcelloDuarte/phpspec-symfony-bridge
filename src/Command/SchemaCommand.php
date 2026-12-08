<?php

namespace Symfony\Bridge\PhpSpec\Command;

use PhpSpec\Extensions\CommandExtension;
use Symfony\Bridge\PhpSpec\App;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Regenerates the schema dump the test databases load: run after adding a migration.
 */
final class SchemaCommand extends CommandExtension
{
    public function __construct(private readonly App $app) {}

    public function getName(): string
    {
        return 'symfony:schema';
    }

    public function getDescription(): string
    {
        return 'Write the schema dump the test databases load, from the migrations';
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = $this->app->settings->schemaFile;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }
        file_put_contents($file, $this->app->database->dump());
        $output->writeln("Wrote $file.");

        return 0;
    }
}
