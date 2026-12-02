<?php

namespace App\Shared\Contracts;

use Illuminate\Broadcasting\Broadcasters\Broadcaster;

interface BroadcastChannelRegistrar
{
    public function register(Broadcaster $broadcaster): void;
}
