<?php

namespace App\Providers;

use App\Shared\Contracts\EventPublisher;
use App\Shared\Contracts\WarehouseGateway;
use App\Shared\Messaging\NullEventPublisher;
use App\Shared\Messaging\RabbitMqEventPublisher;
use App\Shared\Observability\CorrelationContext;
use App\Shared\Observability\MetricsCollector;
use App\Shared\Warehouse\WarehouseGrpcClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(CorrelationContext::class, fn () => new CorrelationContext());
        $this->app->singleton(MetricsCollector::class, fn () => new MetricsCollector());

        $this->app->singleton(WarehouseGateway::class, fn () => new WarehouseGrpcClient(
            config('warehouse.address'),
            config('warehouse.timeout_ms'),
        ));

        if ($this->app->runningUnitTests()) {
            config([
                'rabbitmq.enabled' => false,
                'broadcasting.default' => 'null',
                'observability.metrics_driver' => 'memory',
            ]);
        }

        $this->app->singleton(EventPublisher::class, function () {
            if (! config('rabbitmq.enabled')) {
                return new NullEventPublisher();
            }

            return new RabbitMqEventPublisher(
                host: config('rabbitmq.host'),
                port: config('rabbitmq.port'),
                user: config('rabbitmq.user'),
                password: config('rabbitmq.password'),
                vhost: config('rabbitmq.vhost'),
                exchange: config('rabbitmq.exchange'),
                emailQueue: config('rabbitmq.email_queue'),
                emailRoutingKey: config('rabbitmq.email_routing_key'),
                timeout: config('rabbitmq.timeout'),
            );
        });

        if (config('database.default') === 'pgsql') {
            $write = env('DB_HOST', '127.0.0.1');
            $read = env('DB_READ_HOST') ?: $write;
            config([
                'database.connections.pgsql.write' => ['host' => [$write]],
                'database.connections.pgsql.read' => ['host' => [$read]],
                'database.connections.pgsql.sticky' => true,
            ]);
        }
    }

    public function boot(): void
    {
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(config('perf.api_rate_limit'))
            ->by($r->user()?->id ?: $r->ip()));

        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(5)->by(strtolower((string) $r->input('email')).'|'.$r->ip()),
            Limit::perMinute(20)->by($r->ip()),
        ]);

        RateLimiter::for('register', fn (Request $r) => Limit::perMinute(5)->by($r->ip()));
    }
}
