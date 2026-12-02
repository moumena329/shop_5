<?php

return [
    'service_name' => env('OBSERVABILITY_SERVICE_NAME', 'laravel-app'),
    'instance_name' => env('INSTANCE_NAME', gethostname() ?: 'app'),
    'metrics_driver' => env('METRICS_DRIVER', 'redis'),
    'metrics_prefix' => env('METRICS_REDIS_PREFIX', 'metrics:v1'),
    'correlation_header' => 'X-Correlation-ID',
    'log_requests' => filter_var(env('OBSERVABILITY_LOG_REQUESTS', true), FILTER_VALIDATE_BOOL),
    'histogram_buckets' => [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0],
];
