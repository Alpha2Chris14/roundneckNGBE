<?php

namespace App\Services\Catalog;

use App\Models\Currency;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Cache;

class PricingService
{
    /**
     * Effective unit price of a variant in a given currency.
     * @return array{price:int, original:int, on_sale:bool, currency:string}
     */
    public function unitPrice(ProductVariant $variant, string $currency): array
    {
        $product = $variant->product;

        // explicit per-currency override wins
        $override = $variant->relationLoaded('prices')
            ? $variant->prices->firstWhere('currency', $currency)
            : $variant->prices()->where('currency', $currency)->first();
        if ($override) {
            $sale = $override->sale_price !== null && $override->sale_price < $override->price;
            return ['price' => $sale ? $override->sale_price : $override->price, 'original' => $override->price, 'on_sale' => $sale, 'currency' => $currency];
        }

        $original = $variant->price ?? $product->base_price;
        $sale = null;
        if ($variant->sale_price !== null) {
            $sale = $variant->sale_price;
        } elseif ($product->saleIsActive() && $variant->price === null) {
            $sale = $product->sale_price;
        }
        $onSale = $sale !== null && $sale < $original;
        $price = $onSale ? $sale : $original;

        return [
            'price' => $this->convert($price, $product->currency, $currency),
            'original' => $this->convert($original, $product->currency, $currency),
            'on_sale' => $onSale,
            'currency' => $currency,
        ];
    }

    public function convert(int $minor, string $from, string $to): int
    {
        if ($from === $to) {
            return $minor;
        }
        $rates = $this->currencies();
        $f = $rates[$from] ?? null;
        $t = $rates[$to] ?? null;
        if (! $f || ! $t) {
            return $minor; // unknown currency: caller should validate enabled currencies
        }
        $major = $minor / (10 ** $f['decimals']);
        $targetMajor = $major * ($t['rate'] / max($f['rate'], 0.00000001));
        return (int) round($targetMajor * (10 ** $t['decimals']));
    }

    public function decimals(string $currency): int
    {
        return $this->currencies()[$currency]['decimals'] ?? 2;
    }

    public function isEnabled(string $currency): bool
    {
        return $currency === config('shop.base_currency') || ($this->currencies()[$currency]['enabled'] ?? false);
    }

    public function flush(): void
    {
        Cache::forget('currencies:all');
    }

    private function currencies(): array
    {
        return Cache::remember('currencies:all', 600, fn () => Currency::all()->mapWithKeys(fn ($c) => [
            $c->code => ['rate' => (float) $c->rate, 'decimals' => (int) $c->decimals, 'enabled' => (bool) $c->is_enabled],
        ])->all());
    }
}
