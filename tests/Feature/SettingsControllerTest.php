<?php

namespace Tests\Feature;

use App\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class SettingsControllerTest extends TestCase
{
    use BuildsShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    public function test_unconfigured_store_settings_use_configured_defaults(): void
    {
        $owner = $this->owner();

        $response = $this->actingAsUser($owner)->getJson('/api/v1/admin/settings');

        $response->assertOk()
            ->assertJsonPath('data.store_name', config('shop.name'))
            ->assertJsonPath('data.default_country', config('shop.shipping.origin.country'));
    }

    public function test_admin_location_saves_an_address_selected_from_the_map(): void
    {
        $owner = $this->owner();
        $address = [
            'line1' => '12 Marina Road',
            'city' => 'Lagos',
            'region' => 'Lagos',
            'country' => 'NG',
            'latitude' => 6.4541,
            'longitude' => 3.3947,
        ];

        $response = $this->actingAsUser($owner)->postJson('/api/v1/admin/locations', [
            'name' => 'Map-selected warehouse',
            'code' => 'map-selected',
            'address' => $address,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.address.latitude', 6.4541)
            ->assertJsonPath('data.address.longitude', 3.3947);
        $location = Location::where('code', 'map-selected')->firstOrFail();
        $this->assertSame(6.4541, $location->address['latitude']);
        $this->assertSame(3.3947, $location->address['longitude']);
    }
}
