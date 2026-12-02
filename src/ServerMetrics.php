<?php

namespace Helori\LaravelMonitoring;

use Illuminate\Support\Facades\DB;

/**
 * Readings of the server. Every value is null when the system doesn't give it.
 *
 * Binaries are called by their full path: PHP-FPM and cron run with a short PATH
 * (no /usr/sbin, where sysctl is).
 */
class ServerMetrics
{
    /**
     * Used = total minus what is available for new allocations (reclaimable cache included),
     * not minus "free" which undercounts it.
     *
     * @return array{total: int, used: int, ratio: float}|null
     */
    public static function ram(): ?array
    {
        $total = $available = null;

        if(PHP_OS_FAMILY === 'Linux'){
            $meminfo = @file_get_contents('/proc/meminfo') ?: '';
            if(preg_match('/MemTotal:\s+(\d+) kB/', $meminfo, $t) && preg_match('/MemAvailable:\s+(\d+) kB/', $meminfo, $a)){
                $total = (int) $t[1] * 1024;
                $available = (int) $a[1] * 1024;
            }
        }else if(PHP_OS_FAMILY === 'Darwin'){
            $total = (int) self::shell('/usr/sbin/sysctl -n hw.memsize');
            $pageSize = (int) self::shell('/usr/sbin/sysctl -n hw.pagesize');
            $vmStat = self::shell('/usr/bin/vm_stat') ?? '';
            preg_match('/Pages free:\s+(\d+)/', $vmStat, $free);
            preg_match('/Pages inactive:\s+(\d+)/', $vmStat, $inactive);
            $available = ((int) ($free[1] ?? 0) + (int) ($inactive[1] ?? 0)) * $pageSize;
        }

        if(!$total){
            return null;
        }

        $used = $total - $available;
        return ['total' => $total, 'used' => $used, 'ratio' => round(100 * $used / $total, 2)];
    }

    /**
     * Load average (1, 5 and 15 minutes) relative to the number of logical cores:
     * 100 % = every core busy. On Linux the load also counts the processes waiting
     * for the disk, see cpuUsage() to tell them apart.
     *
     * @return array{cores: int, load: float[], ratio: float}|null
     */
    public static function cpu(): ?array
    {
        $cores = null;
        if(PHP_OS_FAMILY === 'Linux'){
            $cores = preg_match_all('/^processor\s*:/m', @file_get_contents('/proc/cpuinfo') ?: '')
                ?: (int) self::shell('/usr/bin/nproc');
        }else if(PHP_OS_FAMILY === 'Darwin'){
            $cores = (int) self::shell('/usr/sbin/sysctl -n hw.logicalcpu');
        }

        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        if(!$cores || !$load){
            return null;
        }

        return [
            'cores' => $cores,
            'load' => array_map(fn($l) => round($l, 2), $load),
            'ratio' => round(100 * $load[0] / $cores, 2),
        ];
    }

    /**
     * Cumulated CPU counters of the server since its boot (the first line of /proc/stat), Linux only
     *
     * @return int[]|null
     */
    public static function cpuCounters(): ?array
    {
        if(PHP_OS_FAMILY !== 'Linux'){
            return null;
        }
        $line = strtok(trim(@file_get_contents('/proc/stat') ?: ''), "\n");
        $counters = array_map('intval', array_slice(preg_split('/\s+/', trim((string) $line)), 1));
        return $counters ?: null;
    }

    /**
     * Use of the CPU and wait for the disk between two readings of cpuCounters():
     * over a whole minute, the average of the minute
     *
     * @return array{usage: ?float, disk_wait: ?float}
     */
    public static function cpuUsageBetween(array $before, array $after): array
    {
        $deltas = [];
        foreach($after as $i => $value){
            $deltas[$i] = $value - ($before[$i] ?? 0);
        }
        // guest and guest_nice (9th and 10th) are already counted in user and nice
        [$user, $nice, $system, $idle, $iowait, $irq, $softirq, $steal] = array_pad($deltas, 8, 0);
        $total = array_sum(array_slice(array_pad($deltas, 8, 0), 0, 8));

        if($total <= 0){
            return ['usage' => null, 'disk_wait' => null];
        }
        return [
            'usage' => round(100 * ($user + $nice + $system + $irq + $softirq + $steal) / $total, 2),
            'disk_wait' => round(100 * $iowait / $total, 2),
        ];
    }

