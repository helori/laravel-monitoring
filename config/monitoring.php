<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Storage of the readings
    |--------------------------------------------------------------------------
    | Database connection (null = default connection) and tables.
    */
    'connection' => env('MONITORING_DB_CONNECTION'),

    'tables' => [
        // One reading per minute: CPU, RAM, disk, Postgres
        'readings' => 'monitoring_readings',
        // One reading per hour: size of folders and databases (slow to measure)
        'sizes' => 'monitoring_sizes',
    ],

    // Readings older than this are deleted
    'keep_days' => env('MONITORING_KEEP_DAYS', 35),

    /*
    |--------------------------------------------------------------------------
    | Scheduling
    |--------------------------------------------------------------------------
    | When true, the package registers its commands in the scheduler:
    | monitoring:record every minute, monitoring:sizes every hour.
    | Set to false to schedule them yourself.
    */
    'schedule' => env('MONITORING_SCHEDULE', true),

    /*
    |--------------------------------------------------------------------------
    | What is measured
    |--------------------------------------------------------------------------
    */

    // A path on the disk to measure (total, used, free): the one holding the app's files
    'disk' => storage_path(),

    // Folders whose size is measured every hour, by label.
    // Symlinks are followed (storage/ is one on zero-downtime deploys).
    'folders' => [
        'storage' => storage_path(),
    ],

    // Database connections whose size is measured every hour
    // (null = the default connection). A database shared by several
    // connections is measured once.
    'databases' => null,

    // Connection of a Postgres server running on this machine, to measure
    // its RAM and its connections every minute (null = disabled)
    'postgres' => env('MONITORING_POSTGRES_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | API
    |--------------------------------------------------------------------------
    | Read by a dashboard or another service with the header "Authorization: Bearer <token>".
    | Without a token, the routes answer 404. Generate one with:
    | php artisan monitoring:token
    */
    'api' => [
        'token' => env('MONITORING_TOKEN'),
        'prefix' => env('MONITORING_API_PREFIX', 'api/monitoring'),
        'middleware' => ['throttle:60,1'],
        // A reading older than this means the scheduler is not running
        'stale_after_minutes' => 3,
        // Maximum number of points of a series (the interval grows to fit)
        'max_points' => 500,
    ],

];
