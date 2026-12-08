<?php

namespace Symfony\Bridge\PhpSpec\Database;

use Closure;
use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Tools\SchemaTool;
use LogicException;
use PDO;
use ReflectionFunction;
use RuntimeException;
use Symfony\Bridge\PhpSpec\App;
use Symfony\Bridge\PhpSpec\Settings;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * The test database of this process (one per --parallel worker): loaded once, emptied of what an earlier run left,
 * and isolated per example.
 *
 * Rollback isolation keeps one static connection (dama/doctrine-test-bundle) with a transaction open across kernel
 * reboots. Each seed() adds two savepoint levels, one before its rows and one after: an example rolls back to the
 * innermost level, the seed's afterAll rolls back past its rows. Nothing is ever committed.
 */
final class Database
{
    private const VERSIONS_TABLE = 'doctrine_migration_versions';

    /** Where a database loaded from the dump records which dump it was loaded from. */
    private const LOADED_TABLE = 'phpspec_bridge_schema';

    private bool $prepared = false;

    /** @var list<string>|null */
    private ?array $tables = null;

    /** How many isolation('reset') contexts the running examples sit in. */
    private int $resetting = 0;

    /** @var (Closure(Closure): list<mixed>)|null hands a seed closure its parameters */
    private ?Closure $arguments = null;

    public function __construct(private readonly App $app, private readonly Settings $settings) {}

    /**
     * @param Closure(Closure): list<mixed> $arguments
     */
    public function resolveSeedArgumentsWith(Closure $arguments): void
    {
        $this->arguments = $arguments;
    }

    public function beforeExample(): void
    {
        $this->prepare();

        if ($this->resets()) {
            $this->static(false);
            $this->deleteRows();

            return;
        }

        $this->static(true);
    }

    public function afterExample(): void
    {
        if ($this->resets() || !StaticDriver::isKeepStaticConnections()) {
            return;
        }

        if (StaticDriver::getSavepointLevel() > 0) {
            StaticDriver::rollBackToSavepoint();
        } else {
            StaticDriver::rollBack();
            StaticDriver::beginTransaction();
        }
    }

    /**
     * Runs $seed once for the current describe or context, before its examples; each example rolls back to it.
     */
    public function seed(Closure $seed): void
    {
        $file = (new ReflectionFunction($seed))->getFileName() ?: null;

        beforeAll(function () use ($seed, $file): void {
            if ($this->resets()) {
                throw new LogicException("seed() needs rollback isolation: under isolation('reset'), seed in a beforeEach.");
            }

            $this->app->running($file);
            $this->prepare();
            $this->static(true);
            $this->app->shutdown();
            StaticDriver::createSavepoint();

            try {
                $seed(...($this->arguments)($seed));
                $this->app->endExample();
                StaticDriver::createSavepoint();
            } catch (Throwable $e) {
                $this->app->endExample();
                StaticDriver::rollBackAndReleaseSavepoint();
                $this->releaseLocks();

                throw $e;
            } finally {
                $this->app->running(null);
            }
        });

        afterAll(function (): void {
            StaticDriver::rollBackAndReleaseSavepoint();
            StaticDriver::rollBackAndReleaseSavepoint();
            $this->releaseLocks();
            $this->app->endExample();
        });
    }

    /**
     * Chooses how the examples of the current describe or context are isolated.
     */
    public function isolation(string $mode): void
    {
        if ($mode === 'rollback') {
            return;
        }
        if ($mode !== 'reset') {
            throw new LogicException(sprintf('isolation() takes "rollback" or "reset", not "%s".', $mode));
        }

        beforeAll(function (): void {
            if (StaticDriver::getSavepointLevel() > 0) {
                throw new LogicException("isolation('reset') cannot sit inside a seed(): the seed is rolled back, never committed.");
            }
            $this->releaseLocks();
            $this->resetting++;
        });

        afterAll(function (): void {
            $this->app->running(null);
            $this->static(false);
            $this->deleteRows();
            $this->app->shutdown();
            $this->resetting--;
        });
    }

