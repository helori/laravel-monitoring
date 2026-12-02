<?php

namespace Helori\LaravelMonitoring\Commands;

use Helori\LaravelMonitoring\Models\Reading;
use Helori\LaravelMonitoring\Processes;
use Helori\LaravelMonitoring\ServerMetrics;
use Helori\LaravelMonitoring\Usage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * One reading of the server (CPU, RAM, disk, Postgres), every minute from the scheduler.
 * On Linux the CPU use is the average since the previous reading, and the processes that
 * used it are listed; elsewhere (or on the first reading) the CPU use is sampled over 1 second.
 */
class RecordCommand extends Command
{
    protected $signature = 'monitoring:record';

    protected $description = 'Saves a reading of the server: CPU, RAM, disk and Postgres';

    public function handle(): int
    {
        $now = now();
        $cpu = ServerMetrics::cpu();
        $usage = $this->cpuUsage($now);
        $ram = ServerMetrics::ram();
        $disk = ServerMetrics::disk(config('monitoring.disk') ?: storage_path());

        $data = [
            'created_at' => $now,
            'cpu_cores' => $cpu['cores'] ?? null,
            'cpu_load' => $cpu['load'][0] ?? null,
            'cpu_ratio' => $cpu['ratio'] ?? null,
            'cpu_usage_ratio' => $usage['usage'],
            'disk_wait_ratio' => $usage['disk_wait'],
            'ram_total' => $ram['total'] ?? null,
            'ram_used' => $ram['used'] ?? null,
            'ram_ratio' => $ram['ratio'] ?? null,
            'disk_total' => $disk['total'] ?? null,
            'disk_used' => $disk['used'] ?? null,
            'disk_ratio' => $disk['ratio'] ?? null,
        ];

        if($connection = config('monitoring.postgres')){
            $postgres = ServerMetrics::postgres($connection);
            $data['postgres_ram_used'] = $postgres['ram_used'];
            $data['postgres_ram_ratio'] = ($postgres['ram_used'] !== null && !empty($ram['total']))
                ? round(100 * $postgres['ram_used'] / $ram['total'], 2) : null;
            $data['postgres_connections'] = $postgres['connections'];
            $data['postgres_max_connections'] = $postgres['max_connections'];
        }

        $shares = config('monitoring.processes.enabled') && $data['cpu_cores'] ? $this->processShares($now, $data['cpu_cores']) : null;
        if($shares !== null){
            $data['processes'] = Processes::topOf($shares, (int) config('monitoring.processes.limit', 8));
        }

        if(config('monitoring.usage.enabled')){
            $data += $this->usage($now, $data['cpu_cores']);
            $data['app_db_cpu_ratio'] = $this->databaseShare($shares);
        }

        if(config('monitoring.long_queries.enabled')){
            $data['long_queries'] = ServerMetrics::longQueries(
                config('monitoring.long_queries.connection'),
                (int) config('monitoring.long_queries.seconds', 60),
            );
        }

        Reading::create($data);

        Reading::where('created_at', '<', $now->copy()->subDays((int) config('monitoring.keep_days')))->delete();

        return self::SUCCESS;
    }

    /**
     * The CPU use since the previous reading, from the counters kept in the cache:
     * the average of the whole minute, not of the second the reading is taken
     * (when the apps' schedulers start together). Sampled over 1 second the first time.
     */
    protected function cpuUsage($now): array
    {
        $counters = ServerMetrics::cpuCounters();
        if($counters === null){
            return ServerMetrics::cpuUsage();
        }
        $store = Cache::store(config('monitoring.usage.cache_store'));
        $previous = $store->get('monitoring:cpu_counters');
        $store->put('monitoring:cpu_counters', ['t' => $now->getTimestamp(), 'counters' => $counters], 3600);

        $age = $previous ? $now->getTimestamp() - $previous['t'] : null;
        if($age === null || $age < 20 || $age > 900){
            return ServerMetrics::cpuUsage();
        }
        return ServerMetrics::cpuUsageBetween($previous['counters'], $counters);
    }

    /**
     * The share of the server used by the processes of the app's Postgres database since the
     * previous reading (null without the processes, or for another database server): the CPU
     * of its queries, that the app's own measure (PHP) cannot see
     */
    protected function databaseShare(?array $shares): ?float
    {
        $name = config('monitoring.usage.database_connection') ?: config('database.default');
        $label = Processes::databaseLabel(config("database.connections.$name"));
        if($shares === null || $label === null){
            return null;
        }
        return round($shares[$label]['cpu_ratio'] ?? 0, 2);
    }

    /**
     * The share of the server used by each program since the previous reading (null the first time)
     */
    protected function processShares($now, int $cores): ?array
    {
        $snapshot = Processes::snapshot();
        if($snapshot === null){
            return null;
        }
        $store = Cache::store(config('monitoring.usage.cache_store'));
        $previous = $store->get('monitoring:processes');
        $store->put('monitoring:processes', ['t' => microtime(true), 'processes' => $snapshot], 3600);

        $seconds = $previous ? microtime(true) - $previous['t'] : null;
        if($seconds === null || $seconds < 20 || $seconds > 900){
            return null;
        }
        return Processes::shares($previous['processes'], $snapshot, $seconds, $cores);
    }

    /**
     * What the app itself used since the previous reading: its share of the server's CPU
     * is its CPU time over the CPU time the cores offered meanwhile
     */
    protected function usage($now, ?int $cores): array
    {
        $usage = Usage::collect($now);
        $previous = Reading::where('created_at', '<', $now)->max('created_at');
        $seconds = $previous ? min(600, max(60, $now->getTimestamp() - \Carbon\Carbon::parse($previous)->getTimestamp())) : 60;
        $cpu = $usage['cpu_us'] / 1_000_000;

        return [
            'app_cpu_time' => round($cpu, 3),
            'app_cpu_ratio' => $cores ? round(100 * $cpu / ($cores * $seconds), 2) : null,
            'app_requests' => $usage['requests'],
            'app_jobs' => $usage['jobs'],
            'app_commands' => $usage['commands'],
            'app_response_time' => $usage['requests'] ? round($usage['request_ms'] / $usage['requests'], 1) : null,
            'app_slow_requests' => $usage['slow_requests'],
            'app_memory_peak' => $usage['memory_peak'] ?: null,
        ];
    }
}
