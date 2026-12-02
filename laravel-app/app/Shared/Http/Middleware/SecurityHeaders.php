<?php

namespace App\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $h = $response->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('X-Frame-Options', 'DENY');
        $h->set('Referrer-Policy', 'no-referrer');
        $h->set('Permissions-Policy', 'geolocation=(), camera=(), microphone=()');
        $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $h->set('Cross-Origin-Opener-Policy', 'same-origin');

        if ($request->is('docs')) {
            $h->set('Content-Security-Policy',
                "default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; "
                ."style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; img-src 'self' data: https:; "
                ."connect-src 'self'; frame-ancestors 'none'");
        } elseif ($request->is('track', 'track/*', 'admin')) {
            $h->set('Content-Security-Policy',
                "default-src 'self'; script-src 'self' 'unsafe-inline'; "
                ."style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
                ."connect-src 'self' ws: wss:; frame-ancestors 'none'");
        } else {
            $h->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        }

        if ($request->is('api/*') && ! $h->hasCacheControlDirective('public')) {
            $h->set('Cache-Control', 'no-store');
        }
        $h->set('X-Served-By', env('INSTANCE_NAME', gethostname() ?: 'app'));
        $h->set('Access-Control-Expose-Headers', 'X-Served-By, X-Cache, X-Read-From, X-RateLimit-Remaining, X-Correlation-ID');
        $h->remove('X-Powered-By');

        return $response;
    }
}
