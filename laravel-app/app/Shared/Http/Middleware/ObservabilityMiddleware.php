<?php

namespace App\Shared\Http\Middleware;

use App\Shared\Observability\CorrelationContext;
use App\Shared\Observability\MetricsCollector;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ObservabilityMiddleware
{
    public function __construct(
        private readonly CorrelationContext $correlation,
        private readonly MetricsCollector $metrics,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $headerName = (string) config('observability.correlation_header', 'X-Correlation-ID');
        $incoming = $request->header($headerName) ?? $request->header('X-Request-ID');
        $cid = $this->correlation->setFromHeader($incoming);

        $startedAt = hrtime(true);

        $response = $next($request);

        $response->headers->set($headerName, $cid);

        if ($this->shouldSkipTracking($request)) {
            return $response;
        }

        $durationSeconds = max(0.0, (hrtime(true) - $startedAt) / 1_000_000_000);
        $status = $response->getStatusCode();
        $route = $this->resolveRouteLabel($request);
        $errorCode = $status >= 400 ? $this->extractErrorCode($response) : null;

        $this->metrics->recordHttpRequest(
            method: $request->method(),
            route: $route,
            status: $status,
            durationSeconds: $durationSeconds,
            errorCode: $errorCode,
        );

        if (config('observability.log_requests', true)) {
            $context = [
                'event' => 'http.request',
                'method' => $request->method(),
                'path' => '/'.ltrim($request->path(), '/'),
                'route' => $route,
                'status' => $status,
                'duration_ms' => round($durationSeconds * 1000, 2),
                'user_id' => $this->resolveUserId(),
                'ip' => $request->ip(),
            ];
            if ($errorCode !== null) {
                $context['error_code'] = $errorCode;
            }

            if ($status >= 500) {
                Log::error('HTTP request failed', $context);
            } elseif ($status >= 400) {
                Log::warning('HTTP request rejected', $context);
            } else {
                Log::info('HTTP request completed', $context);
            }
        }

        return $response;
    }

    private function shouldSkipTracking(Request $request): bool
    {
        return $request->is('metrics', 'up');
    }

    private function resolveRouteLabel(Request $request): string
    {
        $uri = $request->route()?->uri();
        if (is_string($uri) && $uri !== '') {
            return '/'.ltrim($uri, '/');
        }

        return 'unmatched';
    }

    private function extractErrorCode(Response $response): ?string
    {
        $content = $response->getContent();
        if (! is_string($content) || $content === '' || strlen($content) > 8192) {
            return null;
        }
        try {
            $decoded = json_decode($content, true, 8, JSON_THROW_ON_ERROR);
            $code = $decoded['error']['code'] ?? null;

            return is_string($code) && $code !== '' ? $code : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveUserId(): ?int
    {
        try {
            return auth('api')->hasUser() ? auth('api')->id() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
