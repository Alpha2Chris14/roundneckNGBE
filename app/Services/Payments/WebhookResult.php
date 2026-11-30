<?php

namespace App\Services\Payments;

final class WebhookResult
{
    public function __construct(
        public readonly string $eventId,
        public readonly string $type,
        public readonly ?string $reference,
        public readonly array $payload,
    ) {}
}
