<?php

namespace Helori\LaravelMonitoring\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Size of the folders and databases, every hour (see monitoring:sizes)
 */
class Size extends Model
{
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'created_at' => 'datetime',
        'folders' => 'array',
        'databases' => 'array',
    ];

    public function getTable()
    {
        return config('monitoring.tables.sizes');
    }

    public function getConnectionName()
    {
        return config('monitoring.connection');
    }
}
