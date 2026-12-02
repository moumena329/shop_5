<?php

return [
    'cache_enabled' => filter_var(env('PERF_CACHE_ENABLED', true), FILTER_VALIDATE_BOOL),

    'eager_loading' => filter_var(env('PERF_EAGER_LOADING', true), FILTER_VALIDATE_BOOL),

    'product_ttl' => (int) env('PERF_PRODUCT_TTL', 600),
    'list_ttl' => (int) env('PERF_LIST_TTL', 300),

    'read_after_write_seconds' => (int) env('READ_AFTER_WRITE_SECONDS', 5),

    'api_rate_limit' => (int) env('API_RATE_LIMIT', 60),

    'debug_headers' => filter_var(env('PERF_DEBUG_HEADERS', true), FILTER_VALIDATE_BOOL),
];