    /**
     * Real use of the CPU (computing) and wait for the disk (iowait), sampled over 1 second:
     * the counters of /proc/stat add up since the boot, a single reading says nothing.
     * The load average mixes both: knowing which one saturates tells what to upsize.
     * macOS doesn't count the disk wait as a CPU state: only the use is given.
     *
     * @return array{usage: ?float, disk_wait: ?float}
     */
    public static function cpuUsage(): array
    {
        if(PHP_OS_FAMILY === 'Linux'){
            $before = self::cpuCounters() ?? [];
            usleep(1_000_000);
            return self::cpuUsageBetween($before, self::cpuCounters() ?? []);
        }

        if(PHP_OS_FAMILY === 'Darwin'){
            // 2 samples 1 s apart, the first one (taken at launch) is not reliable
            preg_match_all('/CPU usage:\s*([\d.]+)% user,\s*([\d.]+)% sys,/', self::shell('/usr/bin/top -l 2 -n 0 -s 1') ?? '', $m);
            if(!empty($m[0])){
                $last = count($m[0]) - 1;
                return ['usage' => round((float) $m[1][$last] + (float) $m[2][$last], 2), 'disk_wait' => null];
            }
        }

        return ['usage' => null, 'disk_wait' => null];
    }

    /**
     * The disk holding the given path
     *
     * @return array{total: int, used: int, free: int, ratio: float}|null
     */
    public static function disk(string $path): ?array
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        if(!$total || $free === false){
            return null;
        }

