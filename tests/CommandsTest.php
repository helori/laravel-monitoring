<?php

namespace Helori\LaravelMonitoring\Tests;

use Helori\LaravelMonitoring\Models\Reading;
use Helori\LaravelMonitoring\Models\Size;
use Illuminate\Console\Scheduling\Schedule;

class CommandsTest extends TestCase
{
    public function test_record_saves_a_reading_of_the_server(): void
    {
        $this->artisan('monitoring:record')->assertSuccessful();

        $reading = Reading::sole();
        $this->assertGreaterThan(0, $reading->cpu_cores);
        $this->assertNotNull($reading->cpu_ratio);
        $this->assertNotNull($reading->cpu_usage_ratio);
        $this->assertGreaterThan(0, $reading->ram_total);
        $this->assertGreaterThan(0, $reading->ram_used);
        $this->assertGreaterThan(0, $reading->disk_total);
        $this->assertNull($reading->postgres_connections, 'Postgres is not measured unless configured');
    }

    public function test_record_deletes_readings_older_than_keep_days(): void
    {
        config(['monitoring.keep_days' => 35]);
        Reading::create(['created_at' => now()->subDays(36)]);
        Reading::create(['created_at' => now()->subDays(34)]);

        $this->artisan('monitoring:record')->assertSuccessful();

        $this->assertSame(2, Reading::count());
        $this->assertFalse(Reading::where('created_at', '<', now()->subDays(35))->exists());
    }

    public function test_sizes_measures_folders_and_databases(): void
    {
        $folder = sys_get_temp_dir().'/monitoring-test-'.uniqid();
        mkdir($folder);
        file_put_contents($folder.'/file', str_repeat('x', 100_000));
        config(['monitoring.folders' => ['data' => $folder, 'missing' => $folder.'/nope']]);

        $this->artisan('monitoring:sizes')->assertSuccessful();

        $size = Size::sole();
        $this->assertGreaterThanOrEqual(100_000, $size->folders['data']);
        $this->assertNull($size->folders['missing']);
        $this->assertArrayHasKey('testing', $size->databases);
        if(\DB::connection()->getDriverName() !== 'sqlite'){
            // SQLite in memory has no file to measure
            $this->assertGreaterThan(0, $size->databases['testing']);
        }

        unlink($folder.'/file');
        rmdir($folder);
    }

    public function test_commands_are_scheduled_unless_disabled(): void
    {
        $commands = collect(app(Schedule::class)->events())->map->command->implode("\n");
        $this->assertStringContainsString('monitoring:record', $commands);
        $this->assertStringContainsString('monitoring:sizes', $commands);
    }

    public function test_token_command_prints_a_token(): void
    {
        $this->artisan('monitoring:token')
            ->expectsOutputToContain('MONITORING_TOKEN=')
            ->assertSuccessful();
    }
}
