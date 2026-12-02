<?php

namespace App\Modules\Notifications;

use App\Modules\Notifications\Listeners\BroadcastOrderEvents;
use App\Modules\Notifications\Listeners\PublishOrderPlacedToRabbitMq;
use App\Modules\Notifications\Listeners\RecordNotification;
use App\Shared\Events\OrderPlaced;
use App\Shared\Events\OrderStatusChanged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class NotificationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/migrations');
        Route::prefix('api/v1')->middleware('api')->group(__DIR__.'/routes.php');

        Event::listen(OrderPlaced::class, [RecordNotification::class, 'handleOrderPlaced']);
        Event::listen(OrderPlaced::class, [PublishOrderPlacedToRabbitMq::class, 'handle']);
        Event::listen(OrderPlaced::class, [BroadcastOrderEvents::class, 'handleOrderPlaced']);

        Event::listen(OrderStatusChanged::class, [RecordNotification::class, 'handleStatusChanged']);
        Event::listen(OrderStatusChanged::class, [BroadcastOrderEvents::class, 'handleStatusChanged']);
    }
}
