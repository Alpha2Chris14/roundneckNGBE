<?php

namespace Tests\Feature;

use App\Models\Discount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class DiscountTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
        $this->bankAccount();
    }

    private function cart(int $qty = 1, int $price = 100000): array
    {
        $v = $this->product(['base_price' => $price], 50);
        return [$v, $this->guestCart($v, $qty)];
    }

    private function apply(string $token, string $code)
    {
        return $this->withHeaders(['X-Cart-Token' => $token])->postJson('/api/v1/cart/coupon', ['code' => $code]);
    }

    public function test_percentage_and_fixed_discounts(): void
    {
        Discount::create(['name' => 'p', 'code' => 'PCT', 'type' => 'percentage', 'value' => 2500]);
        Discount::create(['name' => 'f', 'code' => 'FIX', 'type' => 'fixed', 'value' => 30000]);
        [, $t] = $this->cart(2);
        $this->apply($t, 'PCT')->assertOk()->assertJsonPath('data.totals.discount_total', 50000);
        $this->apply($t, 'FIX')->assertOk()->assertJsonPath('data.totals.discount_total', 30000)->assertJsonPath('data.totals.total', 170000);
    }

    public function test_fixed_discount_never_exceeds_the_order_value(): void
    {
        Discount::create(['name' => 'f', 'code' => 'BIG', 'type' => 'fixed', 'value' => 999999999]);
        [, $t] = $this->cart(1);
        $this->apply($t, 'BIG')->assertOk()->assertJsonPath('data.totals.total', 0);
    }

    public function test_invalid_expired_future_inactive_and_below_minimum_codes_are_refused(): void
    {
        Discount::create(['name' => 'old', 'code' => 'OLD', 'type' => 'percentage', 'value' => 1000, 'ends_at' => now()->subDay()]);
        Discount::create(['name' => 'soon', 'code' => 'SOON', 'type' => 'percentage', 'value' => 1000, 'starts_at' => now()->addDay()]);
        Discount::create(['name' => 'off', 'code' => 'OFF', 'type' => 'percentage', 'value' => 1000, 'is_active' => false]);
        Discount::create(['name' => 'min', 'code' => 'MIN', 'type' => 'percentage', 'value' => 1000, 'min_subtotal' => 500000]);
        [, $t] = $this->cart(1);
        foreach (['NOPE', 'OLD', 'SOON', 'OFF', 'MIN'] as $code) {
            $this->apply($t, $code)->assertStatus(422);
        }
        $this->withHeaders(['X-Cart-Token' => $t])->getJson('/api/v1/cart')->assertJsonPath('data.discount_code', null);
    }

    public function test_discount_limited_to_specific_products(): void
    {
        $a = $this->product(['base_price' => 100000], 10);
        $b = $this->product(['base_price' => 100000], 10);
        Discount::create(['name' => 'only a', 'code' => 'ONLYA', 'type' => 'percentage', 'value' => 5000, 'applies_to' => ['product_ids' => [$a->product_id]]]);
        $t = $this->guestCart($a);
        $this->withHeaders(['X-Cart-Token' => $t])->postJson('/api/v1/cart/items', ['variant_id' => $b->id, 'quantity' => 1])->assertCreated();
        $this->apply($t, 'ONLYA')->assertOk()->assertJsonPath('data.totals.discount_total', 50000);   // 50% of product A only
    }

    public function test_buy_two_get_one_free(): void
    {
        Discount::create(['name' => 'b2g1', 'code' => 'B2G1', 'type' => 'buy_x_get_y', 'buy_quantity' => 2, 'get_quantity' => 1, 'get_percent_bps' => 10000]);
        [, $t] = $this->cart(3);
        $this->apply($t, 'B2G1')->assertOk()->assertJsonPath('data.totals.discount_total', 100000);
        [, $t2] = $this->cart(2);
        $this->apply($t2, 'B2G1')->assertStatus(422);   // not enough items to trigger
    }

    public function test_tiered_percentage_by_quantity(): void
    {
        Discount::create(['name' => 'tier', 'code' => 'TIER', 'type' => 'percentage', 'value' => 500, 'tiers' => [['min_quantity' => 3, 'value' => 1000], ['min_quantity' => 5, 'value' => 2000]]]);
        [, $t] = $this->cart(5);
        $this->apply($t, 'TIER')->assertOk()->assertJsonPath('data.totals.discount_total', 100000);   // 20% of 500000
    }

    public function test_automatic_discount_applies_without_a_code(): void
    {
        Discount::create(['name' => 'auto', 'type' => 'percentage', 'value' => 1000, 'is_automatic' => true, 'min_subtotal' => 150000]);
        [, $t] = $this->cart(1);
        $this->withHeaders(['X-Cart-Token' => $t])->getJson('/api/v1/cart')->assertJsonPath('data.totals.discount_total', 0);
        [, $t2] = $this->cart(2);
        $this->withHeaders(['X-Cart-Token' => $t2])->getJson('/api/v1/cart')->assertJsonPath('data.totals.discount_total', 20000);
    }

    public function test_non_combinable_discounts_do_not_stack_but_combinable_ones_do(): void
    {
        Discount::create(['name' => 'auto', 'type' => 'percentage', 'value' => 500, 'is_automatic' => true, 'combinable' => false, 'priority' => 5]);
        Discount::create(['name' => 'code', 'code' => 'TEN', 'type' => 'percentage', 'value' => 1000, 'combinable' => false]);
        [, $t] = $this->cart(1);
        $this->apply($t, 'TEN')->assertOk()->assertJsonPath('data.totals.discount_total', 10000);

        Discount::query()->update(['combinable' => true]);
        $this->apply($t, 'TEN')->assertOk()->assertJsonPath('data.totals.discount_total', 14500);   // 10% then 5% of the rest
    }

    public function test_free_shipping_discount_zeroes_shipping_at_checkout(): void
    {
        Discount::create(['name' => 'ship', 'code' => 'FREESHIP', 'type' => 'free_shipping']);
        [, $t] = $this->cart(1);
        $this->apply($t, 'FREESHIP')->assertOk()->assertJsonPath('data.free_shipping', true);
        $res = $this->checkout($t)->assertCreated();
        $this->assertSame(0, $res->json('data.order.shipping_total'));
        $this->assertSame(100000, $res->json('data.order.total'));
    }

    public function test_per_customer_limit_is_enforced_at_checkout(): void
    {
        Discount::create(['name' => 'once', 'code' => 'ONCE', 'type' => 'percentage', 'value' => 1000, 'per_customer_limit' => 1]);
        [, $t1] = $this->cart(1);
        $this->apply($t1, 'ONCE')->assertOk();
        $this->checkout($t1)->assertCreated();

        [, $t2] = $this->cart(1);
        $this->apply($t2, 'ONCE')->assertOk();   // email unknown until checkout
        $this->checkout($t2)->assertStatus(422)->assertJsonPath('code', 'discount_invalid');   // same buyer@example.com
    }

    public function test_first_order_only(): void
    {
        Discount::create(['name' => 'welcome', 'code' => 'WELCOME', 'type' => 'percentage', 'value' => 1000, 'first_order_only' => true]);
        [, $t1] = $this->cart(1);
        $this->checkout($t1)->assertCreated();
        [, $t2] = $this->cart(1);
        $this->apply($t2, 'WELCOME')->assertOk();
        $this->checkout($t2)->assertStatus(422);
    }

    public function test_sale_items_can_be_excluded(): void
    {
        Discount::create(['name' => 'no sale', 'code' => 'FULLPRICE', 'type' => 'percentage', 'value' => 1000, 'applies_to_sale_items' => false]);
        $v = $this->product(['base_price' => 100000, 'sale_price' => 80000], 10);
        $t = $this->guestCart($v);
        $this->apply($t, 'FULLPRICE')->assertStatus(422);
    }

    public function test_bulk_code_generation_and_permissions(): void
    {
        $this->actingAsUser($this->staff(['discounts.view']))->postJson('/api/v1/admin/discounts', ['name' => 'x', 'type' => 'fixed', 'value' => 100])->assertStatus(403);
        $admin = $this->staff(['discounts.manage'], 'dm@example.com');
        $res = $this->actingAsUser($admin)->postJson('/api/v1/admin/discounts', ['name' => 'Promo', 'type' => 'percentage', 'value' => 1000, 'usage_limit' => 1, 'generate' => ['count' => 25, 'prefix' => 'VIP']])->assertCreated();
        $this->assertCount(25, array_unique($res->json('codes')));
        $this->assertSame(25, Discount::where('code', 'like', 'VIP%')->count());
        $this->postJson('/api/v1/admin/discounts', ['name' => 'bad', 'type' => 'percentage', 'value' => 20000])->assertStatus(422);
    }
}
