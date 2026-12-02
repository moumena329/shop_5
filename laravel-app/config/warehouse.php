<?php

return [
    'address' => env('WAREHOUSE_ADDR', 'warehouse:50051'),
    'timeout_ms' => (int) env('WAREHOUSE_TIMEOUT_MS', 2000),
];
