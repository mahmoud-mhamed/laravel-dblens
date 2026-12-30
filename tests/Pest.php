<?php

use MahmoudMhamed\DbLens\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * Use the scratch server in DBLENS_TEST_DB_URL as the `server` connection, or
 * skip the test. Examples:
 *
 *   DBLENS_TEST_DB_URL=mysql://root@127.0.0.1:3306/dblens_test vendor/bin/pest
 *   DBLENS_TEST_DB_URL=pgsql://postgres:secret@127.0.0.1:5432/dblens_test vendor/bin/pest
 *
 * @param  string  $drivers  skip the test on others
 */
function useServer(string $drivers = 'mysql|mariadb|pgsql|sqlsrv'): Illuminate\Database\Connection
{
    $url = getenv('DBLENS_TEST_DB_URL');
    if (! $url) test()->markTestSkipped('DBLENS_TEST_DB_URL is not set.');
    config(['database.connections.server' => ['url' => $url, 'driver' => strstr($url, ':', true), 'prefix' => '']]);
    if (! preg_match("/^({$drivers}):/", $url)) test()->markTestSkipped("Only for {$drivers}.");

    return Illuminate\Support\Facades\DB::connection('server');
}

/** A new, empty database on that server, as the connection $name. */
function emptyDatabase(string $name, string $database): void
{
    $server = useServer();
    Illuminate\Support\Facades\DB::purge($name);
    dropDatabase($database);
    $server->unprepared("CREATE DATABASE {$database}");
    $charset = match ($server->getDriverName()) {
        'mysql', 'mariadb' => ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'],
        'pgsql' => ['charset' => 'utf8'],
        default => [],
    };
    config(["database.connections.{$name}" => ['database' => $database] + $charset + Illuminate\Support\Arr::except($server->getConfig(), ['url', 'name'])]);
}

function dropDatabase(string $database): void
{
    useServer()->unprepared(match (useServer()->getDriverName()) {
        'pgsql' => "DROP DATABASE IF EXISTS {$database} WITH (FORCE)",
        'sqlsrv' => "IF DB_ID('{$database}') IS NOT NULL BEGIN ALTER DATABASE {$database} SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE {$database} END",
        default => "DROP DATABASE IF EXISTS {$database}",
    });
}

/** @return array<int,string> databases on that server whose name starts like this */
function databasesLike(string $prefix): array
{
    return array_column(useServer()->select(match (useServer()->getDriverName()) {
        'pgsql' => 'SELECT datname AS name FROM pg_database WHERE datname LIKE ?',
        'sqlsrv' => 'SELECT name FROM sys.databases WHERE name LIKE ?',
        default => 'SELECT SCHEMA_NAME AS name FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE ?',
    }, ["{$prefix}%"]), 'name');
}

/** Bytes as this database reads them in SQL. */
function bytesIn(Illuminate\Database\Connection $on, string $bytes): string
{
    $hex = bin2hex($bytes);

    return ['pgsql' => "'\\x{$hex}'", 'sqlsrv' => "0x{$hex}"][$on->getDriverName()] ?? "X'{$hex}'";
}
