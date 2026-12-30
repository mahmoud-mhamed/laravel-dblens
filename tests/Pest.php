<?php

use MahmoudMhamed\DbLens\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * Use the scratch server in DBLENS_TEST_DB_URL as the `server` connection, or
 * skip the test. Example:
 *
 *   DBLENS_TEST_DB_URL=mysql://root@127.0.0.1:3306/dblens_test vendor/bin/pest
 */
function useServer(): Illuminate\Database\Connection
{
    $url = getenv('DBLENS_TEST_DB_URL');
    if (! $url) test()->markTestSkipped('DBLENS_TEST_DB_URL is not set.');
    config(['database.connections.server' => ['url' => $url, 'driver' => strstr($url, ':', true), 'prefix' => '']]);

    return Illuminate\Support\Facades\DB::connection('server');
}
