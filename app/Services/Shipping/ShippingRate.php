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

    /**
     * @return array{id: string, label: string, carrier: ?string, price: int, currency: string, eta_min_days: ?int, eta_max_days: ?int, provider: string, meta: array}
     */
    public function toCacheArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'carrier' => $this->carrier,
            'price' => $this->price,
            'currency' => $this->currency,
            'eta_min_days' => $this->etaMinDays,
            'eta_max_days' => $this->etaMaxDays,
            'provider' => $this->provider,
            'meta' => $this->meta,
        ];
    }

    /**
     * @param  array{id: string, label: string, carrier: ?string, price: int, currency: string, eta_min_days: ?int, eta_max_days: ?int, provider: string, meta: array}  $data
     */
    public static function fromCacheArray(array $data): self
    {
        return new self(
            id: $data['id'],
            label: $data['label'],
            carrier: $data['carrier'],
            price: $data['price'],
            currency: $data['currency'],
            etaMinDays: $data['eta_min_days'],
            etaMaxDays: $data['eta_max_days'],
            provider: $data['provider'],
            meta: $data['meta'],
        );
    }
}
