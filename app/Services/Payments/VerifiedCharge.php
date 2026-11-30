<?php

namespace App\Services\Payments;

final class VerifiedCharge
{
    /** @param string $status success|failed|pending|abandoned */
    public function __construct(
        public readonly string $status,
        public readonly int $amount = 0,
        public readonly string $currency = '',
        public readonly ?string $reference = null,
        public readonly array $raw = [],
    ) {}
}
