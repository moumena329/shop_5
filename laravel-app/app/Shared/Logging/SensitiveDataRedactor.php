<?php

namespace App\Shared\Logging;

final class SensitiveDataRedactor
{
    private const REDACTED = '[REDACTED]';
    private const REDACTED_JWT = '[REDACTED_JWT]';
    private const SENSITIVE_KEY_PATTERN = '/(password|passwd|pwd|secret|token|jwt|authorization|cookie|api[_-]?key|credential|private[_-]?key)/i';

    public static function redactValue(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
            return self::REDACTED;
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::redactValue($v, is_string($k) ? $k : null);
            }

            return $out;
        }

        if (is_object($value)) {
            if (method_exists($value, '__toString')) {
                return self::redactString((string) $value);
            }

            return self::redactValue((array) $value);
        }

        if (is_string($value)) {
            return self::redactString($value);
        }

        return $value;
    }

    public static function redactString(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        $text = preg_replace('/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/', self::REDACTED_JWT, $text) ?? $text;
        $text = preg_replace('/\b(Bearer)\s+[A-Za-z0-9\-_.=:+\\/]+/i', '$1 '.self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\b(Basic)\s+[A-Za-z0-9+\/=]+/i', '$1 '.self::REDACTED, $text) ?? $text;
        $text = preg_replace('/([a-zA-Z][a-zA-Z0-9+.-]*:\/\/[^:\s\/]+):([^@\s\/]+)@/', '$1:'.self::REDACTED.'@', $text) ?? $text;
        $text = preg_replace(
            '/("?(?:password|passwd|password_confirmation|current_password|new_password|access_token|refresh_token|token|jwt|secret|app_key|mail_password|rabbitmq_password)"?\s*[:=]\s*)"[^"]*"/i',
            '$1"'.self::REDACTED.'"',
            $text,
        ) ?? $text;
        $text = preg_replace(
            '/(\b(?:password|passwd|access_token|refresh_token|token|secret|jwt)=)([^\s&]+)/i',
            '$1'.self::REDACTED,
            $text,
        ) ?? $text;

        return $text;
    }
}
