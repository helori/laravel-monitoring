<?php

namespace Helori\LaravelMonitoring;

use Helori\LaravelMonitoring\Commands\RecordCommand;
use Helori\LaravelMonitoring\Commands\SizesCommand;
use Helori\LaravelMonitoring\Commands\TokenCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class MonitoringServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../config/monitoring.php', 'monitoring');
    }

    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');

        $this->publishes([
            __DIR__.'/../config/monitoring.php' => config_path('monitoring.php'),
        ], 'monitoring-config');

        if($this->app->runningInConsole()){
            $this->commands([RecordCommand::class, SizesCommand::class, TokenCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function(Schedule $schedule){
            if(!config('monitoring.schedule')){
                return;
            }
            // In the background: the CPU sampling takes 1 s and the sizes can take
            // minutes, they must not hold back the other scheduled tasks
            $schedule->command(RecordCommand::class)->everyMinute()->withoutOverlapping(10)->runInBackground();
            $schedule->command(SizesCommand::class)->hourly()->withoutOverlapping(120)->runInBackground();
        });
    }
}
