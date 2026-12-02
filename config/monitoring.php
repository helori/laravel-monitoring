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

    // Resources used by the app itself (several apps may share a server): CPU time,
    // memory peak and number of the HTTP requests, queued jobs and artisan commands,
    // added up per minute in the cache and saved with each reading. The cache store
    // must be shared by the web and console processes (not "array").
    'usage' => [
        'enabled' => env('MONITORING_USAGE', true),
        // null = the default store
        'cache_store' => env('MONITORING_USAGE_CACHE_STORE'),
        // A request taking this long (ms) counts as slow (app_slow_requests)
        'slow_ms' => (int) env('MONITORING_SLOW_MS', 1000),
        // The connection of the app's database, whose Postgres processes count in app_db_cpu_ratio
        // (Linux, with the processes below); null = the default connection
        'database_connection' => env('MONITORING_USAGE_DB_CONNECTION'),
        // Long-running commands: their jobs are measured, not the command as a whole
        'ignore_commands' => [
            'queue:work', 'queue:listen', 'horizon', 'horizon:work', 'horizon:supervisor',
            'schedule:work', 'octane:start', 'reverb:start', 'pulse:work', 'pulse:check',
        ],
    ],

    // The programs that used the CPU of the server since the previous reading, grouped
    // ("postgres mydb", "php-fpm www", "artisan queue:work (example.com)", "ffmpeg"…), Linux only
    'processes' => [
        'enabled' => env('MONITORING_PROCESSES', true),
        'limit' => 8,
    ],

    // Queries running for more than "seconds" on the database server, by database:
    // a query its page gave up on keeps running and takes the CPU (Postgres, MySQL)
    'long_queries' => [
        'enabled' => env('MONITORING_LONG_QUERIES', true),
        // null = the default connection
        'connection' => env('MONITORING_LONG_QUERIES_CONNECTION'),
        'seconds' => 60,
    ],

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
