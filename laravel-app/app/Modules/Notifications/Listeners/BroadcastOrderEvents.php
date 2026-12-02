<?php

namespace App\Modules\Notifications\Listeners;

use App\Modules\Notifications\Broadcasts\OrderCreatedBroadcast;
use App\Modules\Notifications\Broadcasts\OrderStatusChangedBroadcast;
use App\Shared\Contracts\UserDirectory;
use App\Shared\Events\OrderPlaced;
use App\Shared\Events\OrderStatusChanged;
use Illuminate\Support\Facades\Log;
use Throwable;

class BroadcastOrderEvents
{
    public function __construct(private readonly UserDirectory $users)
    {
    }

    public function handleOrderPlaced(OrderPlaced $e): void
    {
        try {
            $customer = $this->users->find($e->userId);

            broadcast(new OrderCreatedBroadcast(
                orderId: $e->orderId,
                userId: $e->userId,
                customerName: $customer?->name ?? "Customer #{$e->userId}",
                customerEmail: $customer?->email ?? '',
                status: $e->status,
                total: $e->total,
                items: $e->items,
                createdAt: $e->createdAt ?: now()->toIso8601String(),
            ));
        } catch (Throwable $err) {
            Log::error('Failed to broadcast OrderCreatedBroadcast', [
                'order_id' => $e->orderId,
                'error' => $err->getMessage(),
            ]);
        }
    }

    public function handleStatusChanged(OrderStatusChanged $e): void
    {
        try {
            broadcast(new OrderStatusChangedBroadcast(
                orderId: $e->orderId,
                userId: $e->userId,
                from: $e->from,
                to: $e->to,
                updatedAt: now()->toIso8601String(),
            ));
        } catch (Throwable $err) {
            Log::error('Failed to broadcast OrderStatusChangedBroadcast', [
                'order_id' => $e->orderId,
                'error' => $err->getMessage(),
            ]);
        }
    }
}