    /**
     * Loads this process's database when it does not hold the schema, and empties what an earlier run left in it.
     * Once per process.
     */
    public function prepare(): void
    {
        if ($this->prepared) {
            return;
        }
        $this->prepared = true;

        $this->static(false);
        $params = $this->app->connection()->getParams();
        $database = $params['dbname'] ?? throw new LogicException('The test connection names no database.');
        $server = DriverManager::getConnection(array_diff_key($params, ['dbname' => true, 'url' => true]));

        match ($this->settings->schemaSource) {
            'dump' => $this->loadDump($server, $database),
            'orm' => $this->createFromMapping($server, $database),
            'migrations' => $this->migrate($server, $database),
        };
        $server->close();

        $this->deleteRows();
        $this->app->shutdown();
    }

    /**
     * Writes the schema dump: the schema the migrations build, and the versions they record.
     */
    public function dump(): string
    {
        $this->static(false);
        $params = $this->app->connection()->getParams();
        $database = $params['dbname'];
        $server = DriverManager::getConnection(array_diff_key($params, ['dbname' => true, 'url' => true]));
        $this->migrate($server, $database);
        $server->close();

        $connection = $this->app->connection();
        $sql = sprintf("-- Written by vendor/bin/phpspec symfony:schema: do not edit.\n-- migrations: %s\nSET FOREIGN_KEY_CHECKS=0;\n", $this->migrationsHash());
        foreach (array_diff($connection->createSchemaManager()->listTableNames(), [self::LOADED_TABLE]) as $table) {
            $create = $connection->fetchAssociative("SHOW CREATE TABLE `$table`")['Create Table'];
            $sql .= preg_replace('/ AUTO_INCREMENT=\d+/', '', $create) . ";\n";
        }
        foreach ($connection->fetchAllAssociative('SELECT * FROM `' . self::VERSIONS_TABLE . '` ORDER BY version') as $row) {
            $sql .= sprintf("INSERT INTO `%s` VALUES (%s);\n", self::VERSIONS_TABLE, implode(', ', array_map(static fn(mixed $value): string => $value === null ? 'NULL' : $connection->quote((string) $value), $row)));
        }
        $this->app->shutdown();

        return $sql . "SET FOREIGN_KEY_CHECKS=1;\n";
    }

    private function loadDump(Connection $server, string $database): void
    {
        $file = $this->settings->schemaFile;
        if (!is_file($file)) {
            throw new RuntimeException(sprintf("The schema dump %s does not exist: run 'vendor/bin/phpspec symfony:schema'.", $file));
        }
        $schema = (string) file_get_contents($file);

        $this->refuseStale($file, $schema);

        $loaded = sha1($schema);
        if ($this->loadedFrom($server, $database) === $loaded) {
            return;
        }

        $this->recreate($server, $database);
        $pdo = $server->getNativeConnection();
        if (!$pdo instanceof PDO) {
            throw new LogicException('Loading the schema dump needs the pdo_mysql driver.');
        }
        $pdo->exec("USE `$database`");
        $statement = $pdo->query($schema);
        // A multi-statement query reports an error only when its result is read.
        while ($statement !== false && $statement->nextRowset());
        $pdo->exec(sprintf("CREATE TABLE `%s` (dump CHAR(40) NOT NULL); INSERT INTO `%1\$s` VALUES ('%s')", self::LOADED_TABLE, $loaded));
    }

    /**
     * A dump symfony:schema wrote holds the hash of the migrations it ran; one another tool wrote is checked by the
     * migration versions it records against the migration files.
     */
    private function refuseStale(string $file, string $schema): void
    {
        if (preg_match('/^-- migrations: (\w+)$/m', $schema, $hash) === 1) {
            if ($hash[1] !== $this->migrationsHash()) {
                throw new RuntimeException(sprintf("%s is out of date with %s/: run 'vendor/bin/phpspec symfony:schema'.", $file, $this->settings->migrations));
            }

            return;
        }

        if (!is_dir($this->settings->migrations)) {
            return;
        }
        preg_match_all('/\\\\(Version\w+)\'/', $schema, $held);
        $files = array_map(static fn(string $path): string => basename($path, '.php'), glob($this->settings->migrations . '/Version*.php') ?: []);
        $missing = array_diff($files, $held[1]);
        $gone = array_diff($held[1], $files);

        if ($missing !== [] || $gone !== []) {
            throw new RuntimeException(sprintf(
                '%s is out of date with %s/ (missing: %s; no longer there: %s): regenerate it.',
                $file,
                $this->settings->migrations,
                implode(', ', $missing) ?: 'none',
                implode(', ', $gone) ?: 'none',
            ));
        }
    }

