<?php

namespace Helori\LaravelMonitoring;

use Helori\LaravelMonitoring\Commands\RecordCommand;
use Helori\LaravelMonitoring\Commands\SizesCommand;
use Helori\LaravelMonitoring\Commands\TokenCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class MonitoringServiceProvider extends ServiceProvider
{
    // Start of the request or command, as early as a package can see it (see Usage)
    protected ?array $started = null;

    public function register()
    {
        $this->started = Usage::snapshot();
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

        if(config('monitoring.usage.enabled')){
            $this->measureUsage();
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

    /**
     * CPU time and memory of each request, queued job and command, added up per minute (see Usage).
     * Long-running commands (queue workers…) are not measured as a whole: their jobs are.
     */
    protected function measureUsage(): void
    {
        $this->app->terminating(function(){
            if(!$this->app->runningInConsole()){
                $started = $this->started;
                if(defined('LARAVEL_START')){
                    $started['time'] = LARAVEL_START;
                }
                Usage::record('requests', $started);
                return;
            }
            $command = $_SERVER['argv'][1] ?? null;
            if($command && !in_array($command, config('monitoring.usage.ignore_commands', []), true) && !$this->app->runningUnitTests()){
                Usage::record('commands', $this->started);
            }
        });

        // Jobs run on the sync connection are already counted in the request or command that ran them
        $jobs = [];
        Event::listen(JobProcessing::class, function(JobProcessing $event) use (&$jobs){
            if($event->connectionName !== 'sync'){
                if(function_exists('memory_reset_peak_usage')){
                    memory_reset_peak_usage();
                }
                $jobs[spl_object_id($event->job)] = Usage::snapshot();
            }
        });
        $finished = function($event) use (&$jobs){
            $id = spl_object_id($event->job);
            if(isset($jobs[$id])){
                Usage::record('jobs', $jobs[$id]);
                unset($jobs[$id]);
            }
        };
        Event::listen(JobProcessed::class, $finished);
        Event::listen(JobFailed::class, $finished);
        Event::listen(JobExceptionOccurred::class, $finished);
    }
}
