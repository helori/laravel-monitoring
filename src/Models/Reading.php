<?php

namespace Helori\LaravelMonitoring\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One reading of the server, every minute (see monitoring:record)
 */
class Reading extends Model
{
    public $timestamps = false;
    protected $guarded = [];

    /**
     * Numeric columns a series can be asked for
     */
    const METRICS = [
        'cpu_load', 'cpu_ratio', 'cpu_usage_ratio', 'disk_wait_ratio',
        'ram_used', 'ram_ratio',
        'disk_used', 'disk_ratio',
        'postgres_ram_used', 'postgres_ram_ratio', 'postgres_connections',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'cpu_cores' => 'integer',
        'cpu_load' => 'float',
        'cpu_ratio' => 'float',
        'cpu_usage_ratio' => 'float',
        'disk_wait_ratio' => 'float',
        'ram_total' => 'integer',
        'ram_used' => 'integer',
        'ram_ratio' => 'float',
        'disk_total' => 'integer',
        'disk_used' => 'integer',
        'disk_ratio' => 'float',
        'postgres_ram_used' => 'integer',
        'postgres_ram_ratio' => 'float',
        'postgres_connections' => 'integer',
        'postgres_max_connections' => 'integer',
    ];

    public function getTable()
    {
        return config('monitoring.tables.readings');
    }

    public function getConnectionName()
    {
        return config('monitoring.connection');
    }
}
