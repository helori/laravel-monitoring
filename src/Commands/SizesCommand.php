<?php

namespace Helori\LaravelMonitoring\Commands;

use Helori\LaravelMonitoring\Models\Size;
use Helori\LaravelMonitoring\ServerMetrics;
use Illuminate\Console\Command;

/**
 * Size of the folders and databases, every hour from the scheduler.
 * Kept apart from monitoring:record: measuring a big folder can take minutes,
 * and would otherwise hold back the readings of the minute.
 */
class SizesCommand extends Command
{
    protected $signature = 'monitoring:sizes';

    protected $description = 'Saves the size of the monitored folders and databases';

    public function handle(): int
    {
        $now = now();

        $folders = [];
        foreach((array) config('monitoring.folders', []) as $label => $path){
            $folders[$label] = ServerMetrics::folderSize($path);
        }

        $connections = config('monitoring.databases') ?? [config('database.default')];

        Size::create([
            'created_at' => $now,
            'folders' => $folders,
            'databases' => ServerMetrics::databaseSizes((array) $connections),
        ]);

        Size::where('created_at', '<', $now->copy()->subDays((int) config('monitoring.keep_days')))->delete();

        return self::SUCCESS;
    }
}
