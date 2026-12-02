<?php

namespace App\Shared\Events;

use Illuminate\Support\Str;

final class OrderPlaced
{
    public readonly string $eventId;

    public function __construct(
        public readonly int $orderId,
        public readonly int $userId,
        public readonly string $total,
        public readonly string $status = 'pending',
        public readonly array $items = [],
        public readonly string $createdAt = '',
        ?string $eventId = null,
        public readonly ?string $correlationId = null,
    ) {
        $this->eventId = $eventId ?? (string) Str::uuid();
    }
}
