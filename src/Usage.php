<?php

namespace Helori\LaravelMonitoring;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Resources used by the app itself, as opposed to the whole server (several apps may share it):
 * CPU time and memory peak of each HTTP request, queued job and artisan command,
 * added up per minute in the cache, then saved with the reading of the next minute (monitoring:record).
 *
 * Only what runs in PHP is counted: the database server, the web server and the
 * programs the app launches are not.
 */
class Usage
{
    // What is added up per minute
    const FIELDS = ['requests', 'slow_requests', 'jobs', 'commands', 'cpu_us', 'request_ms', 'memory_peak'];

    /**
     * Snapshot taken at the start of a unit of work
     */
    public static function snapshot(): array
    {
        return ['cpu_us' => self::cpuMicroseconds(), 'time' => microtime(true)];
    }

    /**
     * CPU time used by this process so far (user + system), in microseconds
     */
    public static function cpuMicroseconds(): int
    {
        $usage = function_exists('getrusage') ? getrusage() : null;
        if(!$usage){
            return 0;
        }
        return (int) (($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
            + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']);
    }

    /**
     * Adds a finished unit of work to the current minute: $kind is "requests", "jobs" or "commands"
     */
    public static function record(string $kind, array $snapshot, ?int $memoryPeak = null): void
    {
        $cpu = max(0, self::cpuMicroseconds() - $snapshot['cpu_us']);
        $key = self::key(now());
        $store = self::store();
        $ttl = now()->addMinutes(15);

        try{
            self::add($store, "$key:$kind", 1, $ttl);
            self::add($store, "$key:cpu_us", $cpu, $ttl);
            if($kind === 'requests'){
                $ms = (int) round(1000 * (microtime(true) - $snapshot['time']));
                self::add($store, "$key:request_ms", $ms, $ttl);
                // The few slow requests an average hides among the fast ones
                if($ms >= (int) config('monitoring.usage.slow_ms', 1000)){
                    self::add($store, "$key:slow_requests", 1, $ttl);
                }
            }
            $memoryPeak ??= memory_get_peak_usage(true);
            if($memoryPeak > (int) $store->get("$key:memory_peak", 0)){
                $store->put("$key:memory_peak", $memoryPeak, $ttl);
            }
        }catch(\Throwable $e){
            // Measuring must never break the app
            report($e);
        }
    }

    /**
     * Sum of the minutes before $now not collected yet (up to 10), removed from the cache:
     * the minute in progress is left for the next reading
     */
    public static function collect(CarbonInterface $now): array
    {
        $totals = array_fill_keys(self::FIELDS, 0);
        $store = self::store();

        for($i = 1; $i <= 10; $i++){
            $key = self::key($now->copy()->subMinutes($i));
            foreach(self::FIELDS as $field){
                $value = (int) $store->pull("$key:$field", 0);
                $totals[$field] = $field === 'memory_peak' ? max($totals[$field], $value) : $totals[$field] + $value;
            }
        }
        return $totals;
    }

    protected static function add(Repository $store, string $key, int $value, $ttl): void
    {
        $store->add($key, 0, $ttl);
        $store->increment($key, $value);
    }

    protected static function key(CarbonInterface $time): string
    {
        return 'monitoring:usage:'.$time->copy()->utc()->format('YmdHi');
    }

    protected static function store(): Repository
    {
        return Cache::store(config('monitoring.usage.cache_store'));
    }
}
