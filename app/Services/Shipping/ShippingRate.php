<?php

namespace App\Services\Shipping;

final class ShippingRate
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly ?string $carrier,
        public readonly int $price,
        public readonly string $currency,
        public readonly ?int $etaMinDays = null,
        public readonly ?int $etaMaxDays = null,
        public readonly string $provider = 'zone',
        public readonly array $meta = [],
    ) {}

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'label' => $this->label, 'carrier' => $this->carrier,
            'price' => $this->price, 'currency' => $this->currency,
            'eta_min_days' => $this->etaMinDays, 'eta_max_days' => $this->etaMaxDays,
            'provider' => $this->provider,
        ];
    }
}
