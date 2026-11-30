<?php

namespace App\Services\Orders;

use App\Models\TaxRate;

class TaxService
{
    /** @return array{bps:int, applies_to_shipping:bool} */
    public function rateFor(?string $country, ?string $region, string $taxClass = 'standard'): array
    {
        if (! $country) {
            return ['bps' => 0, 'applies_to_shipping' => false];
        }
        $rate = TaxRate::where('is_active', true)
            ->where('tax_class', $taxClass)
            ->where(fn ($q) => $q->whereNull('country')->orWhere('country', $country))
            ->where(fn ($q) => $q->whereNull('region')->orWhere('region', $region))
            ->orderByDesc('priority')
            ->orderByRaw('region IS NULL')
            ->orderByRaw('country IS NULL')
            ->first();

        return $rate
            ? ['bps' => $rate->rate_bps, 'applies_to_shipping' => $rate->applies_to_shipping]
            : ['bps' => 0, 'applies_to_shipping' => false];
    }
}
