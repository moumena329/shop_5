<?php

namespace App\Shared\Messaging;

use App\Shared\Contracts\EventPublisher;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use RuntimeException;

class RabbitMqEventPublisher implements EventPublisher
{
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly string $vhost,
        private readonly string $exchange,
        private readonly string $emailQueue,
        private readonly string $emailRoutingKey,
        private readonly float $timeout = 2.0,
    ) {
    }

    public function publish(string $routingKey, array $payload): void
    {
        $connection = new AMQPStreamConnection(
            host: $this->host,
            port: $this->port,
            user: $this->user,
            password: $this->password,
            vhost: $this->vhost,
            connection_timeout: $this->timeout,
            read_write_timeout: $this->timeout,
        );

        try {
            $channel = $connection->channel();

            $channel->exchange_declare($this->exchange, 'topic', false, true, false);
            $channel->queue_declare($this->emailQueue, false, true, false, false);
            $channel->queue_bind($this->emailQueue, $this->exchange, $this->emailRoutingKey);

            $channel->confirm_select();

            $correlationId = (string) ($payload['correlation_id'] ?? '');
            $headers = ['x-retry-count' => 0];
            if ($correlationId !== '') {
                $headers['x-correlation-id'] = $correlationId;
            }

            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $props = [
                'content_type' => 'application/json',
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'message_id' => (string) ($payload['event_id'] ?? ''),
                'timestamp' => time(),
                'application_headers' => new AMQPTable($headers),
            ];
            if ($correlationId !== '') {
                $props['correlation_id'] = $correlationId;
            }
            $message = new AMQPMessage($body, $props);

            $channel->basic_publish($message, $this->exchange, $routingKey);
            $channel->wait_for_pending_acks($this->timeout);
            $channel->close();
        } catch (\Throwable $e) {
            throw new RuntimeException("RabbitMQ publish failed ({$routingKey}): {$e->getMessage()}", 0, $e);
        } finally {
            if ($connection->isConnected()) {
                $connection->close();
            }
        }
    }
}
