<?php

namespace Helori\LaravelMonitoring\Tests;

use Helori\LaravelMonitoring\MonitoringServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app)
    {
        return [MonitoringServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.default', 'testing');

        // SQLite in memory by default; TEST_DB_DRIVER=pgsql|mysql|mariadb runs the suite on a real server
        // (TEST_DB_HOST, TEST_DB_PORT, TEST_DB_DATABASE, TEST_DB_USERNAME, TEST_DB_PASSWORD)
        if($driver = env('TEST_DB_DRIVER')){
            $app['config']->set('database.connections.testing', array_merge($app['config']->get("database.connections.$driver"), [
                'host' => env('TEST_DB_HOST', '127.0.0.1'),
                'port' => env('TEST_DB_PORT', $driver === 'pgsql' ? 5432 : 3306),
                'database' => env('TEST_DB_DATABASE', 'packages_test'),
                'username' => env('TEST_DB_USERNAME', 'root'),
                'password' => env('TEST_DB_PASSWORD', ''),
            ]));
        }
        $app['config']->set('app.timezone', 'Europe/Paris');
        $app['config']->set('monitoring.api.token', 'secret-token');
    }
}
