<?php

namespace App\Services\Shipping;

final class ShipmentRequest
{
    /**
     * @param  array  $items  [['weight_grams'=>int,'quantity'=>int,'unit_price'=>int,'length_mm'=>?int,'width_mm'=>?int,'height_mm'=>?int]]
     * @param  array  $origin  ['country','state','city','zip','street1','name']
     * @param  array  $destination  ['country','region','postal_code','city','line1','name']
     */
    public function __construct(
        public array $items,
        public array $origin,
        public array $destination,
        public string $currency,
        public int $subtotal,
    ) {}

    public function totalWeightGrams(): int
    {
        return (int) array_sum(array_map(fn ($i) => ($i['weight_grams'] ?? 0) * $i['quantity'], $this->items));
    }

    public function totalQuantity(): int
    {
        return (int) array_sum(array_column($this->items, 'quantity'));
    }

    public function cacheKey(): string
    {
        return 'ship:rates:v2:'.md5(json_encode([$this->items, $this->origin, $this->destination, $this->currency, $this->subtotal]));
    }
}
