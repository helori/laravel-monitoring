<?php

namespace Helori\LaravelMonitoring\Tests;

use Carbon\Carbon;
use Helori\LaravelMonitoring\Models\Reading;
use Helori\LaravelMonitoring\Models\Size;

class ApiTest extends TestCase
{
    protected function api(string $path, array $query = [], ?string $token = 'secret-token')
    {
        $headers = $token ? ['Authorization' => 'Bearer '.$token] : [];
        return $this->getJson('/api/monitoring/'.$path.($query ? '?'.http_build_query($query) : ''), $headers);
    }

    public function test_api_does_not_exist_without_a_configured_token(): void
    {
        config(['monitoring.api.token' => null]);
        $this->api('latest')->assertNotFound();
    }

    public function test_api_refuses_a_missing_or_wrong_token(): void
    {
        $this->api('latest', token: null)->assertUnauthorized();
        $this->api('latest', token: 'wrong')->assertUnauthorized();
    }

    public function test_latest_gives_the_last_reading_and_sizes(): void
    {
        Reading::create(['created_at' => now()->subMinutes(10), 'cpu_ratio' => 10]);
        Reading::create(['created_at' => now()->subMinute(), 'cpu_ratio' => 42.5, 'ram_total' => 8_000_000_000]);
        Size::create(['created_at' => now()->subMinutes(30), 'folders' => ['storage' => 1234], 'databases' => ['pgsql' => 5678]]);

        $this->api('latest')
            ->assertOk()
            ->assertJsonPath('stale', false)
            ->assertJsonPath('reading.cpu_ratio', 42.5)
            ->assertJsonPath('reading.ram_total', 8_000_000_000)
            ->assertJsonPath('sizes.folders.storage', 1234)
            ->assertJsonPath('sizes.databases.pgsql', 5678)
            ->assertJsonStructure(['app' => ['name', 'env'], 'system' => ['hostname', 'php', 'laravel']]);
    }

    public function test_latest_is_stale_when_the_scheduler_stopped(): void
    {
        $this->api('latest')->assertOk()->assertJsonPath('stale', true)->assertJsonPath('reading', null);

        Reading::create(['created_at' => now()->subMinutes(10)]);
        $this->api('latest')->assertJsonPath('stale', true);
    }

    public function test_series_averages_and_maxes_by_interval(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Europe/Paris'));

        // 10:00 → 10:09, then 10:10 → 10:19 (two 10 min buckets)
        foreach(range(0, 19) as $minute){
            Reading::create([
                'created_at' => now()->setTime(10, $minute),
                'cpu_ratio' => $minute < 10 ? 10 : 30,
                'ram_ratio' => $minute,
            ]);
        }

        $response = $this->api('series', [
            'from' => '2026-12-02T10:00:00+01:00',
            'to' => '2026-12-02T10:30:00+01:00',
            'metrics' => 'cpu_ratio,ram_ratio',
            'interval' => 600,
        ])->assertOk();

        // 600 s is not a standard interval: raised to 900 (15 min)
        $response->assertJsonPath('interval', 900);
        $points = $response->json('points');
        $this->assertCount(2, $points);
        $this->assertSame('2026-12-02T10:00:00+01:00', $points[0]['t']);
        $this->assertSame('2026-12-02T10:15:00+01:00', $points[1]['t']);
        // 10:00 → 10:14: ten minutes at 10, five at 30
        $this->assertEqualsWithDelta((10 * 10 + 5 * 30) / 15, $points[0]['cpu_ratio'], 0.01);
        $this->assertSame(30.0, (float) $points[0]['cpu_ratio_max']);
        $this->assertSame(19.0, (float) $points[1]['ram_ratio_max']);
        // The second interval is partial: 10:15 → 10:19
        $this->assertSame(15, $points[0]['readings']);
        $this->assertSame(5, $points[1]['readings']);
    }

    public function test_series_interval_grows_to_keep_under_max_points(): void
    {
        config(['monitoring.api.max_points' => 500]);

        $this->api('series', ['from' => now()->subDay()->toIso8601String(), 'to' => now()->toIso8601String()])
            ->assertJsonPath('interval', 300); // 288 points

        $this->api('series', ['from' => now()->subDays(30)->toIso8601String(), 'to' => now()->toIso8601String()])
            ->assertJsonPath('interval', 10800); // 240 points
    }

    public function test_series_rejects_unknown_metrics(): void
    {
        $this->api('series', ['metrics' => 'cpu_ratio,password'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Unknown metrics: password');
    }

    public function test_series_rejects_a_reversed_period(): void
    {
        $this->api('series', ['from' => now()->toIso8601String(), 'to' => now()->subDay()->toIso8601String()])
            ->assertStatus(422);
    }

    public function test_sizes_gives_the_hourly_sizes_of_the_period(): void
    {
        // 12:30 in Paris: 2 h and 1 h before fall in the same 3-hour bucket (09:00 → 12:00 UTC)
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:30:00', 'Europe/Paris'));

        Size::create(['created_at' => now()->subDays(40), 'folders' => ['storage' => 1], 'databases' => []]);
        Size::create(['created_at' => now()->subHours(2), 'folders' => ['storage' => 2], 'databases' => ['app' => 20]]);
        Size::create(['created_at' => now()->subHour(), 'folders' => ['storage' => 3], 'databases' => ['app' => 30]]);

        $this->api('sizes', ['from' => now()->subDay()->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('interval', 3600)
            ->assertJsonCount(2, 'points')
            ->assertJsonPath('points.1.folders.storage', 3)
            ->assertJsonPath('points.1.databases.app', 30);

        // 30 days by default: 720 hourly readings, the last one of every 3 hours
        $this->api('sizes')->assertJsonPath('interval', 10800)->assertJsonCount(1, 'points');
    }

    public function test_overview_gives_latest_series_and_size_history_in_one_request(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Europe/Paris'));
        Reading::create(['created_at' => now()->subMinutes(5), 'cpu_ratio' => 20, 'app_requests' => 30]);
        Reading::create(['created_at' => now()->subMinute(), 'cpu_ratio' => 40, 'app_requests' => 10]);
        Size::create(['created_at' => now()->subHours(2), 'folders' => ['storage' => 100]]);
        Size::create(['created_at' => now()->subHour(), 'folders' => ['storage' => 200]]);

        $response = $this->api('overview', ['from' => now()->subHours(3)->toIso8601String(), 'to' => now()->toIso8601String(), 'interval' => 3600])
            ->assertOk()
            ->assertJsonPath('stale', false)
            ->assertJsonPath('reading.cpu_ratio', 40)
            ->assertJsonPath('sizes.folders.storage', 200)
            ->assertJsonPath('series.interval', 3600)
            ->assertJsonPath('series.points.0.cpu_ratio', 30)
            ->assertJsonPath('series.points.0.app_requests', 20)
            ->assertJsonCount(2, 'size_history.points')
            ->assertJsonStructure(['app', 'system']);
        $this->assertContains('app_cpu_ratio', $response->json('series.metrics'));

        $this->api('overview', ['metrics' => 'nope'])->assertUnprocessable();
    }
}
