<?php

namespace App\Shared\Observability;

use Illuminate\Support\Facades\Redis;
use Throwable;

final class MetricsCollector
{
    private static array $memoryCounters = [];
    private static array $memoryHistBuckets = [];
    private static array $memoryHistSum = [];
    private static array $memoryHistCount = [];

    private const METRIC_META = [
        'http_requests_total' => [
            'type' => 'counter',
            'help' => 'Total HTTP requests handled by Laravel app instances.',
        ],
        'http_errors_total' => [
            'type' => 'counter',
            'help' => 'Total HTTP error responses (4xx and 5xx) handled by Laravel.',
        ],
        'http_request_duration_seconds' => [
            'type' => 'histogram',
            'help' => 'HTTP request latency in seconds.',
        ],
        'warehouse_grpc_requests_total' => [
            'type' => 'counter',
            'help' => 'Total gRPC calls from Laravel to warehouse-service.',
        ],
        'warehouse_grpc_errors_total' => [
            'type' => 'counter',
            'help' => 'Total failed gRPC calls from Laravel to warehouse-service.',
        ],
        'warehouse_grpc_duration_seconds' => [
            'type' => 'histogram',
            'help' => 'Latency of gRPC calls to warehouse-service in seconds.',
        ],
    ];

    public static function resetMemory(): void
    {
        self::$memoryCounters = [];
        self::$memoryHistBuckets = [];
        self::$memoryHistSum = [];
        self::$memoryHistCount = [];
    }

    public function instanceName(): string
    {
        return (string) config('observability.instance_name', 'app');
    }

    public function recordHttpRequest(
        string $method,
        string $route,
        int $status,
        float $durationSeconds,
        ?string $errorCode = null,
    ): void {
        $instance = $this->instanceName();
        $baseLabels = [
            'app_instance' => $instance,
            'method' => strtoupper($method),
            'route' => $route,
        ];

        $this->incrementCounter('http_requests_total', [
            ...$baseLabels,
            'status' => (string) $status,
        ]);

        $this->observeHistogram('http_request_duration_seconds', $baseLabels, $durationSeconds);

        if ($status >= 400) {
            $this->incrementCounter('http_errors_total', [
                ...$baseLabels,
                'status' => (string) $status,
                'status_class' => $status >= 500 ? '5xx' : '4xx',
                'error_code' => $errorCode ?: 'HTTP_'.$status,
            ]);
        }
    }

    public function recordWarehouseCall(string $method, bool $ok, float $durationSeconds, ?int $grpcCode = null): void
    {
        $instance = $this->instanceName();
        $status = $ok ? 'OK' : 'ERROR';

        $this->incrementCounter('warehouse_grpc_requests_total', [
            'app_instance' => $instance,
            'method' => $method,
            'status' => $status,
        ]);

        $this->observeHistogram('warehouse_grpc_duration_seconds', [
            'app_instance' => $instance,
            'method' => $method,
        ], $durationSeconds);

        if (! $ok) {
            $this->incrementCounter('warehouse_grpc_errors_total', [
                'app_instance' => $instance,
                'method' => $method,
                'grpc_code' => (string) ($grpcCode ?? -1),
            ]);
        }
    }

    public function incrementCounter(string $name, array $labels, int $by = 1): void
    {
        $field = $this->encodeSeriesKey($name, $labels);

        if (! $this->useRedis()) {
            self::$memoryCounters[$field] = (self::$memoryCounters[$field] ?? 0) + $by;

            return;
        }

        try {
            Redis::connection()->hincrby($this->redisKey('counters'), $field, $by);
        } catch (Throwable) {
            self::$memoryCounters[$field] = (self::$memoryCounters[$field] ?? 0) + $by;
        }
    }

    public function observeHistogram(string $name, array $labels, float $value): void
    {
        $buckets = config('observability.histogram_buckets', [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0]);
        $seriesKey = $this->encodeSeriesKey($name, $labels);
        $matchingLes = [];
        foreach ($buckets as $le) {
            if ($value <= (float) $le) {
                $matchingLes[] = $this->formatFloat((float) $le);
            }
        }
        $matchingLes[] = '+Inf';

        if (! $this->useRedis()) {
            foreach ($matchingLes as $le) {
                $bKey = $this->encodeBucketKey($name, $labels, $le);
                self::$memoryHistBuckets[$bKey] = (self::$memoryHistBuckets[$bKey] ?? 0) + 1;
            }
            self::$memoryHistSum[$seriesKey] = (self::$memoryHistSum[$seriesKey] ?? 0.0) + $value;
            self::$memoryHistCount[$seriesKey] = (self::$memoryHistCount[$seriesKey] ?? 0) + 1;

            return;
        }

        try {
            $bucketHash = $this->redisKey('hist_buckets');
            $sumHash = $this->redisKey('hist_sum');
            $countHash = $this->redisKey('hist_count');

            Redis::connection()->pipeline(function ($pipe) use ($bucketHash, $sumHash, $countHash, $matchingLes, $name, $labels, $seriesKey, $value) {
                foreach ($matchingLes as $le) {
                    $pipe->hincrby($bucketHash, $this->encodeBucketKey($name, $labels, $le), 1);
                }
                $pipe->hincrbyfloat($sumHash, $seriesKey, $value);
                $pipe->hincrby($countHash, $seriesKey, 1);
            });
        } catch (Throwable) {
            foreach ($matchingLes as $le) {
                $bKey = $this->encodeBucketKey($name, $labels, $le);
                self::$memoryHistBuckets[$bKey] = (self::$memoryHistBuckets[$bKey] ?? 0) + 1;
            }
            self::$memoryHistSum[$seriesKey] = (self::$memoryHistSum[$seriesKey] ?? 0.0) + $value;
            self::$memoryHistCount[$seriesKey] = (self::$memoryHistCount[$seriesKey] ?? 0) + 1;
        }
    }

