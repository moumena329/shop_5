<?php

namespace App\Modules\Notifications\Listeners;

use App\Modules\Notifications\Models\UserNotification;
use App\Shared\Events\OrderPlaced;
use App\Shared\Events\OrderStatusChanged;
use Illuminate\Support\Facades\Log;

class RecordNotification
{
    public function handleOrderPlaced(OrderPlaced $e): void
    {
        $this->store($e->userId, 'order.placed', "تم استلام طلبك رقم {$e->orderId} بقيمة {$e->total}", [
            'order_id' => $e->orderId,
        ]);
    }

    public function handleStatusChanged(OrderStatusChanged $e): void
    {
        $this->store($e->userId, 'order.status_changed', "تغيّرت حالة طلبك رقم {$e->orderId} إلى {$e->to}", [
            'order_id' => $e->orderId, 'from' => $e->from, 'to' => $e->to,
        ]);
    }

    private function store(int $userId, string $type, string $message, array $payload): void
    {
        $n = new UserNotification();
        $n->user_id = $userId;
        $n->type = $type;
        $n->message = $message;
        $n->payload = $payload;
        $n->save();

        Log::info("[notification] user={$userId} {$type}: {$message}");
    }
}
