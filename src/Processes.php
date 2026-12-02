<?php

namespace Helori\LaravelMonitoring;

/**
 * The processes that used the CPU of the server between two readings, grouped by program
 * ("postgres mydb", "php-fpm www", "artisan queue:work (example.com)", "ffmpeg"…), Linux only:
 * what the app's own measure (Usage) cannot see, such as the database server or the programs
 * the apps launch.
 *
 * A snapshot holds the CPU time of each process since it started (/proc/<pid>/stat);
 * the difference between two snapshots is what each one used meanwhile.
 */
class Processes
{
    /**
     * CPU time (in clock ticks), start time and label of every process: [pid => [ticks, start, label]]
     *
     * @return array<int, array{0: int, 1: int, 2: string}>|null
     */
    public static function snapshot(): ?array
    {
        if(PHP_OS_FAMILY !== 'Linux' || !is_dir('/proc')){
            return null;
        }

        $processes = [];
        foreach(glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir){
            $stat = self::parseStat((string) @file_get_contents("$dir/stat"));
            // Gone meanwhile, or a zombie
            if(!$stat || $stat['state'] === 'Z'){
                continue;
            }
            $cmdline = trim(str_replace("\0", ' ', (string) @file_get_contents("$dir/cmdline")));
            $processes[(int) basename($dir)] = [$stat['ticks'], $stat['start'], $cmdline !== '' ? $cmdline : $stat['name']];
        }

        return self::labelled($processes);
    }

    /**
     * A line of /proc/<pid>/stat: name, state, CPU time (user + system, in ticks) and start time
     *
     * @return array{name: string, state: string, ticks: int, start: int}|null
     */
    public static function parseStat(string $stat): ?array
    {
        // The name is between parentheses and may hold spaces or parentheses: the fields come after the last ")"
        $open = strpos($stat, '(');
        $end = strrpos($stat, ')');
        if($open === false || $end === false){
            return null;
        }
        // From field 3 (state): utime and stime are fields 14 and 15, starttime field 22
        $fields = explode(' ', trim(substr($stat, $end + 2)));
        if(count($fields) < 20){
            return null;
        }
        return [
            'name' => substr($stat, $open + 1, $end - $open - 1),
            'state' => $fields[0],
            'ticks' => (int) $fields[11] + (int) $fields[12],
            'start' => (int) $fields[19],
        ];
    }

    /**
     * The programs that used the most CPU between two snapshots taken $seconds apart:
     * [{label, cpu_ratio (share of the whole server, comparable with cpu_usage_ratio), count}]
     */
    public static function top(array $before, array $after, float $seconds, int $cores, int $limit = 8, float $minimum = 0.5): array
    {
        return self::topOf(self::shares($before, $after, $seconds, $cores), $limit, $minimum);
    }