    private function createFromMapping(Connection $server, string $database): void
    {
        $this->recreate($server, $database);
        $em = $this->app->em();
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $this->app->shutdown();
    }

    private function migrate(Connection $server, string $database): void
    {
        $this->recreate($server, $database);
        $console = new Application($this->app->kernel());
        $console->setAutoExit(false);
        $output = new BufferedOutput();
        if ($console->run(new ArrayInput(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true, '--allow-no-migration' => true]), $output) !== 0) {
            throw new RuntimeException("Migrating the test database failed:\n" . $output->fetch());
        }
        $this->app->shutdown();
    }

    private function recreate(Connection $server, string $database): void
    {
        $server->executeStatement("DROP DATABASE IF EXISTS `$database`");
        $server->executeStatement("CREATE DATABASE `$database`");
        $this->tables = null;
    }

    /**
     * The hash of the dump $database was loaded from, null when it was not.
     */
    private function loadedFrom(Connection $server, string $database): ?string
    {
        $exists = $server->fetchOne('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', [$database, self::LOADED_TABLE]);

        return (int) $exists === 0 ? null : (string) $server->fetchOne(sprintf('SELECT dump FROM `%s`.`%s`', $database, self::LOADED_TABLE));
    }

    /**
     * Deletes the rows of the tables that hold any: one query finds them, one multi-statement DELETE empties them.
     * Never TRUNCATE (DDL, and slower on small tables) and never a counter reset: ids are read, not assumed.
     */
    private function deleteRows(): void
    {
        $connection = $this->app->connection();
        $this->tables ??= array_values(array_diff($connection->createSchemaManager()->listTableNames(), [self::VERSIONS_TABLE, self::LOADED_TABLE]));
        if ($this->tables === []) {
            return;
        }

        $withRows = $connection->fetchFirstColumn(implode(' UNION ALL ', array_map(
            static fn(string $table): string => "SELECT '$table' FROM DUAL WHERE EXISTS (SELECT 1 FROM `$table`)",
            $this->tables,
        )));
        if ($withRows === []) {
            return;
        }

        $delete = implode(' ', array_map(static fn(string $table): string => "DELETE FROM `$table` WHERE true;", $withRows));
        $connection->executeStatement("SET FOREIGN_KEY_CHECKS=0; $delete SET FOREIGN_KEY_CHECKS=1;");
    }

    private function migrationsHash(): string
    {
        $files = is_dir($this->settings->migrations) ? glob($this->settings->migrations . '/*.php') : [];
        sort($files);

        return sha1(implode("\n", array_map(static fn(string $file): string => basename($file) . ':' . sha1_file($file), $files ?: [])));
    }

    /**
     * Outside every seed, ends the static transaction and opens a fresh one. InnoDB keeps the row locks taken after a
     * savepoint when it rolls back to it, so only a full rollback frees them for another connection.
     */
    private function releaseLocks(): void
    {
        if (StaticDriver::getSavepointLevel() === 0 && StaticDriver::isKeepStaticConnections()) {
            StaticDriver::rollBack();
            StaticDriver::beginTransaction();
        }
    }

    private function static(bool $keep): void
    {
        if (StaticDriver::isKeepStaticConnections() !== $keep) {
            $this->app->shutdown();
            StaticDriver::setKeepStaticConnections($keep);
        }
    }

    private function resets(): bool
    {
        return $this->resetting > 0 || $this->settings->isolation === 'reset';
    }
}