        $used = $total - $free;
        return ['total' => (int) $total, 'used' => (int) $used, 'free' => (int) $free, 'ratio' => round(100 * $used / $total, 2)];
    }

    /**
     * Size of a folder in bytes (slow on a big folder: du, or a walk through the files)
     */
    public static function folderSize(string $path): ?int
    {
        // storage/ is a symlink to the shared folder on zero-downtime deploys:
        // du on the link itself measures 0, so measure its target
        $path = realpath($path) ?: $path;
        if(!is_dir($path)){
            return null;
        }

        $du = self::shell('/usr/bin/du -sk '.escapeshellarg($path).' 2>/dev/null');
        if($du && preg_match('/^(\d+)/', $du, $m) && (int) $m[1] > 0){
            return (int) $m[1] * 1024;
        }

        try{
            $size = 0;
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach($files as $file){
                if($file->isFile()){
                    $size += $file->getSize();
                }
            }
            return $size;
        }catch(\Throwable $e){
            return null;
        }
    }

    /**
     * Size of the database behind a connection, in bytes
     */
    public static function databaseSize(string $connection): ?int
    {
        try{
            $db = DB::connection($connection);
            return match($db->getDriverName()){
                'pgsql' => (int) $db->selectOne('SELECT pg_database_size(current_database()) AS size')->size,
                'mysql', 'mariadb' => (int) $db->selectOne('SELECT SUM(data_length + index_length) AS size FROM information_schema.tables WHERE table_schema = DATABASE()')->size,
                'sqlite' => ($file = $db->getConfig('database')) && is_file($file) ? (int) filesize($file) : null,
                default => null,
            };
        }catch(\Throwable $e){
            return null;
        }
    }

    /**
     * Sizes of the databases behind the given connections, by connection name.
     * A database shared by several connections is measured once.
     *
     * @param string[] $connections
     * @return array<string, ?int>
     */
    public static function databaseSizes(array $connections): array
    {
        $sizes = $seen = [];
        foreach($connections as $connection){
            $config = config("database.connections.$connection", []);
            $key = ($config['host'] ?? '').':'.($config['port'] ?? '').'/'.($config['database'] ?? $connection);
            if(isset($seen[$key])){
                continue;
            }
            $seen[$key] = true;
            $sizes[$connection] = self::databaseSize($connection);
        }
        return $sizes;
    }

    /**
     * RAM used by the Postgres server running on this machine, and its client connections.
     *
     * Summing the RSS of the postgres processes counts shared_buffers (memory mapped by
     * all of them) once per process: that overcount is removed and shared_buffers added once.
     *
     * @return array{ram_used: ?int, connections: ?int, max_connections: ?int}
     */
    public static function postgres(string $connection): array
    {
        $result = ['ram_used' => null, 'connections' => null, 'max_connections' => null];

        try{
            $db = DB::connection($connection);
            if($db->getDriverName() !== 'pgsql'){
                return $result;
            }

            $units = ['8kB' => 8192, 'kB' => 1024, 'MB' => 1048576, 'GB' => 1073741824];
            $settings = collect($db->select("SELECT name, setting, unit FROM pg_settings WHERE name IN ('shared_buffers', 'max_connections')"))->keyBy('name');
            $sharedBuffers = isset($settings['shared_buffers'])
                ? (int) $settings['shared_buffers']->setting * ($units[$settings['shared_buffers']->unit] ?? 1)
                : 0;

            $result['max_connections'] = isset($settings['max_connections']) ? (int) $settings['max_connections']->setting : null;
            // Client connections only (web, workers…), not Postgres's own background processes
            $result['connections'] = (int) $db->selectOne("SELECT count(*) AS c FROM pg_stat_activity WHERE backend_type = 'client backend'")->c;
        }catch(\Throwable $e){
            return $result;
        }

        $ps = self::shell('/bin/ps -eo comm=,rss=');
        if($ps !== null){
            $rss = $count = 0;
            foreach(explode("\n", $ps) as $line){
                // comm is "postgres" on Linux, its full path on macOS
                if(preg_match('/^\s*(.+?)\s+(\d+)\s*$/', $line, $m) && str_starts_with(basename($m[1]), 'postgres')){
                    $rss += (int) $m[2] * 1024;
                    $count++;
                }
            }
            if($count > 0){
                $result['ram_used'] = $sharedBuffers + max(0, $rss - $count * $sharedBuffers);
            }
        }

        return $result;
    }

    /**
     * Queries running for more than $seconds on the database server behind a connection,
     * by database: a query its page gave up on keeps running on the server and takes the CPU.
     * Every database of the server the connection's user can see (Postgres, MySQL / MariaDB).
     *
     * @return array<int, array{database: ?string, count: int, longest: int}>|null
     */
    public static function longQueries(?string $connection, int $seconds = 60): ?array
    {
        try{
            $db = DB::connection($connection);
            $rows = match($db->getDriverName()){
                'pgsql' => $db->select(
                    "SELECT datname AS db, count(*) AS c, max(extract(epoch FROM now() - query_start)) AS longest
                     FROM pg_stat_activity
                     WHERE state = 'active' AND backend_type = 'client backend' AND pid <> pg_backend_pid()
                       AND query_start < now() - make_interval(secs => ?)
                     GROUP BY datname ORDER BY longest DESC", [$seconds]),
                'mysql', 'mariadb' => $db->select(
                    "SELECT db, count(*) AS c, max(time) AS longest
                     FROM information_schema.processlist
                     WHERE command = 'Query' AND time > ? AND id <> CONNECTION_ID()
                     GROUP BY db ORDER BY longest DESC", [$seconds]),
                default => null,
            };
        }catch(\Throwable $e){
            return null;
        }
        if($rows === null){
            return null;
        }
        return array_map(fn($r) => ['database' => $r->db, 'count' => (int) $r->c, 'longest' => (int) $r->longest], $rows);
    }

    /**
     * What the server runs, shown next to the readings
     */
    public static function system(): array
    {
        return [
            'hostname' => gethostname() ?: null,
            'os' => PHP_OS_FAMILY.' '.php_uname('r'),
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
        ];
    }

    protected static function shell(string $command): ?string
    {
        if(!function_exists('shell_exec')){
            return null;
        }
        $output = @shell_exec($command);
        return is_string($output) && trim($output) !== '' ? trim($output) : null;
    }
}
