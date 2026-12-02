<?php

namespace Helori\LaravelMonitoring\Commands;

use Helori\LaravelMonitoring\Models\Reading;
use Helori\LaravelMonitoring\ServerMetrics;
use Helori\LaravelMonitoring\Usage;
use Illuminate\Console\Command;

/**
 * One reading of the server (CPU, RAM, disk, Postgres), every minute from the scheduler.
 * Takes about 1 second: the CPU use is sampled over 1 second.
 */
class RecordCommand extends Command
{
    protected $signature = 'monitoring:record';

    protected $description = 'Saves a reading of the server: CPU, RAM, disk and Postgres';

    public function handle(): int
    {
        $now = now();
        $cpu = ServerMetrics::cpu();
        $usage = ServerMetrics::cpuUsage();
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

        if(config('monitoring.usage.enabled')){
            $data += $this->usage($now, $data['cpu_cores']);
        }

        Reading::create($data);

        Reading::where('created_at', '<', $now->copy()->subDays((int) config('monitoring.keep_days')))->delete();

        return self::SUCCESS;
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
            'app_memory_peak' => $usage['memory_peak'] ?: null,
        ];
    }
}
