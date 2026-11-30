<?php

namespace Tests\Feature;

use App\Contracts\ShippingProvider;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\Shipping\ShipmentRequest;
use App\Services\Shipping\ShippingRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class ThrowingProvider implements ShippingProvider
{
    public function code(): string { return 'boom'; }
    public function isEnabled(): bool { return true; }
    public function supports(array $o, array $d): bool { return true; }
    public function getRates(ShipmentRequest $r): array { throw new \RuntimeException('carrier API down'); }
    public function createLabel(Shipment $s, string $rateId): array { return []; }
    public function track(string $c, string $t): array { return []; }
}

class FakeLiveProvider extends ThrowingProvider
{
    public function code(): string { return 'fake'; }
    public function getRates(ShipmentRequest $r): array
    {
        return [new ShippingRate('fake:1', 'FakeCarrier Express', 'FakeCarrier', 987000, $r->currency, 1, 2, 'fake')];
    }
}

class ShippingTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    private function rates(string $country, int $qty = 1, array $product = []): \Illuminate\Testing\TestResponse
    {
        $v = $this->product($product + ['base_price' => 100000, 'weight_grams' => 500], 20);
        $token = $this->guestCart($v, $qty);
        return $this->withHeaders(['X-Cart-Token' => $token])->postJson('/api/v1/checkout/shipping-rates', ['shipping_address' => $this->address($country)]);
    }

    public function test_domestic_flat_rate_from_zone(): void
    {
        $r = $this->rates('NG')->assertOk();
        $this->assertSame(150000, $r->json('data.0.price'));
        $this->assertSame('zone:1', $r->json('data.0.id'));
    }

    public function test_international_uses_weight_brackets(): void
    {
        $this->assertSame(1500000, $this->rates('GB', 1, ['weight_grams' => 500])->json('data.0.price'));
        $this->assertSame(3500000, $this->rates('GB', 4, ['weight_grams' => 500])->json('data.0.price'));    // 2kg
        $this->assertSame([], $this->rates('GB', 20, ['weight_grams' => 500])->json('data'));                // 10kg: beyond the last bracket
    }

    public function test_free_over_threshold_and_handling_fee(): void
    {
        ShippingMethod::where('name', 'Standard delivery')->update(['free_over' => 200000]);
        $this->assertSame(150000, $this->rates('NG', 1)->json('data.0.price'));
        $this->assertSame(0, $this->rates('NG', 3)->json('data.0.price'));
        ShippingMethod::where('name', 'Standard delivery')->update(['free_over' => null, 'handling_fee' => 5000]);
        $this->assertSame(155000, $this->rates('NG', 1)->json('data.0.price'));
    }

    public function test_pickup_method_is_free(): void
    {
        ShippingZone::where('name', 'Domestic')->first()->methods()->create(['name' => 'Store pickup', 'type' => 'pickup', 'currency' => 'NGN']);
        $prices = collect($this->rates('NG')->json('data'))->pluck('price', 'label');
        $this->assertSame(0, $prices['Store pickup']);
    }

    public function test_postcode_patterns_and_inactive_zones(): void
    {
        ShippingZone::query()->update(['is_active' => false]);
        $this->assertSame([], $this->rates('NG')->json('data'));
        $z = ShippingZone::create(['name' => 'Lagos mainland', 'countries' => ['NG'], 'postcodes' => ['100*'], 'priority' => 50]);
        $z->methods()->create(['name' => 'Same-day', 'type' => 'flat', 'config' => ['amount' => 99000], 'currency' => 'NGN']);
        $this->assertSame(99000, $this->rates('NG')->json('data.0.price'));   // address postal code is 100001
    }

    public function test_live_provider_failure_falls_back_to_zone_rates(): void
    {
        config(['shop.shipping.live_enabled' => true, 'shop.shipping.providers' => ['boom' => ThrowingProvider::class]]);
        $r = $this->rates('NG')->assertOk();
        $this->assertSame(150000, $r->json('data.0.price'));
        $this->assertSame('zone', $r->json('data.0.provider'));
    }

    public function test_live_rates_are_used_when_available_and_normalised(): void
    {
        config(['shop.shipping.live_enabled' => true, 'shop.shipping.providers' => ['fake' => FakeLiveProvider::class]]);
        $r = $this->rates('NG')->assertOk();
        $this->assertSame('fake:1', $r->json('data.0.id'));
        $this->assertSame('FakeCarrier', $r->json('data.0.carrier'));
        $this->assertSame(987000, $r->json('data.0.price'));
    }

    public function test_customer_cannot_pick_a_rate_that_was_not_offered(): void
    {
        config(['shop.shipping.live_enabled' => true, 'shop.shipping.providers' => ['fake' => FakeLiveProvider::class]]);
        $this->bankAccount();
        $token = $this->guestCart($this->product());
        $this->checkout($token, 'bank_transfer', ['shipping_rate_id' => 'fake:999'])->assertStatus(422)->assertJsonPath('code', 'shipping_unavailable');
    }

    public function test_digital_products_need_no_shipping(): void
    {
        $this->bankAccount();
        $v = $this->product(['requires_shipping' => false, 'base_price' => 50000]);
        $token = $this->guestCart($v);
        $this->withHeaders(['X-Cart-Token' => $token])->postJson('/api/v1/checkout/shipping-rates', ['shipping_address' => $this->address()])->assertOk()->assertJsonCount(0, 'data');
        $res = $this->withHeaders(['X-Cart-Token' => $token])->postJson('/api/v1/checkout', ['email' => 'd@example.com', 'shipping_address' => $this->address(), 'payment_method' => 'bank_transfer'])->assertCreated();
        $this->assertSame(50000, $res->json('data.order.total'));
    }

    public function test_admin_zone_management_needs_permission(): void
    {
        $this->actingAsUser($this->staff(['shipping.view']))->getJson('/api/v1/admin/shipping/zones')->assertOk();
        $this->postJson('/api/v1/admin/shipping/zones', ['name' => 'X', 'countries' => ['US']])->assertStatus(403);
        $this->actingAsUser($this->staff(['shipping.manage'], 'm@example.com'))->postJson('/api/v1/admin/shipping/zones', ['name' => 'USA', 'countries' => ['US']])->assertCreated();
    }
}
