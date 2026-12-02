<?php

namespace App\Modules\Notifications\Broadcasts;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class OrderStatusChangedBroadcast implements ShouldBroadcastNow
{
    public function __construct(
        public readonly int $orderId,
        public readonly int $userId,
        public readonly string $from,
        public readonly string $to,
        public readonly string $updatedAt,
    ) {
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("orders.{$this->orderId}"),
            new PrivateChannel('admin.orders'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'order.status_changed';
    }

    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->orderId,
            'user_id' => $this->userId,
            'from' => $this->from,
            'to' => $this->to,
            'updated_at' => $this->updatedAt,
        ];
    }
}
