<?php

namespace App\Shared\Http\Controllers;

use App\Shared\Observability\MetricsCollector;
use Illuminate\Http\Response;

final class MetricsController
{
    public function __invoke(MetricsCollector $metrics): Response
    {
        return response($metrics->exportPrometheusText(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
