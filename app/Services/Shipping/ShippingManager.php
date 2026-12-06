<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resolution order:
 *  1. live rates from enabled carrier adapters (timeout + cached)
 *  2. admin-defined zone rates (always the fallback)
 * Pickup methods from zones are always offered.
 */
class ShippingManager
{
    public function __construct(private ZoneRateProvider $zones) {}

    /** @return ShippingRate[] */
    public function rates(ShipmentRequest $request): array
    {
        $rates = Cache::remember($request->cacheKey(), (int) config('shop.shipping.cache_seconds'), function () use ($request): array {
            $live = [];
            if (config('shop.shipping.live_enabled')) {
                foreach ($this->providers() as $provider) {
                    try {
                        if ($provider->isEnabled() && $provider->supports($request->origin, $request->destination)) {
                            $live = array_merge($live, $provider->getRates($request));
                        }
                    } catch (Throwable $e) {
                        Log::warning('Shipping provider failed, falling back to zones', ['provider' => $provider->code(), 'error' => $e->getMessage()]);
                    }
                }
            }

            $zone = $this->zones->getRates($request);

            if ($live) {
                $pickup = array_filter($zone, fn ($r) => str_contains($r->label, '[pickup]') || ($r->meta['type'] ?? null) === 'pickup');
                $all = array_merge($live, array_values($pickup));
            } else {
                $all = $zone;
            }
            usort($all, fn ($a, $b) => $a->price <=> $b->price);

            return array_map(
                fn (ShippingRate $rate): array => $rate->toCacheArray(),
                array_values($all),
            );
        });

        return array_map(fn (array $rate): ShippingRate => ShippingRate::fromCacheArray($rate), $rates);
    }

    /** Re-resolve rates server-side and return the one the customer picked (never trust a client price). */
    public function find(string $rateId, ShipmentRequest $request): ?ShippingRate
    {
        foreach ($this->rates($request) as $rate) {
            if ($rate->id === $rateId) {
                return $rate;
            }
        }

        return null;
    }

    public function provider(string $code): ?ShippingProvider
    {
        foreach ($this->providers() as $p) {
            if ($p->code() === $code) {
                return $p;
            }
        }

        return null;
    }

    /** @return ShippingProvider[] */
    public function providers(): array
    {
        return array_map(fn ($class) => app($class), array_values(config('shop.shipping.providers', [])));
    }
}
