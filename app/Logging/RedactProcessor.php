<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/** Keeps secrets and personal data out of log files (Phase 8: logging with PII redaction). */
class RedactProcessor implements ProcessorInterface
{
    private const SENSITIVE_KEYS = ['password', 'password_confirmation', 'current_password', 'token', 'authorization', 'secret', 'card', 'cvv', 'account_number', 'otp', 'id_token', 'api_key', 'x-paystack-signature', 'two_factor_secret'];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->scrubString($record->message),
            context: $this->scrub($record->context),
            extra: $this->scrub($record->extra),
        );
    }

    private function scrub(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = $this->scrub($value);
            } elseif (is_string($value)) {
                $data[$key] = $this->scrubString($value);
            }
        }
        return $data;
    }

    private function isSensitiveKey(string $key): bool
    {
        $k = strtolower($key);
        foreach (self::SENSITIVE_KEYS as $needle) {
            if (str_contains($k, $needle)) {
                return true;
            }
        }
        return false;
    }

    public function scrubString(string $s): string
    {
        $s = preg_replace('/Bearer\s+[A-Za-z0-9\-\._~\+\/]+=*/i', 'Bearer [redacted]', $s) ?? $s;
        $s = preg_replace('/\b(?:\d[ -]?){13,19}\b/', '[card?]', $s) ?? $s;
        $s = preg_replace('/([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/', '$1***@$2', $s) ?? $s;
        return $s;
    }
}
