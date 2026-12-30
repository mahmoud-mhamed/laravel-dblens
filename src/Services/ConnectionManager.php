<?php

namespace MahmoudMhamed\DbLens\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use MahmoudMhamed\DbLens\Support\Drivers\DriverInterface;
use MahmoudMhamed\DbLens\Support\Drivers\MySqlDriver;
use MahmoudMhamed\DbLens\Support\Drivers\PgsqlDriver;
use MahmoudMhamed\DbLens\Support\Drivers\SqliteDriver;
use MahmoudMhamed\DbLens\Support\Drivers\SqlServerDriver;

class ConnectionManager
{
    /**
     * Return the list of connection names DbLens may use.
     *
     * @return array<int,string>
     */
    public function available(): array
    {
        $all = array_keys(config('database.connections', []));
        $allowed = (array) config('dblens.connections.allowed', []);
        if (empty($allowed)) {
            return $all;
        }
        return array_values(array_intersect($all, $allowed));
    }

    public function default(): string
    {
        $cfg = config('dblens.connections.default') ?: config('database.default');
        $available = $this->available();
        if (in_array($cfg, $available, true)) {
            return $cfg;
        }
        if (! empty($available)) {
            return $available[0];
        }
        throw new InvalidArgumentException('DbLens: no usable database connection.');
    }

    public function assertAllowed(string $name): void
    {
        if (! in_array($name, $this->available(), true)) {
            throw new InvalidArgumentException("DbLens: connection [{$name}] is not allowed.");
        }
    }

    public function connection(string $name): Connection
    {
        $this->assertAllowed($name);
        return DB::connection($name);
    }

    /**
     * A query on a table, by the name the database lists it under. That name has
     * the connection's prefix already, so the builder mustn't add it again.
     */
    public function table(string $connection, string $table): Builder
    {
        $driver = $this->driver($connection);

        return $driver->connection()->query()->from(new Expression($driver->quoteIdentifier($table)));
    }

    /** A connection's settings, with a `url` taken apart. Doesn't connect. */
    public function configuration(string $name): array
    {
        return (new ConfigurationUrlParser())->parseConfiguration((array) config("database.connections.{$name}", []));
    }

    public function driver(string $name): DriverInterface
    {
        $conn = $this->connection($name);
        return match ($conn->getDriverName()) {
            'mysql', 'mariadb' => new MySqlDriver($conn),
            'pgsql' => new PgsqlDriver($conn),
            'sqlite' => new SqliteDriver($conn),
            'sqlsrv' => new SqlServerDriver($conn),
            default => throw new InvalidArgumentException('DbLens: driver ['.$conn->getDriverName().'] not supported yet.'),
        };
    }

    public function databaseName(string $connection): string
    {
        return (string) $this->connection($connection)->getDatabaseName();
    }
}
