<?php

namespace App\Shared\Messaging;

use App\Shared\Contracts\EventPublisher;

class NullEventPublisher implements EventPublisher
{
    public function publish(string $routingKey, array $payload): void
    {
    }
}
