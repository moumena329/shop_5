<?php

use App\Modules\Users\Http\Middleware\EnsureRole;
use App\Shared\Http\ApiErrorRenderer;
use App\Shared\Http\Middleware\ObservabilityMiddleware;
use App\Shared\Http\Middleware\ReadAfterWrite;
use App\Shared\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(ObservabilityMiddleware::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->throttleApi('api');
        $middleware->appendToGroup('api', ReadAfterWrite::class);
        $middleware->alias(['role' => EnsureRole::class]);
        $middleware->redirectGuestsTo(fn (Request $request) => null);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => $request->is('api/*'));
        $exceptions->render(function (Throwable $e, Request $request) {
            return $request->is('api/*') ? ApiErrorRenderer::render($e) : null;
        });
    })->create();