    public function exportPrometheusText(): string
    {
        [$counters, $histBuckets, $histSum, $histCount] = $this->readRawData();

        $lines = [];
        $groupedCounters = [];
        foreach ($counters as $field => $val) {
            $decoded = json_decode($field, true);
            if (! is_array($decoded) || ! isset($decoded['n'], $decoded['l'])) {
                continue;
            }
            $groupedCounters[$decoded['n']][] = ['labels' => $decoded['l'], 'value' => (int) $val];
        }

        foreach (['http_requests_total', 'http_errors_total', 'warehouse_grpc_requests_total', 'warehouse_grpc_errors_total'] as $metric) {
            $meta = self::METRIC_META[$metric];
            $lines[] = "# HELP {$metric} {$meta['help']}";
            $lines[] = "# TYPE {$metric} {$meta['type']}";
            $rows = $groupedCounters[$metric] ?? [];
            usort($rows, fn ($a, $b) => strcmp($this->formatLabels($a['labels']), $this->formatLabels($b['labels'])));
            foreach ($rows as $row) {
                $lines[] = $metric.$this->formatLabels($row['labels']).' '.$row['value'];
            }
        }

        $groupedHist = [];
        foreach ($histBuckets as $field => $val) {
            $decoded = json_decode($field, true);
            if (! is_array($decoded) || ! isset($decoded['n'], $decoded['l'], $decoded['le'])) {
                continue;
            }
            $seriesKey = $this->encodeSeriesKey($decoded['n'], $decoded['l']);
            $groupedHist[$decoded['n']][$seriesKey]['labels'] = $decoded['l'];
            $groupedHist[$decoded['n']][$seriesKey]['buckets'][$decoded['le']] = (int) $val;
        }

        foreach (['http_request_duration_seconds', 'warehouse_grpc_duration_seconds'] as $metric) {
            $meta = self::METRIC_META[$metric];
            $lines[] = "# HELP {$metric} {$meta['help']}";
            $lines[] = "# TYPE {$metric} {$meta['type']}";
            $seriesMap = $groupedHist[$metric] ?? [];
            ksort($seriesMap);
            foreach ($seriesMap as $seriesKey => $series) {
                $labels = $series['labels'];
                $buckets = $series['buckets'];
                uksort($buckets, function (string $a, string $b) {
                    if ($a === '+Inf') {
                        return 1;
                    }
                    if ($b === '+Inf') {
                        return -1;
                    }

                    return ((float) $a) <=> ((float) $b);
                });
                foreach ($buckets as $le => $count) {
                    $bLabels = [...$labels, 'le' => (string) $le];
                    $lines[] = "{$metric}_bucket".$this->formatLabels($bLabels).' '.$count;
                }
                $sum = (float) ($histSum[$seriesKey] ?? 0.0);
                $cnt = (int) ($histCount[$seriesKey] ?? 0);
                $lines[] = "{$metric}_sum".$this->formatLabels($labels).' '.$this->formatFloat($sum);
                $lines[] = "{$metric}_count".$this->formatLabels($labels).' '.$cnt;
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function readRawData(): array
    {
        if (! $this->useRedis()) {
            return [self::$memoryCounters, self::$memoryHistBuckets, self::$memoryHistSum, self::$memoryHistCount];
        }

        try {
            $cHash = $this->redisKey('counters');
            $bHash = $this->redisKey('hist_buckets');
            $sHash = $this->redisKey('hist_sum');
            $nHash = $this->redisKey('hist_count');

            $res = Redis::connection()->pipeline(function ($pipe) use ($cHash, $bHash, $sHash, $nHash) {
                $pipe->hgetall($cHash);
                $pipe->hgetall($bHash);
                $pipe->hgetall($sHash);
                $pipe->hgetall($nHash);
            });

            return [
                is_array($res[0] ?? null) ? $res[0] : [],
                is_array($res[1] ?? null) ? $res[1] : [],
                is_array($res[2] ?? null) ? $res[2] : [],
                is_array($res[3] ?? null) ? $res[3] : [],
            ];
        } catch (Throwable) {
            return [self::$memoryCounters, self::$memoryHistBuckets, self::$memoryHistSum, self::$memoryHistCount];
        }
    }

    private function useRedis(): bool
    {
        return config('observability.metrics_driver', 'redis') === 'redis';
    }

    private function redisKey(string $suffix): string
    {
        $prefix = (string) config('observability.metrics_prefix', 'metrics:v1');

        return "{$prefix}:{$this->instanceName()}:{$suffix}";
    }

    private function encodeSeriesKey(string $name, array $labels): string
    {
        ksort($labels);

        return json_encode(['n' => $name, 'l' => $labels], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function encodeBucketKey(string $name, array $labels, string $le): string
    {
        ksort($labels);

        return json_encode(['n' => $name, 'l' => $labels, 'le' => $le], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function formatLabels(array $labels): string
    {
        if ($labels === []) {
            return '';
        }
        $parts = [];
        foreach ($labels as $k => $v) {
            $escaped = str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], (string) $v);
            $parts[] = "{$k}=\"{$escaped}\"";
        }

        return '{'.implode(',', $parts).'}';
    }

    private function formatFloat(float $value): string
    {
        $s = sprintf('%.6F', $value);

        return rtrim(rtrim($s, '0'), '.') ?: '0';
    }
}
