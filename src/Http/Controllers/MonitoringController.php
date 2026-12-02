<?php

namespace Helori\LaravelMonitoring\Http\Controllers;

use Carbon\CarbonImmutable;
use Helori\LaravelMonitoring\Models\Reading;
use Helori\LaravelMonitoring\Models\Size;
use Helori\LaravelMonitoring\ServerMetrics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

class MonitoringController extends Controller
{
    /**
     * Intervals a series is bucketed by, in seconds
     */
    const INTERVALS = [60, 300, 900, 1800, 3600, 10800, 21600, 43200, 86400];

    /**
     * The app, its server, the last reading and the last sizes.
     * "stale" is true when the last reading is too old: the scheduler is not running.
     */
    public function latest(): JsonResponse
    {
        $reading = Reading::orderByDesc('created_at')->first();
        $sizes = Size::orderByDesc('created_at')->first();
        $staleAfter = (int) config('monitoring.api.stale_after_minutes');

        return response()->json([
            'app' => [
                'name' => config('app.name'),
                'env' => config('app.env'),
                'url' => config('app.url'),
                'timezone' => config('app.timezone'),
            ],
            'system' => ServerMetrics::system(),
            'stale' => !$reading || $reading->created_at->lt(now()->subMinutes($staleAfter)),
            'reading' => $reading ? $this->serializeReading($reading) : null,
            'sizes' => $sizes ? $this->serializeSize($sizes) : null,
        ]);
    }

    /**
     * What a dashboard shows of the app, in one request: latest, plus the series of a period
     * (same parameters as series; by default the server's ratios and what the app itself used)
     * and the history of the sizes over the same period
     */
    public function overview(Request $request): JsonResponse
    {
        if(!$request->filled('metrics')){
            $request->merge(['metrics' => implode(',', self::OVERVIEW_METRICS)]);
        }
        $series = $this->series($request);
        if($series->getStatusCode() !== 200){
            return $series;
        }

        return response()->json($this->latest()->getData(true) + [
            'series' => $series->getData(true),
            'size_history' => $this->sizes($request)->getData(true),
        ]);
    }

    /**
     * Default metrics of the overview
     */
    const OVERVIEW_METRICS = [
        'cpu_ratio', 'cpu_usage_ratio', 'ram_ratio', 'disk_ratio',
        'app_cpu_ratio', 'app_requests', 'app_response_time', 'app_db_cpu_ratio', 'app_slow_requests',
    ];

    /**
     * Readings of a period, averaged (and maxed) by interval:
     * ?from=…&to=…&metrics=cpu_ratio,ram_ratio&interval=300
     * Defaults: the last 24 hours, CPU / RAM / disk ratios, the smallest
     * interval that keeps the series under api.max_points.
     */
    public function series(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request);

        $request->validate([
            'metrics' => ['nullable', 'string'],
            'interval' => ['nullable', 'integer', 'min:60'],
        ]);

        $metrics = $request->filled('metrics')
            ? array_values(array_unique(array_map('trim', explode(',', $request->input('metrics')))))
            : ['cpu_ratio', 'cpu_usage_ratio', 'ram_ratio', 'disk_ratio'];

        $unknown = array_diff($metrics, Reading::METRICS);
        if($unknown){
            return response()->json([
                'message' => 'Unknown metrics: '.implode(', ', $unknown),
                'metrics' => Reading::METRICS,
            ], 422);
        }

        $interval = $this->interval($from, $to, (int) $request->input('interval', 0));

        $query = Reading::query();
        $bucket = $this->bucketExpression($query->getConnection()->getDriverName(), $interval);

        // readings: how many readings (minutes) the interval holds, to weight its averages:
        // the first and the current intervals of a period are often partial
        $selects = ["$bucket AS bucket", 'COUNT(*) AS readings'];
        foreach($metrics as $metric){
            $selects[] = "AVG($metric) AS $metric";
            $selects[] = "MAX($metric) AS {$metric}_max";
        }

