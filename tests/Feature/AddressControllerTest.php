<?php

namespace Tests\Feature;

use App\Models\Address;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class AddressControllerTest extends TestCase
{
    use BuildsShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    public function test_saved_address_persists_coordinates_selected_from_the_map(): void
    {
        $customer = $this->customer('map@example.com');
        $address = [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'line1' => '12 Marina Road',
            'city' => 'Lagos',
            'country' => 'NG',
            'latitude' => 6.4541,
            'longitude' => 3.3947,
        ];

        $response = $this->actingAsUser($customer)->postJson('/api/v1/addresses', $address);

        $response->assertCreated()
            ->assertJsonPath('data.latitude', 6.4541)
            ->assertJsonPath('data.longitude', 3.3947);
        $saved = Address::findOrFail($response->json('data.id'));
        $this->assertSame(6.4541, $saved->latitude);
        $this->assertSame(3.3947, $saved->longitude);
    }

    public function test_address_coordinates_must_be_in_range(): void
    {
        $customer = $this->customer('invalid-map@example.com');

        $response = $this->actingAsUser($customer)->postJson('/api/v1/addresses', [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'line1' => '12 Marina Road',
            'city' => 'Lagos',
            'country' => 'NG',
            'latitude' => 91,
            'longitude' => 181,
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['latitude', 'longitude']);
        $this->assertDatabaseCount('addresses', 0);
    }

    public function test_address_requires_a_matching_coordinate_pair(): void
    {
        $customer = $this->customer('partial-map@example.com');

        $response = $this->actingAsUser($customer)->postJson('/api/v1/addresses', [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'line1' => '12 Marina Road',
            'city' => 'Lagos',
            'country' => 'NG',
            'latitude' => 6.4541,
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['longitude']);
    }
}
