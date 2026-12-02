<?php

namespace App\Modules\Notifications\Broadcasts;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class OrderCreatedBroadcast implements ShouldBroadcastNow
{
    public function __construct(
        public readonly int $orderId,
        public readonly int $userId,
        public readonly string $customerName,
        public readonly string $customerEmail,
        public readonly string $status,
        public readonly string $total,
        public readonly array $items,
        public readonly string $createdAt,
    ) {
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('admin.orders'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'order.created';
    }

    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->orderId,
            'user_id' => $this->userId,
            'customer_name' => $this->customerName,
            'customer_email' => $this->customerEmail,
            'status' => $this->status,
            'total' => $this->total,
            'items' => $this->items,
            'created_at' => $this->createdAt,
        ];
    }
}
