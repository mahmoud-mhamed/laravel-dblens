<?php

namespace MahmoudMhamed\DbLens\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Finds out what the app's migrations build, by running them on a new, empty
 * database that is dropped afterwards. For the console only.
 *
 * While they run, every connection of the app points at that database, so a
 * migration that names another connection can't reach a real one. Queued jobs,
 * mail and cache writes go nowhere.
 */
class MigrationSandbox
{
    /** Settings that send queued jobs, mail and cache writes nowhere. */
    public const QUIET = [
        'queue.connections.dblens_none' => ['driver' => 'null'], 'queue.default' => 'dblens_none',
        'cache.stores.dblens_none' => ['driver' => 'array'], 'cache.default' => 'dblens_none',
        'mail.mailers.dblens_none' => ['transport' => 'array'], 'mail.default' => 'dblens_none',
    ];

    public function __construct(protected ConnectionManager $cm, protected SchemaSnapshot $snapshot) {}

    /** @return array<string,array<string,mixed>> the structure, as SchemaSnapshot gives it */
    public function structure(string $connection): array
    {
        $live = $this->cm->connection($connection);
        $driver = $live->getDriverName();
        $name = 'dblens_scratch_' . Str::lower(Str::random(12));

        $config = $live->getConfig();
        unset($config['read'], $config['write'], $config['url'], $config['name']);
        $config['database'] = $driver === 'sqlite' ? sys_get_temp_dir() . "/{$name}.sqlite" : $name;
        if ($live->getDatabaseName() === ':memory:') {
            throw new RuntimeException('An in-memory SQLite database can\'t be compared with migrations.');
        }

        match ($driver) {
            'mysql', 'mariadb' => $live->unprepared("CREATE DATABASE `{$name}` CHARACTER SET " . ($config['charset'] ?? 'utf8mb4') . (empty($config['collation']) ? '' : " COLLATE {$config['collation']}")),
            'pgsql' => $live->unprepared("CREATE DATABASE \"{$name}\""),
            'sqlsrv' => $live->unprepared("CREATE DATABASE [{$name}]"),
            'sqlite' => touch($config['database']),
            default => throw new RuntimeException("Comparing with migrations isn't supported on [{$driver}]."),
        };

        $original = config()->all();
        try {
            foreach (array_keys(config('database.connections')) as $each) {
                config(["database.connections.{$each}" => $config]);
                DB::purge($each);
            }
            config(self::QUIET);

            // The same connection name, so that its schema dump is found too.
            if (Artisan::call('migrate', ['--database' => $connection, '--force' => true]) !== 0) {
                throw new RuntimeException('The migrations failed: ' . trim(Artisan::output()));
            }

            return $this->snapshot->take($connection, includeHidden: true);
        } finally {
            $names = array_keys(config('database.connections'));
            config($original);
            foreach ($names as $each) DB::purge($each);

            match ($driver) {
                'mysql', 'mariadb' => DB::connection($connection)->unprepared("DROP DATABASE `{$name}`"),
                'pgsql' => DB::connection($connection)->unprepared("DROP DATABASE \"{$name}\""),
                // It stays in use for a while by connections kept in a pool.
                'sqlsrv' => DB::connection($connection)->unprepared("ALTER DATABASE [{$name}] SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE [{$name}]"),
                'sqlite' => @unlink($config['database']),
            };
        }
    }
}
