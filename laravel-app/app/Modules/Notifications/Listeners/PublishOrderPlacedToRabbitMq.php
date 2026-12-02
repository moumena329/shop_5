<?php

namespace App\Modules\Notifications\Listeners;

use App\Shared\Contracts\EventPublisher;
use App\Shared\Contracts\UserDirectory;
use App\Shared\Events\OrderPlaced;
use App\Shared\Observability\CorrelationContext;
use Illuminate\Support\Facades\Log;
use Throwable;

class PublishOrderPlacedToRabbitMq
{
    public function __construct(
        private readonly EventPublisher $publisher,
        private readonly UserDirectory $users,
    ) {
    }

    public function handle(OrderPlaced $e): void
    {
        try {
            $customer = $this->users->find($e->userId);
            $correlationId = $e->correlationId ?? (app()->bound(CorrelationContext::class)
                ? app(CorrelationContext::class)->getOrNull()
                : null);

            $payload = [
                'event_id' => $e->eventId,
                'event_type' => 'order.placed',
                'correlation_id' => $correlationId,
                'order_id' => $e->orderId,
                'customer' => [
                    'id' => $e->userId,
                    'name' => $customer?->name ?? "Customer #{$e->userId}",
                    'email' => $customer?->email ?? '',
                ],
                'total' => $e->total,
                'status' => $e->status,
                'items' => $e->items,
                'created_at' => $e->createdAt ?: now()->toIso8601String(),
            ];

            $this->publisher->publish(config('rabbitmq.email_routing_key', 'order.placed'), $payload);
            Log::info('Published order.placed event to RabbitMQ', [
                'event' => 'rabbitmq.published',
                'order_id' => $e->orderId,
                'event_id' => $e->eventId,
                'routing_key' => config('rabbitmq.email_routing_key', 'order.placed'),
            ]);
        } catch (Throwable $err) {
            Log::error('Failed to publish order.placed to RabbitMQ', [
                'order_id' => $e->orderId,
                'event_id' => $e->eventId,
                'error' => $err->getMessage(),
            ]);
        }
    }
}
