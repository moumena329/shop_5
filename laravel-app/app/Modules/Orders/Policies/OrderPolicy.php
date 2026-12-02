<?php

namespace App\Modules\Orders\Policies;

use App\Modules\Orders\Models\Order;
use Illuminate\Contracts\Auth\Authenticatable;

class OrderPolicy
{
    public function view(Authenticatable $user, Order $order): bool
    {
        return $user->role === 'admin' || $order->user_id === $user->getAuthIdentifier();
    }

    public function updateStatus(Authenticatable $user, Order $order): bool
    {
        return $user->role === 'admin';
    }
}
