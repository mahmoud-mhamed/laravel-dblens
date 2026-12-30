<?php

namespace MahmoudMhamed\DbLens\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Facade;
use MahmoudMhamed\DbLens\Support\Recording\RecordingDatabaseManager;
use MahmoudMhamed\DbLens\Support\Schema\SchemaDiff;
use RuntimeException;

/**
 * Works out what the app's migrations build by running each one against a
 * connection that has no server: their statements are read, not executed. No
 * database is created, and the real one isn't touched. For the console only,
 * and for MySQL and MariaDB.
 *
 * It follows structure, not data: queries find nothing. A migration that needs
 * a row to go on is reported as a problem.
 */
class MigrationReader
{
    /** @var array<int,string> */
    private array $refusals = [];

    public function __construct(protected ConnectionManager $cm, protected SchemaSnapshot $snapshot) {}

    /**
     * @return array{
     *     structure:array<string,array<string,mixed>>,
     *     origins:array<string,string>,
     *     problems:array<string,array<int,string>>,
     *     count:int,
     * } origins: SchemaDiff key => the migration that last set it
     */
    public function read(string $connection): array
    {
        $live = $this->cm->connection($connection);
        if ($this->cm->driver($connection)->name() !== 'mysql') throw new RuntimeException('Reading migrations is only supported on MySQL and MariaDB.');
        $version = (string) $live->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        $isMaria = str_contains($version, 'MariaDB');

        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));

        // Migrations run on the app's default connection. Reading the same database
        // through another one, such as a read-only user's, is still about those.
        $default = (string) config('database.default');
        $runsOn = $this->sameDatabase($connection, $default) ? $default : $connection;

        $pdo = $live->getPdo();
        $askServer = fn (string $sql) => $pdo->query($sql)->fetchAll(\PDO::FETCH_OBJ);

        return $this->withoutDatabase($version, $askServer, function (RecordingDatabaseManager $db) use ($connection, $runsOn, $migrator, $files, $isMaria) {
            $db->alias($connection, $runsOn);
            $target = $db->connection($runsOn);
            $prefix = $target->getTablePrefix();
            $structure = $origins = $problems = [];

            // Take note of what a migration did: where each part comes from, and what went wrong.
            $finish = function (string $name) use ($db, $target, $prefix, $isMaria, &$structure, &$origins, &$problems) {
                $touched = $target->reader->touched;
                $target->reader->touched = [];
                $now = $this->normalise(array_intersect_key($target->reader->tables, $touched), $prefix, $isMaria);
                foreach ((new SchemaDiff(array_intersect_key($structure, $touched), $now))->lines() as [$kind, , , $key]) {
                    if ($kind === 'removed') unset($origins[$key]);
                    else $origins[$key] = $name;
                }
                $structure = array_diff_key($structure, $touched) + $now;
                $noted = $this->refusals;
                $this->refusals = [];
                foreach ($db->getConnections() as $each) array_push($noted, ...$each->takeProblems());
                foreach (array_unique($noted) as $problem) {
                    // What stopped the migration is there already.
                    if (! str_contains(implode("\n", $problems[$name] ?? []), $problem)) $problems[$name][] = $problem;
                }
            };

            $squashed = $this->loadSchemaDump($runsOn, $target);
            if ($squashed !== null) $finish('the schema dump');

            $files = array_diff_key($files, array_flip($squashed ?? []));
            $migrator->requireFiles(array_values($files));
            foreach ($files as $name => $path) {
                ob_start();
                try {
                    $migration = (fn () => $this->resolvePath($path))->call($migrator);
                    $db->setDefaultConnection($migration->getConnection() ?: $runsOn);
                    if (method_exists($migration, 'up') && (! method_exists($migration, 'shouldRun') || $migration->shouldRun())) $migration->up();
                } catch (\Throwable $e) {
                    $why = $e instanceof QueryException && $e->getPrevious() ? $e->getPrevious()->getMessage() : $e->getMessage();
                    $problems[$name][] = "It stopped at line {$this->lineIn($e, $path)}: {$why}";
                } finally {
                    ob_end_clean();
                }
                $finish($name);
            }

            return ['structure' => $structure, 'origins' => $origins, 'problems' => $problems, 'count' => count($files)];
        });
    }

    private function sameDatabase(string $a, string $b): bool
    {
        if ($a === $b) return true;
        $place = function (string $name) {
            $config = $this->cm->configuration($name);

            return array_map(fn ($key) => (string) ($config[$key] ?? ''), ['host', 'port', 'unix_socket', 'database', 'prefix']);
        };

        return config("database.connections.{$b}") !== null && $place($a) === $place($b);
    }

    private function normalise(array $tables, string $prefix, bool $isMaria): array
    {
        foreach ($tables as &$t) {
            // MariaDB stores json as longtext, and says so.
            if ($isMaria) foreach ($t['columns'] as &$c) if ($c['type'] === 'json') $c['type'] = 'longtext';
            unset($c);
            $rows = [];
            foreach ($t['foreign_keys'] as $fk) {
                foreach ($fk['columns'] as $i => $column) $rows[] = ['column' => $column, 'foreign_column' => $fk['foreign_columns'][$i] ?? ''] + $fk;
            }
            $t['foreign_keys'] = $rows;
        }

        return $this->snapshot->normalise($tables, 'mysql', $prefix);
    }

    /** Laravel loads a squashed schema first. @return ?array<int,string> the migrations it stands for, or null without one */
    private function loadSchemaDump(string $connection, $target): ?array
    {
        foreach (['dump', 'sql'] as $extension) {
            $path = database_path("schema/{$connection}-schema.{$extension}");
            if (! is_file($path)) continue;
            $sql = file_get_contents($path);
            $target->unprepared($sql);
            $names = [];
            preg_match_all('/INSERT INTO `[^`]*migrations`[^;]*;/i', $sql, $inserts);
            foreach ($inserts[0] as $insert) {
                preg_match_all("/\(\d+,\s*'([^']+)',\s*\d+\)/", $insert, $rows);
                array_push($names, ...$rows[1]);
            }

            return $names;
        }

        return null;
    }

    /** The line of the migration itself, when the error came from deeper. */
    private function lineIn(\Throwable $e, string $path): int|string
    {
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $frame) {
            if (isset($frame['file']) && realpath($frame['file']) === realpath($path)) return $frame['line'];
        }

        return '?';
    }

    /**
     * Swap the app's database manager for a recording one while $work runs.
     * Whatever still holds the real manager is refused, not let through.
     */
    private function withoutDatabase(string $version, \Closure $askServer, callable $work): array
    {
        $app = app();
        $real = $app['db'];
        $recording = (new RecordingDatabaseManager($app, $app['db.factory']))->useServer($version, $askServer);
        $names = array_keys(config('database.connections'));
        foreach ($names as $name) $recording->connection($name);

        $refuse = function () {
            $this->refusals[] = $why = 'It reached for the real database, which was refused.';
            throw new RuntimeException($why);
        };
        $active = true;
        foreach ($real->getConnections() as $open) {
            $open->beforeExecuting(function () use (&$active, $refuse) {
                if ($active) $refuse();
            });
        }
        $extensions = (fn () => $this->extensions)->call($real);
        foreach ($names as $name) $real->extend($name, $refuse);

        $config = config()->all();
        config(MigrationSandbox::QUIET);
        $app->instance('db', $recording);
        Facade::clearResolvedInstance('db');
        Facade::clearResolvedInstance('db.schema');
        Model::setConnectionResolver($recording);

        try {
            return $work($recording);
        } finally {
            $active = false;
            (fn () => $this->extensions = $extensions)->call($real);
            config($config);
            $app->instance('db', $real);
            Facade::clearResolvedInstance('db');
            Facade::clearResolvedInstance('db.schema');
            Model::setConnectionResolver($real);
        }
    }
}
