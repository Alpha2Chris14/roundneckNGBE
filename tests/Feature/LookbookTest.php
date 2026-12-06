<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class LookbookTest extends TestCase
{
    use BuildsShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    public function test_storefront_returns_the_products_and_variants_assigned_to_each_look(): void
    {
        $joggers = $this->product(['name' => 'Blue joggers']);
        $polo = $this->product(['name' => 'Cream polo']);
        $this->actingAsUser($this->owner());
        Storage::fake(config('shop.media_disk'));

        $lookId = $this->postJson('/api/v1/admin/looks', [
            'title' => 'The City Edit',
            'is_active' => true,
            'pins' => [
                ['product_id' => $joggers->product_id, 'variant_id' => $joggers->id, 'label' => 'Blue joggers', 'x' => 42, 'y' => 62],
                ['product_id' => $polo->product_id, 'variant_id' => $polo->id, 'label' => 'Cream polo', 'x' => 54, 'y' => 28],
            ],
        ])->assertCreated()->json('data.id');

        $this->post("/api/v1/admin/looks/$lookId/image", [
            'image' => UploadedFile::fake()->image('city-edit.png'),
        ])->assertOk();

        $looks = $this->getJson('/api/v1/looks')->assertOk()->json('data');
        $look = collect($looks)->firstWhere('id', $lookId);

        $this->assertNotNull($look);
        $this->assertSame(['Blue joggers', 'Cream polo'], array_column($look['pieces'], 'name'));
        $this->assertSame([$joggers->id, $polo->id], array_column($look['pins'], 'variant_id'));
        $this->assertSame($joggers->id, $look['pieces'][0]['default_variant_id']);
        $this->assertDatabaseHas('look_pins', [
            'look_id' => $lookId,
            'product_id' => $joggers->product_id,
            'product_variant_id' => $joggers->id,
        ]);
    }

    public function test_look_mapping_rejects_a_variant_from_a_different_product(): void
    {
        $joggers = $this->product(['name' => 'Blue joggers']);
        $polo = $this->product(['name' => 'Cream polo']);
        $this->actingAsUser($this->owner());

        $this->postJson('/api/v1/admin/looks', [
            'title' => 'Invalid pairing',
            'is_active' => true,
            'pins' => [[
                'product_id' => $joggers->product_id,
                'variant_id' => $polo->id,
                'x' => 50,
                'y' => 50,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('pins.0.variant_id');

        $this->assertDatabaseMissing('looks', ['title' => 'Invalid pairing']);
    }

    public function test_look_editor_requires_settings_permissions(): void
    {
        $staff = $this->staff(['settings.view']);

        $this->actingAsUser($staff)->getJson('/api/v1/admin/looks')->assertOk();
        $this->postJson('/api/v1/admin/looks', [
            'title' => 'Unauthorized look',
            'is_active' => true,
            'pins' => [],
        ])->assertForbidden();

        $this->assertDatabaseMissing('looks', ['title' => 'Unauthorized look']);
    }

    public function test_runway_settings_are_public_and_validate_the_runway_styles(): void
    {
        $this->actingAsUser($this->owner())->putJson('/api/v1/admin/settings', [
            'settings' => ['runway' => [
                'title' => 'Styled for every body.',
                'subtitle' => 'Shop the complete look.',
                'desktop_style' => 'cinema',
                'mobile_style' => 'morph',
                'panel_radius' => 20,
            ]],
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/store')->assertOk()
            ->assertJsonPath('data.settings.runway.title', 'Styled for every body.');

        $this->actingAsUser($this->owner())->putJson('/api/v1/admin/settings', [
            'settings' => ['runway' => ['desktop_style' => 'unexpected']],
        ])->assertUnprocessable();
    }

    public function test_adding_a_look_to_cart_is_atomic_when_a_piece_is_unavailable(): void
    {
        $available = $this->product(['name' => 'Blue joggers']);
        $unavailable = $this->product(['name' => 'Cream polo']);
        $unavailable->product()->update(['status' => 'archived']);

        $this->postJson('/api/v1/cart/items/bulk', [
            'items' => [
                ['variant_id' => $available->id, 'quantity' => 1],
                ['variant_id' => $unavailable->id, 'quantity' => 1],
            ],
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('cart_items', ['product_variant_id' => $available->id]);
    }

    public function test_adding_a_look_to_cart_adds_every_selected_variant(): void
    {
        $joggers = $this->product(['name' => 'Blue joggers']);
        $polo = $this->product(['name' => 'Cream polo']);

        $this->postJson('/api/v1/cart/items/bulk', [
            'items' => [
                ['variant_id' => $joggers->id, 'quantity' => 1],
                ['variant_id' => $polo->id, 'quantity' => 1],
            ],
        ])->assertCreated()->assertJsonCount(2, 'data.items');

        $this->assertDatabaseHas('cart_items', ['product_variant_id' => $joggers->id, 'quantity' => 1]);
        $this->assertDatabaseHas('cart_items', ['product_variant_id' => $polo->id, 'quantity' => 1]);
    }
}
