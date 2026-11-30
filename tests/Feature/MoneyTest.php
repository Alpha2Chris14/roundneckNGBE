<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\TaxRate;
use App\Services\Catalog\PricingService;
use App\Services\Orders\TotalsEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class MoneyTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    public function test_tax_exclusive_totals(): void
    {
        TaxRate::create(['name' => 'VAT', 'country' => 'NG', 'rate_bps' => 750, 'applies_to_shipping' => true]);
        $t = app(TotalsEngine::class)->calculate([['index' => 0, 'unit_price' => 100000, 'quantity' => 2]], 20000, 'NG', 'Lagos');
        $this->assertSame(200000, $t['subtotal']);
        $this->assertSame(15000, $t['lines'][0]['tax']);
        $this->assertSame(16500, $t['tax_total']);            // + 7.5% of shipping
        $this->assertSame(236500, $t['total']);
        $this->assertFalse($t['tax_inclusive']);
    }

    public function test_tax_inclusive_totals_do_not_add_tax_on_top(): void
    {
        config(['shop.prices_include_tax' => true]);
        TaxRate::create(['name' => 'VAT', 'country' => 'NG', 'rate_bps' => 750]);
        $t = app(TotalsEngine::class)->calculate([['index' => 0, 'unit_price' => 107500, 'quantity' => 1]], 0, 'NG', null);
        $this->assertSame(107500, $t['total']);
        $this->assertSame(7500, $t['tax_total']);
    }

    public function test_tax_rate_picks_the_most_specific_rule(): void
    {
        TaxRate::create(['name' => 'Federal', 'country' => 'US', 'rate_bps' => 0, 'priority' => 1]);
        TaxRate::create(['name' => 'California', 'country' => 'US', 'region' => 'CA', 'rate_bps' => 725, 'priority' => 5]);
        $e = app(TotalsEngine::class);
        $this->assertSame(7250, $e->calculate([['index' => 0, 'unit_price' => 100000, 'quantity' => 1]], 0, 'US', 'CA')['tax_total']);
        $this->assertSame(0, $e->calculate([['index' => 0, 'unit_price' => 100000, 'quantity' => 1]], 0, 'US', 'NY')['tax_total']);
        $this->assertSame(0, $e->calculate([['index' => 0, 'unit_price' => 100000, 'quantity' => 1]], 0, 'GB', null)['tax_total']);
    }

    public function test_total_never_goes_negative_and_discount_is_capped_per_line(): void
    {
        $t = app(TotalsEngine::class)->calculate([['index' => 0, 'unit_price' => 1000, 'quantity' => 1, 'discount' => 999999]], 0, 'NG', null);
        $this->assertSame(0, $t['total']);
        $this->assertSame(1000, $t['discount_total']);
    }

    public function test_totals_are_internally_consistent_for_random_carts(): void
    {
        TaxRate::create(['name' => 'VAT', 'country' => 'NG', 'rate_bps' => 750]);
        mt_srand(7);
        for ($i = 0; $i < 100; $i++) {
            $lines = [];
            for ($k = 0, $n = mt_rand(1, 5); $k < $n; $k++) {
                $lines[] = ['index' => $k, 'unit_price' => mt_rand(100, 900000), 'quantity' => mt_rand(1, 5), 'discount' => mt_rand(0, 1000)];
            }
            $t = app(TotalsEngine::class)->calculate($lines, mt_rand(0, 50000), 'NG', null);
            $this->assertSame($t['subtotal'] - $t['discount_total'] + $t['shipping_total'] + $t['tax_total'], $t['total']);
            $this->assertSame($t['tax_total'], array_sum(array_column($t['lines'], 'tax')));
        }
    }

    public function test_currency_conversion_respects_each_currencys_decimals(): void
    {
        Currency::where('code', 'USD')->update(['rate' => 0.001, 'is_enabled' => true]);
        Currency::where('code', 'JPY')->update(['rate' => 0.1, 'is_enabled' => true]);
        $p = app(PricingService::class);
        $p->flush();
        $this->assertSame(1000, $p->convert(1000000, 'NGN', 'USD'));     // 10,000.00 NGN -> 10.00 USD -> 1000 cents
        $this->assertSame(1000000, $p->convert(1000, 'USD', 'NGN'));
        $this->assertSame(1000, $p->convert(1000000, 'NGN', 'JPY'));     // JPY has no minor unit
        $this->assertSame(500, $p->convert(500, 'NGN', 'NGN'));
        $this->assertSame(500, $p->convert(500, 'NGN', 'XXX'));          // unknown currency: unchanged, never throws
        $this->assertTrue($p->isEnabled('USD'));
        $this->assertFalse($p->isEnabled('GBP'));
    }

    public function test_multi_currency_storefront_and_checkout(): void
    {
        $this->bankAccount('USD');
        Currency::where('code', 'USD')->update(['rate' => 0.001, 'is_enabled' => true]);
        app(PricingService::class)->flush();
        $v = $this->product(['base_price' => 1000000], 5);    // 10,000.00 NGN
        \App\Models\VariantPrice::create(['product_variant_id' => $v->id, 'currency' => 'EUR', 'price' => 777]);

        $card = $this->withHeaders(['X-Currency' => 'USD'])->getJson('/api/v1/products')->json('data.0');
        $this->assertSame('USD', $card['currency']);
        $this->assertSame(1000, $card['price_from']);

        $this->withoutHeader('X-Cart-Token');
        $res = $this->withHeaders(['X-Currency' => 'USD'])->postJson('/api/v1/cart/items', ['variant_id' => $v->id, 'quantity' => 1])->assertCreated();
        $this->assertSame('USD', $res->json('data.currency'));
        $this->assertSame(1000, $res->json('data.items.0.unit_price'));

        \App\Models\ShippingZone::first()->methods()->update(['currency' => 'NGN']);
        $token = $res->headers->get('X-Cart-Token');
        $order = $this->checkout($token)->assertCreated()->json('data.order');
        $this->assertSame('USD', $order['currency']);
        $this->assertSame(1150, $order['total']);   // $10.00 + shipping 1500 NGN = $1.50
    }

    public function test_unsupported_currency_is_not_accepted_for_the_cart(): void
    {
        $v = $this->product();
        $res = $this->withHeaders(['X-Currency' => 'EUR'])->postJson('/api/v1/cart/items', ['variant_id' => $v->id, 'quantity' => 1])->assertCreated();
        $this->assertSame('NGN', $res->json('data.currency'));   // EUR is not enabled -> falls back to base
        $this->putJson('/api/v1/cart', ['currency' => 'EUR'], ['X-Cart-Token' => $res->headers->get('X-Cart-Token')])->assertStatus(422);
    }
}
