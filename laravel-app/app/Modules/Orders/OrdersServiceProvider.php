<?php

namespace App\Modules\Orders;

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Policies\OrderPolicy;
use App\Modules\Orders\Services\OrderBroadcastChannels;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class OrdersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(OrderBroadcastChannels::class);
        $this->app->tag([OrderBroadcastChannels::class], 'broadcast.channels');
    }

    public function boot(): void
    {
        Gate::policy(Order::class, OrderPolicy::class);
        $this->loadMigrationsFrom(__DIR__.'/Database/migrations');
        Route::prefix('api/v1')->middleware('api')->group(__DIR__.'/routes.php');

        $broadcaster = Broadcast::connection();
        if (method_exists($broadcaster, 'channel')) {
            $this->app->make(OrderBroadcastChannels::class)->register($broadcaster);
        }
    }
}
