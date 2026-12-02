<?php

namespace Helori\LaravelMonitoring\Tests;

use Carbon\Carbon;
use Helori\LaravelMonitoring\Models\Reading;
use Helori\LaravelMonitoring\Usage;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;

class UsageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-02 10:04:30', 'Europe/Paris'));
    }

    public function test_units_of_work_are_added_up_per_minute_and_collected_once(): void
    {
        $start = Usage::snapshot();
        Usage::record('requests', $start, 50_000_000);
        Usage::record('requests', $start, 80_000_000);
        Usage::record('commands', $start, 30_000_000);

        // The minute in progress is not collected
        $this->assertSame(0, Usage::collect(now())['requests']);

        $usage = Usage::collect(now()->addMinute()->startOfMinute());
        $this->assertSame(2, $usage['requests']);
        $this->assertSame(1, $usage['commands']);
        $this->assertSame(80_000_000, $usage['memory_peak']);
        $this->assertGreaterThanOrEqual(0, $usage['cpu_us']);

        $this->assertSame(0, Usage::collect(now()->addMinute()->startOfMinute())['requests'], 'Collected once');
    }

    public function test_queued_jobs_are_measured_but_not_sync_ones(): void
    {
        foreach(['redis', 'sync'] as $connection){
            $job = \Mockery::mock(Job::class)->shouldIgnoreMissing();
            event(new JobProcessing($connection, $job));
            event(new JobProcessed($connection, $job));
        }

        $this->assertSame(1, Usage::collect(now()->addMinute()->startOfMinute())['jobs']);
    }

    public function test_record_saves_what_the_app_used_since_the_previous_reading(): void
    {
        Usage::record('requests', ['cpu_us' => Usage::cpuMicroseconds() - 1_200_000, 'time' => microtime(true) - 0.25]);

        Carbon::setTestNow(Carbon::parse('2026-12-02 10:05:00', 'Europe/Paris'));
        $this->artisan('monitoring:record')->assertSuccessful();

        $reading = Reading::sole();
        $this->assertSame(1, $reading->app_requests);
        $this->assertSame(0, $reading->app_jobs);
        $this->assertGreaterThanOrEqual(1.2, $reading->app_cpu_time);
        $this->assertEqualsWithDelta(100 * $reading->app_cpu_time / ($reading->cpu_cores * 60), $reading->app_cpu_ratio, 0.01);
        $this->assertEqualsWithDelta(250, $reading->app_response_time, 50);
        $this->assertGreaterThan(0, $reading->app_memory_peak);
        $this->assertSame(0, $reading->app_slow_requests);
    }

    public function test_slow_requests_are_counted(): void
    {
        config(['monitoring.usage.slow_ms' => 1000]);
        Usage::record('requests', ['cpu_us' => Usage::cpuMicroseconds(), 'time' => microtime(true) - 0.2]);
        Usage::record('requests', ['cpu_us' => Usage::cpuMicroseconds(), 'time' => microtime(true) - 1.5]);
        Usage::record('requests', ['cpu_us' => Usage::cpuMicroseconds(), 'time' => microtime(true) - 3]);

        $usage = Usage::collect(now()->addMinute()->startOfMinute());
        $this->assertSame(3, $usage['requests']);
        $this->assertSame(2, $usage['slow_requests']);
    }

    public function test_usage_can_be_disabled(): void
    {
        config(['monitoring.usage.enabled' => false]);
        $this->artisan('monitoring:record')->assertSuccessful();

        $this->assertNull(Reading::sole()->app_requests);
    }
}
