<?php

namespace App\Shared\Logging;

use App\Shared\Observability\CorrelationContext;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\LogRecord;

final class ObservabilityJsonFormatter extends NormalizerFormatter
{
    public function __construct()
    {
        parent::__construct('Y-m-d\TH:i:s.uP');
    }

    public function format(LogRecord $record): string
    {
        $correlationId = null;
        if (app()->bound(CorrelationContext::class)) {
            $correlationId = app(CorrelationContext::class)->getOrNull();
        }

        $context = SensitiveDataRedactor::redactValue($record->context);
        if (! is_array($context)) {
            $context = ['value' => $context];
        }

        if ($correlationId === null && isset($context['correlation_id']) && is_string($context['correlation_id'])) {
            $correlationId = $context['correlation_id'];
        }
        unset($context['correlation_id'], $context['service'], $context['instance']);

        $payload = [
            'timestamp' => $record->datetime->format('Y-m-d\TH:i:s.uP'),
            'level' => $record->level->getName(),
            'service' => (string) config('observability.service_name', 'laravel-app'),
            'instance' => (string) config('observability.instance_name', env('INSTANCE_NAME', 'app')),
            'correlation_id' => $correlationId,
            'channel' => $record->channel,
            'message' => SensitiveDataRedactor::redactString($record->message),
        ];

        if ($context !== []) {
            $payload['context'] = $this->normalize($context);
        }

        return $this->toJson($payload, true)."\n";
    }
}
