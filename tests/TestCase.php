<?php

namespace MahmoudMhamed\DbLens\Tests;

use MahmoudMhamed\DbLens\DbLensServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [DbLensServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('dblens.connections', ['sqlite']);

        // The suite runs in the `testing` environment, where the package
        // registers its routes only if enable_production is on.
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('dblens.enable_production', true);
        $app['config']->set('dblens.viewer', [
            'enabled' => true,
            'path' => 'dblens',
            'middleware' => ['web'],
        ]);
    }
}
