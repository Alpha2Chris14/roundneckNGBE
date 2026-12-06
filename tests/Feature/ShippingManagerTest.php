<?php

namespace Tests\Feature;

use App\Services\Shipping\ShipmentRequest;
use App\Services\Shipping\ShippingManager;
use App\Services\Shipping\ShippingRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class ShippingManagerTest extends TestCase
{
    use BuildsShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    public function test_shipping_rates_are_cached_as_arrays_and_rehydrated_as_value_objects(): void
    {
        config(['cache.default' => 'array', 'shop.shipping.live_enabled' => false]);
        Cache::flush();

        $request = new ShipmentRequest(
            items: [['weight_grams' => 500, 'quantity' => 1, 'unit_price' => 10000]],
            origin: ['country' => 'NG'],
            destination: ['country' => 'NG', 'region' => 'Lagos', 'postal_code' => '100001'],
            currency: config('shop.base_currency'),
            subtotal: 10000,
        );
        $legacyKey = 'ship:rates:'.substr($request->cacheKey(), strlen('ship:rates:v2:'));
        Cache::put($legacyKey, [new \stdClass], 60);

        $manager = app(ShippingManager::class);
        $rates = $manager->rates($request);
        $cachedRates = Cache::get($request->cacheKey());
        $rehydratedRates = $manager->rates($request);

        $this->assertNotEmpty($rates);
        $this->assertInstanceOf(ShippingRate::class, $rates[0]);
        $this->assertIsArray($cachedRates[0]);
        $this->assertSame($rates[0]->id, $cachedRates[0]['id']);
        $this->assertEquals($rates, $rehydratedRates);
    }
}
