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
        $app['config']->set('app.timezone', 'Europe/Paris');
        $app['config']->set('monitoring.api.token', 'secret-token');
    }
}
