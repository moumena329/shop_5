<?php

namespace App\Shared\Contracts;

interface EventPublisher
{
    public function publish(string $routingKey, array $payload): void;
}