    /**
     * The first programs of shares(): [{label, cpu_ratio, count}]
     */
    public static function topOf(array $shares, int $limit = 8, float $minimum = 0.5): array
    {
        return collect($shares)
            ->map(fn($p) => ['label' => $p['label'], 'cpu_ratio' => round($p['cpu_ratio'], 1), 'count' => $p['count']])
            ->filter(fn($p) => $p['cpu_ratio'] >= $minimum)
            ->sortByDesc('cpu_ratio')
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * The share of the server used by every program between two snapshots: [label => {label, cpu_ratio, count}]
     */
    public static function shares(array $before, array $after, float $seconds, int $cores): array
    {
        $hertz = self::clockTicks();
        $byLabel = [];
        foreach($after as $pid => [$ticks, $start, $label]){
            // A process started since the first snapshot (or a reused pid) counts from its start
            $previous = isset($before[$pid]) && $before[$pid][1] === $start ? $before[$pid][0] : 0;
            $used = max(0, $ticks - $previous);
            if($used === 0){
                continue;
            }
            $byLabel[$label] ??= ['label' => $label, 'ticks' => 0, 'count' => 0];
            $byLabel[$label]['ticks'] += $used;
            $byLabel[$label]['count']++;
        }

        $capacity = $seconds * $cores * $hertz;
        return collect($byLabel)
            ->map(fn($p) => ['label' => $p['label'], 'cpu_ratio' => round(100 * $p['ticks'] / $capacity, 2), 'count' => $p['count']])
            ->all();
    }

    /**
     * The label of the processes of a Postgres database (see label()), null for another driver:
     * MySQL runs every database in one process, its CPU cannot be split by database
     */
    public static function databaseLabel(?array $connection): ?string
    {
        if(($connection['driver'] ?? null) !== 'pgsql' || empty($connection['database'])){
            return null;
        }
        return 'postgres '.$connection['database'];
    }

    /**
     * The command lines turned into labels: a Postgres parallel worker takes the label of the query it helps
     */
    protected static function labelled(array $processes): array
    {
        $leaders = [];
        foreach($processes as $pid => [$ticks, $start, $cmdline]){
            $processes[$pid][2] = self::label($cmdline, $pid);
            if(preg_match('/^postgres: .*parallel worker for PID (\d+)/', $cmdline, $m)){
                $leaders[$pid] = (int) $m[1];
            }
        }
        foreach($leaders as $pid => $leader){
            if(isset($processes[$leader])){
                $processes[$pid][2] = $processes[$leader][2];
            }
        }
        return $processes;
    }

    /**
     * A short name for what a process is, the same for all the processes of one program
     */
    public static function label(string $cmdline, ?int $pid = null): string
    {
        // postgres: 16/main: user database 127.0.0.1(1234) SELECT
        if(str_starts_with($cmdline, 'postgres:')){
            if(preg_match('/^postgres: [^:]+: (\S+) (\S+) \S+\(\d+\)/', $cmdline, $m) || preg_match('/^postgres: [^:]+: (\S+) (\S+) \[local\]/', $cmdline, $m)){
                return 'postgres '.$m[2];
            }
            return 'postgres';
        }
        if(preg_match('/^php-fpm: pool (\S+)/', $cmdline, $m)){
            return 'php-fpm '.$m[1];
        }
        if(str_starts_with($cmdline, 'php-fpm')){
            return 'php-fpm';
        }

        $words = preg_split('/\s+/', $cmdline);
        $artisan = null;
        foreach($words as $i => $word){
            if($word === 'artisan' || str_ends_with($word, '/artisan')){
                $artisan = $i;
                break;
            }
        }
        if($artisan !== null){
            $command = $words[$artisan + 1] ?? '';
            // The app: from the path of artisan, else from the folder the process runs in
            $path = str_contains($words[$artisan], '/') ? dirname($words[$artisan]) : ($pid ? (@readlink("/proc/$pid/cwd") ?: null) : null);
            $site = $path ? self::site($path) : null;
            return trim("artisan $command".($site ? " ($site)" : ''));
        }

        $program = basename($words[0] ?? $cmdline);
        // php8.3 → php, a script run by an interpreter: the script
        if(preg_match('/^(php|python|node|ruby|perl)[\d.]*$/', $program) && isset($words[1]) && !str_starts_with($words[1], '-')){
            return basename($words[1]);
        }
        return rtrim($program, ':');
    }

    /**
     * The folder of a site from a path inside it: /home/forge/example.com/releases/12 → example.com
     */
    protected static function site(string $path): string
    {
        $path = preg_replace('#/(current|releases/[^/]+)(/.*)?$#', '', rtrim($path, '/'));
        return basename($path);
    }

    protected static function clockTicks(): int
    {
        static $hertz = null;
        if($hertz === null){
            $output = function_exists('shell_exec') ? @shell_exec('/usr/bin/getconf CLK_TCK 2>/dev/null') : null;
            $hertz = (int) trim((string) $output) ?: 100;
        }
        return $hertz;
    }
}
