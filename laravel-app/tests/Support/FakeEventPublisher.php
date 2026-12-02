<?php

namespace Tests\Support;

use App\Shared\Contracts\EventPublisher;
use RuntimeException;

class FakeEventPublisher implements EventPublisher
{
    public bool $down = false;

    public array $published = [];

    public function publish(string $routingKey, array $payload): void
    {
        if ($this->down) {
            throw new RuntimeException('RabbitMQ broker unreachable');
        }

        $this->published[] = [
            'routing_key' => $routingKey,
            'payload' => $payload,
        ];
    }
}