        $rows = $query->toBase()
            ->selectRaw(implode(', ', $selects))
            ->where('created_at', '>=', $from->format('Y-m-d H:i:s'))
            ->where('created_at', '<=', $to->format('Y-m-d H:i:s'))
            ->groupByRaw($bucket)
            ->orderByRaw($bucket)
            ->get();

        $points = $rows->map(function($row) use ($metrics){
            $point = ['t' => $this->bucketToIso((int) $row->bucket), 'readings' => (int) $row->readings];
            foreach($metrics as $metric){
                // pdo_pgsql returns numbers as strings
                $point[$metric] = $row->$metric !== null ? round((float) $row->$metric, 2) : null;
                $point[$metric.'_max'] = $row->{$metric.'_max'} !== null ? round((float) $row->{$metric.'_max'}, 2) : null;
            }
            return $point;
        });

        return response()->json([
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'interval' => $interval,
            'metrics' => $metrics,
            'points' => $points,
        ]);
    }

    /**
     * Sizes of the folders and databases over a period (hourly readings,
     * the last one of each interval when there are too many)
     */
    public function sizes(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request, defaultDays: 30);

        $interval = $this->interval($from, $to, 3600);

        $points = Size::query()
            ->where('created_at', '>=', $from->format('Y-m-d H:i:s'))
            ->where('created_at', '<=', $to->format('Y-m-d H:i:s'))
            ->orderBy('created_at')
            ->get()
            ->groupBy(fn(Size $size) => intdiv($size->created_at->getTimestamp(), $interval))
            ->map(fn($group) => $this->serializeSize($group->last()))
            ->values();

        return response()->json([
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'interval' => $interval,
            'points' => $points,
        ]);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    protected function period(Request $request, int $defaultDays = 1): array
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $timezone = config('app.timezone');
        $to = $request->filled('to') ? CarbonImmutable::parse($request->input('to'))->setTimezone($timezone) : CarbonImmutable::now($timezone);
        $from = $request->filled('from') ? CarbonImmutable::parse($request->input('from'))->setTimezone($timezone) : $to->subDays($defaultDays);

        if($from->gte($to)){
            abort(response()->json(['message' => '"from" must be before "to".'], 422));
        }

        return [$from, $to];
    }

    /**
     * The asked interval, raised to the smallest one keeping the series under max_points
     */
    protected function interval(CarbonImmutable $from, CarbonImmutable $to, int $asked): int
    {
        $seconds = $to->getTimestamp() - $from->getTimestamp();
        $maxPoints = max(1, (int) config('monitoring.api.max_points'));

        foreach(self::INTERVALS as $interval){
            if($interval >= $asked && $seconds / $interval <= $maxPoints){
                return $interval;
            }
        }

        return (int) max($asked, ceil($seconds / $maxPoints / 86400) * 86400);
    }

    /**
     * Start of the bucket of created_at, as seconds since 1970 of the stored (naive) time:
     * buckets are aligned on the app's clock (a day starts at midnight, app time)
     */
    protected function bucketExpression(string $driver, int $interval): string
    {
        $epoch = match($driver){
            'pgsql' => 'EXTRACT(EPOCH FROM created_at)',
            'mysql', 'mariadb' => "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', created_at)",
            'sqlite' => "CAST(strftime('%s', created_at) AS INTEGER)",
            default => throw new \RuntimeException("Unsupported database driver: $driver"),
        };

        return "(FLOOR($epoch / $interval) * $interval)";
    }

    protected function bucketToIso(int $bucket): string
    {
        $naive = CarbonImmutable::createFromTimestampUTC($bucket)->format('Y-m-d H:i:s');
        return CarbonImmutable::parse($naive, config('app.timezone'))->toIso8601String();
    }

    protected function serializeReading(Reading $reading): array
    {
        return ['t' => $reading->created_at->toIso8601String()] + collect($reading->toArray())->except(['id', 'created_at'])->all();
    }

    protected function serializeSize(Size $size): array
    {
        return [
            't' => $size->created_at->toIso8601String(),
            'folders' => $size->folders,
            'databases' => $size->databases,
        ];
    }
}
