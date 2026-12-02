<?php

namespace Helori\LaravelMonitoring\Commands;

use Helori\LaravelMonitoring\Models\Reading;
use Helori\LaravelMonitoring\ServerMetrics;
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

        Reading::create($data);

        Reading::where('created_at', '<', $now->copy()->subDays((int) config('monitoring.keep_days')))->delete();

        return self::SUCCESS;
    }
}
