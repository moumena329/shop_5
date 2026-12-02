<?php

use App\Shared\Http\Controllers\MetricsController;
use Illuminate\Support\Facades\Route;

Route::get('/metrics', MetricsController::class);

Route::get('/', fn () => redirect('/docs'));

Route::get('/docs', fn () => response(<<<'HTML'
<!doctype html>
<html lang="ar"><head><meta charset="utf-8"><title>Shop API Docs</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.17.14/swagger-ui.css"></head>
<body><div id="swagger-ui"></div>
<script src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.17.14/swagger-ui-bundle.js"></script>
<script>window.ui = SwaggerUIBundle({url: '/openapi.yaml', dom_id: '#swagger-ui', persistAuthorization: true});</script>
</body></html>
HTML));

Route::get('/openapi.yaml', fn () => response()->file(base_path('openapi.yaml'), ['Content-Type' => 'application/yaml']));

$reverbViewData = fn () => [
    'reverbKey' => (string) config('broadcasting.connections.reverb.key'),
    'reverbPort' => (int) config('reverb.servers.reverb.port', 8081),
    'reverbPublicUrl' => (string) config('reverb.public_url', ''),
];

Route::get('/track/{orderId?}', fn (?int $orderId = null) => view('track', [
    ...$reverbViewData(),
    'initialOrderId' => $orderId,
]))->whereNumber('orderId');

Route::get('/admin', fn () => view('admin', $reverbViewData()));
