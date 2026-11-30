<?php

namespace App\Services\Shipping;

use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\Catalog\PricingService;

/** Admin-controlled zones/methods. Works with zero external dependencies, so it is always the fallback. */
class ZoneRateProvider
{
    public function __construct(private PricingService $pricing) {}

    /** @return ShippingRate[] */
    public function getRates(ShipmentRequest $req): array
    {
        $zone = $this->matchZone($req->destination);
        if (! $zone) {
            return [];
        }
        $rates = [];
        foreach ($zone->methods()->where('is_active', true)->get() as $method) {
            $price = $this->price($method, $req);
            if ($price === null) {
                continue;
            }
            $rates[] = new ShippingRate(
                id: 'zone:'.$method->id,
                label: $method->name,
                carrier: null,
                price: $this->pricing->convert($price, $method->currency, $req->currency),
                currency: $req->currency,
                etaMinDays: $method->eta_min_days,
                etaMaxDays: $method->eta_max_days,
                provider: 'zone',
                meta: ['type' => $method->type, 'zone' => $zone->name],
            );
        }
        return $rates;
    }

    public function matchZone(array $dest): ?ShippingZone
    {
        $country = strtoupper($dest['country'] ?? '');
        $region = strtolower($dest['region'] ?? '');
        $postal = strtoupper(str_replace(' ', '', $dest['postal_code'] ?? ''));

        foreach (ShippingZone::where('is_active', true)->orderByDesc('priority')->orderBy('id')->get() as $zone) {
            $countries = array_map('strtoupper', $zone->countries ?? []);
            if (! in_array('*', $countries, true) && ! in_array($country, $countries, true)) {
                continue;
            }
            if ($zone->regions && ! in_array($region, array_map('strtolower', $zone->regions), true)) {
                continue;
            }
            if ($zone->postcodes) {
                $hit = false;
                foreach ($zone->postcodes as $pattern) {
                    if (fnmatch(strtoupper(str_replace(' ', '', $pattern)), $postal)) {
                        $hit = true;
                        break;
                    }
                }
                if (! $hit) {
                    continue;
                }
            }
            return $zone;
        }
        return null;
    }

    private function price(ShippingMethod $m, ShipmentRequest $req): ?int
    {
        $subtotalInMethodCurrency = $this->pricing->convert($req->subtotal, $req->currency, $m->currency);
        $cfg = $m->config ?? [];

        if ($m->type === 'pickup') {
            return 0;
        }
        if ($m->free_over !== null && $subtotalInMethodCurrency >= $m->free_over) {
            return 0;
        }

        $base = match ($m->type) {
            'flat' => (int) ($cfg['amount'] ?? 0),
            'free' => 0,
            'per_item' => (int) ($cfg['amount'] ?? 0) * $req->totalQuantity(),
            'weight' => $this->bracket($cfg['brackets'] ?? [], $req->totalWeightGrams(), 'up_to_grams'),
            'subtotal' => $this->bracket($cfg['brackets'] ?? [], $subtotalInMethodCurrency, 'up_to'),
            default => null,
        };

        return $base === null ? null : $base + (int) $m->handling_fee;
    }

    private function bracket(array $brackets, int $value, string $key): ?int
    {
        usort($brackets, fn ($a, $b) => ($a[$key] ?? PHP_INT_MAX) <=> ($b[$key] ?? PHP_INT_MAX));
        foreach ($brackets as $b) {
            if (! isset($b[$key]) || $value <= $b[$key]) {
                return (int) $b['amount'];
            }
        }
        return null;
    }
}
