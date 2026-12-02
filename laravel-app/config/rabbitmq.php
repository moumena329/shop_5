<?php

return [
    'enabled' => filter_var(env('RABBITMQ_ENABLED', true), FILTER_VALIDATE_BOOL),
    'host' => env('RABBITMQ_HOST', 'rabbitmq'),
    'port' => (int) env('RABBITMQ_PORT', 5672),
    'user' => env('RABBITMQ_USER', 'shop'),
    'password' => env('RABBITMQ_PASSWORD', 'shop'),
    'vhost' => env('RABBITMQ_VHOST', '/'),
    'exchange' => env('RABBITMQ_EXCHANGE', 'shop.events'),
    'email_queue' => env('RABBITMQ_EMAIL_QUEUE', 'orders.email'),
    'email_routing_key' => env('RABBITMQ_EMAIL_ROUTING_KEY', 'order.placed'),
    'timeout' => (float) env('RABBITMQ_TIMEOUT', 2.0),
];
