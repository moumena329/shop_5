<?php

return [
    'default' => env('BROADCAST_CONNECTION', 'null'),

    'connections' => [
        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY', 'shop-reverb-key'),
            'secret' => env('REVERB_APP_SECRET', 'shop-reverb-secret-0123456789abcdef'),
            'app_id' => env('REVERB_APP_ID', 'shop-app'),
            'options' => [
                'host' => env('REVERB_HOST', 'reverb'),
                'port' => (int) env('REVERB_PORT', 8081),
                'scheme' => env('REVERB_SCHEME', 'http'),
                'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
            ],
            'client_options' => [
                'timeout' => 3,
                'connect_timeout' => 2,
            ],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],
    ],
];
