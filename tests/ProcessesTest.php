<?php

namespace Helori\LaravelMonitoring\Tests;

use Helori\LaravelMonitoring\Processes;
use Helori\LaravelMonitoring\ServerMetrics;

class ProcessesTest extends TestCase
{
    public function test_processes_are_labelled_by_program(): void
    {
        $this->assertSame('postgres shop', Processes::label('postgres: 16/main: forge shop 127.0.0.1(42892) SELECT'));
        $this->assertSame('postgres shop', Processes::label('postgres: 16/main: forge shop [local] idle'));
        $this->assertSame('postgres', Processes::label('postgres: 16/main: background writer'));
        $this->assertSame('php-fpm www', Processes::label('php-fpm: pool www'));
        $this->assertSame('php-fpm', Processes::label('php-fpm: master process (/etc/php/8.3/fpm/php-fpm.conf)'));
        $this->assertSame('artisan queue:work (example.com)', Processes::label('php8.3 /home/forge/example.com/current/artisan queue:work redis --sleep=3'));
        $this->assertSame('artisan import:data (example.com)', Processes::label('/usr/bin/php8.3 /home/forge/example.com/releases/20261203/artisan import:data'));
        $this->assertSame('mysqld', Processes::label('/usr/sbin/mysqld'));
        $this->assertSame('ffmpeg', Processes::label('/usr/bin/ffmpeg -i in.mov out.mp4'));
        $this->assertSame('fail2ban-server', Processes::label('/usr/bin/python3 /usr/bin/fail2ban-server -xf start'));
    }

    public function test_a_line_of_proc_stat_is_read(): void
    {
        $line = '297884 (postgres) R 162212 297884 297884 0 -1 4194304 1234 0 0 0 150000 41949 0 0 20 0 1 0 12345678 383000000 41348 18446744073709551615 1 1 0 0 0 0 0 0 0 0 0 0 17 2 0 0 0 0 0';
        $this->assertSame(['name' => 'postgres', 'state' => 'R', 'ticks' => 191949, 'start' => 12345678], Processes::parseStat($line));

        // A name with spaces and parentheses
        $line = '42 (my (odd) prog) S 1 42 42 0 -1 0 0 0 0 0 7 3 0 0 20 0 1 0 999 0 0';
        $this->assertSame(['name' => 'my (odd) prog', 'state' => 'S', 'ticks' => 10, 'start' => 999], Processes::parseStat($line));

        $this->assertNull(Processes::parseStat(''));
    }

    public function test_top_gives_the_share_of_the_server_used_by_each_program_between_two_snapshots(): void
    {
        // 2 cores over 60 s at 100 ticks per second: 12 000 ticks available
        $before = [
            10 => [1000, 5, 'postgres shop'],
            11 => [500, 6, 'postgres shop'],
            20 => [300, 7, 'php-fpm www'],
            30 => [900, 8, 'nginx'],
        ];
        $after = [
            10 => [4000, 5, 'postgres shop'],   // +3000
            11 => [2100, 6, 'postgres shop'],   // +1600
            20 => [600, 99, 'php-fpm www'],     // pid reused: counts from its start, 600
            30 => [900, 8, 'nginx'],            // nothing
            40 => [1200, 100, 'ffmpeg'],        // new: 1200
        ];

        $top = Processes::top($before, $after, 60, 2);

        $this->assertSame([
            ['label' => 'postgres shop', 'cpu_ratio' => 38.3, 'count' => 2],
            ['label' => 'ffmpeg', 'cpu_ratio' => 10.0, 'count' => 1],
            ['label' => 'php-fpm www', 'cpu_ratio' => 5.0, 'count' => 1],
        ], $top);
    }

    public function test_the_share_of_a_database_is_found_among_the_programs(): void
    {
        $before = [10 => [1000, 5, 'postgres shop'], 20 => [0, 7, 'postgres blog']];
        $after = [10 => [4000, 5, 'postgres shop'], 20 => [120, 7, 'postgres blog']];

        $shares = Processes::shares($before, $after, 60, 2);
        $this->assertSame(25.0, $shares[Processes::databaseLabel(['driver' => 'pgsql', 'database' => 'shop'])]['cpu_ratio']);
        $this->assertSame(1.0, $shares['postgres blog']['cpu_ratio']);

        // MySQL runs every database in one process: no share by database
        $this->assertNull(Processes::databaseLabel(['driver' => 'mysql', 'database' => 'shop']));
        $this->assertNull(Processes::databaseLabel(null));
    }

    public function test_cpu_use_between_two_readings_of_the_counters(): void
    {
        // user nice system idle iowait irq softirq steal
        $usage = ServerMetrics::cpuUsageBetween([100, 0, 50, 800, 50, 0, 0, 0], [400, 0, 150, 1300, 150, 0, 0, 0]);

        $this->assertSame(['usage' => 40.0, 'disk_wait' => 10.0], $usage);
    }

    public function test_long_queries_are_read_on_postgres_and_mysql(): void
    {
        $driver = config('database.connections.testing.driver');
        $queries = ServerMetrics::longQueries('testing', 60);

        if(in_array($driver, ['pgsql', 'mysql', 'mariadb'])){
            $this->assertSame([], $queries, 'No other query is running');
        }else{
            $this->assertNull($queries);
        }
    }
}
