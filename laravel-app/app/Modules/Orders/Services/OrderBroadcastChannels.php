<?php

namespace App\Modules\Orders\Services;

use App\Modules\Orders\Models\Order;
use App\Shared\Contracts\BroadcastChannelRegistrar;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;

class OrderBroadcastChannels implements BroadcastChannelRegistrar
{
    public function register(Broadcaster $broadcaster): void
    {
        $broadcaster->channel('orders.{orderId}', function ($user, string $orderId): bool {
            if (! ctype_digit($orderId)) {
                return false;
            }

            $order = Order::onWriteConnection()->find((int) $orderId);

            return $order !== null && (int) $order->user_id === (int) $user->getAuthIdentifier();
        });

        $broadcaster->channel('admin.orders', function ($user): bool {
            return $user->role === 'admin';
        });
    }
}
