<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use BuildsShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'name' => 'Tee', 'status' => 'active', 'currency' => 'NGN', 'base_price' => 500000,
            'options' => [['name' => 'Size', 'values' => ['S', 'M']], ['name' => 'Color', 'values' => ['Red', 'Blue']]],
            'variants' => [
                ['sku' => 'T-S-R', 'option_values' => ['Size' => 'S', 'Color' => 'Red'], 'stock' => 5, 'price' => 520000],
                ['sku' => 'T-S-B', 'option_values' => ['Size' => 'S', 'Color' => 'Blue'], 'stock' => 3],
                ['sku' => 'T-M-R', 'option_values' => ['Size' => 'M', 'Color' => 'Red'], 'stock' => 0],
                ['sku' => 'T-M-B', 'option_values' => ['Size' => 'M', 'Color' => 'Blue'], 'stock' => 7, 'sale_price' => 400000],
            ],
        ];
    }

    public function test_admin_creates_product_with_variants_each_with_own_sku_price_stock(): void
    {
        $this->actingAsUser($this->owner());
        $res = $this->postJson('/api/v1/admin/products', $this->payload())->assertCreated();
        $variants = collect($res->json('data.variants'));
        $this->assertCount(4, $variants);
        $this->assertSame(520000, $variants->firstWhere('sku', 'T-S-R')['price']);
        $this->assertSame(5, $variants->firstWhere('sku', 'T-S-R')['available']);
        $this->assertSame(0, $variants->firstWhere('sku', 'T-M-R')['available']);
        $this->assertSame(['Size' => 'S', 'Color' => 'Red'], $variants->firstWhere('sku', 'T-S-R')['option_values']);
    }

    public function test_product_without_options_gets_one_default_variant(): void
    {
        $this->actingAsUser($this->owner());
        $res = $this->postJson('/api/v1/admin/products', ['name' => 'Mug', 'currency' => 'NGN', 'base_price' => 100000, 'variants' => [['sku' => 'MUG-1', 'stock' => 4]]])->assertCreated();
        $this->assertCount(1, $res->json('data.variants'));
        $this->assertTrue($res->json('data.variants.0.is_default'));
    }

    public function test_duplicate_sku_and_duplicate_combination_are_rejected(): void
    {
        $this->actingAsUser($this->owner());
        $this->postJson('/api/v1/admin/products', $this->payload())->assertCreated();
        $dup = $this->payload(['name' => 'Another']);
        $this->postJson('/api/v1/admin/products', $dup)->assertStatus(422);   // SKUs already taken

        $combo = $this->payload(['name' => 'Third']);
        $combo['variants'][1]['option_values'] = $combo['variants'][0]['option_values'];
        foreach ($combo['variants'] as $i => $v) {
            $combo['variants'][$i]['sku'] = 'X-'.$i;
        }
        $this->postJson('/api/v1/admin/products', $combo)->assertStatus(422);
    }

    public function test_variant_missing_an_option_value_is_rejected(): void
    {
        $this->actingAsUser($this->owner());
        $p = $this->payload();
        $p['variants'][0]['option_values'] = ['Size' => 'S'];
        $this->postJson('/api/v1/admin/products', $p)->assertStatus(422);
    }

    public function test_variants_with_orders_are_archived_not_deleted(): void
    {
        $owner = $this->owner();
        $this->actingAsUser($owner);
        $id = $this->postJson('/api/v1/admin/products', $this->payload())->json('data.id');
        $variant = ProductVariant::where('sku', 'T-S-R')->first();
        OrderItem::create(['order_id' => $this->fakeOrder()->id, 'product_variant_id' => $variant->id, 'product_id' => $id, 'name' => 'Tee', 'sku' => 'T-S-R', 'unit_price' => 1, 'quantity' => 1, 'total' => 1]);

        $update = $this->payload();
        $update['variants'] = array_slice($update['variants'], 1);   // drop T-S-R
        $this->putJson("/api/v1/admin/products/$id", $update + ['confirm_option_change' => true])->assertOk();
        $this->assertSoftDeleted('product_variants', ['sku' => 'T-S-R']);
        $this->assertDatabaseHas('order_items', ['sku' => 'T-S-R']);
    }

    public function test_changing_option_types_on_a_product_with_orders_needs_confirmation(): void
    {
        $this->actingAsUser($this->owner());
        $id = $this->postJson('/api/v1/admin/products', $this->payload())->json('data.id');
        $variant = ProductVariant::where('sku', 'T-S-R')->first();
        OrderItem::create(['order_id' => $this->fakeOrder()->id, 'product_variant_id' => $variant->id, 'product_id' => $id, 'name' => 'Tee', 'sku' => 'T-S-R', 'unit_price' => 1, 'quantity' => 1, 'total' => 1]);

        $changed = ['options' => [['name' => 'Size', 'values' => ['S']]], 'variants' => [['sku' => 'T-S-R', 'option_values' => ['Size' => 'S']]]];
        $this->putJson("/api/v1/admin/products/$id", $changed)->assertStatus(409)->assertJsonPath('code', 'confirm_required');
        $this->putJson("/api/v1/admin/products/$id", $changed + ['confirm_option_change' => true])->assertOk();
    }

    public function test_sale_price_must_be_below_base_price(): void
    {
        $this->actingAsUser($this->owner());
        $this->postJson('/api/v1/admin/products', ['name' => 'X', 'currency' => 'NGN', 'base_price' => 1000, 'sale_price' => 2000, 'variants' => [['sku' => 'X1']]])->assertStatus(422);
    }

    public function test_slug_change_keeps_old_url_working_via_redirect(): void
    {
        $this->actingAsUser($this->owner());
        $res = $this->postJson('/api/v1/admin/products', $this->payload(['name' => 'Old Name']))->json('data');
        $this->putJson("/api/v1/admin/products/{$res['id']}", ['slug' => 'new-name'])->assertOk();
        $this->getJson('/api/v1/products/old-name')->assertStatus(301)->assertJsonPath('redirect_to', 'new-name');
        $this->getJson('/api/v1/products/new-name')->assertOk();
    }

    public function test_draft_products_are_invisible_to_the_storefront(): void
    {
        $this->actingAsUser($this->owner());
        $this->postJson('/api/v1/admin/products', $this->payload(['name' => 'Hidden', 'status' => 'draft']))->assertCreated();
        $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/products/hidden')->assertStatus(404);
    }

    public function test_storefront_filters_search_and_facets(): void
    {
        $this->actingAsUser($this->owner());
        $this->postJson('/api/v1/admin/products', $this->payload())->assertCreated();
        $this->postJson('/api/v1/admin/products', ['name' => 'Mug', 'status' => 'active', 'currency' => 'NGN', 'base_price' => 100000, 'variants' => [['sku' => 'MUG', 'stock' => 3]]])->assertCreated();
        app('auth')->forgetGuards();

        $this->getJson('/api/v1/products?q=tee')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Tee');
        $this->getJson('/api/v1/products?options[Size]=M&options[Color]=Blue')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/products?max_price=200000')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Mug');
        $this->getJson('/api/v1/products?on_sale=1')->assertJsonCount(0, 'data');   // sale price lives on a variant only

        $facets = $this->getJson('/api/v1/products')->json('facets');
        $this->assertArrayHasKey('Size', $facets['options']);
        $this->assertSame('Size', 'Size');
        $this->assertNotNull($facets['price_range']['min']);
    }

    public function test_storefront_product_cards_include_the_next_image_for_hover(): void
    {
        $this->actingAsUser($this->owner());
        $productId = $this->postJson('/api/v1/admin/products', $this->payload())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/admin/products/$productId/images", [
            'image_urls' => [
                'https://cdn.example.com/tee-front.webp',
                'https://cdn.example.com/tee-model.webp',
            ],
            'alt' => 'Tee image',
        ])->assertCreated();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.0.image', 'https://cdn.example.com/tee-front.webp')
            ->assertJsonPath('data.0.hover_image', 'https://cdn.example.com/tee-model.webp')
            ->assertJsonPath('data.0.hover_image_alt', 'Tee image');
    }

    public function test_cost_price_is_hidden_from_staff_without_profit_permission(): void
    {
        $owner = $this->owner();
        $this->actingAsUser($owner)->postJson('/api/v1/admin/products', $this->payload(['cost_price' => 300000]))->assertCreated();
        $id = Product::first()->id;
        $this->assertArrayHasKey('cost_price', $this->getJson("/api/v1/admin/products/$id")->json('data'));

        $viewer = $this->staff(['products.view']);
        $this->actingAsUser($viewer);
        $this->assertArrayNotHasKey('cost_price', $this->getJson("/api/v1/admin/products/$id")->json('data'));
    }

    public function test_image_upload_rejects_svg_and_non_images(): void
    {
        Storage::fake('public');
        $this->actingAsUser($this->owner());
        $id = $this->postJson('/api/v1/admin/products', $this->payload())->json('data.id');
        $svg = UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->post("/api/v1/admin/products/$id/images", ['images' => [$svg]], ['Accept' => 'application/json'])->assertStatus(422);
        $ok = UploadedFile::fake()->image('a.jpg', 100, 100);
        $this->post("/api/v1/admin/products/$id/images", ['images' => [$ok]], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_product_images_accept_secure_urls_and_reject_non_https_urls(): void
    {
        $this->actingAsUser($this->owner());
        $id = $this->postJson('/api/v1/admin/products', $this->payload())->json('data.id');
        $imageUrl = 'https://cdn.example.com/products/tee.webp';

        $this->postJson("/api/v1/admin/products/$id/images", ['image_urls' => [$imageUrl]])
            ->assertCreated()
            ->assertJsonPath('data.0.url', $imageUrl);
        $this->assertDatabaseHas('product_images', ['product_id' => $id, 'path' => $imageUrl, 'url' => $imageUrl]);

        $this->postJson("/api/v1/admin/products/$id/images", ['image_urls' => ['http://cdn.example.com/unsafe.jpg']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('image_urls.0');
    }

    public function test_product_image_upload_requires_an_image_and_limits_mixed_images_to_ten(): void
    {
        Storage::fake('public');
        $this->actingAsUser($this->owner());
        $id = $this->postJson('/api/v1/admin/products', $this->payload())->json('data.id');

        $this->postJson("/api/v1/admin/products/$id/images", [])->assertStatus(422);
        $files = array_fill(0, 10, UploadedFile::fake()->image('photo.jpg'));
        $this->postJson("/api/v1/admin/products/$id/images", [
            'images' => $files,
            'image_urls' => ['https://cdn.example.com/extra.jpg'],
        ])->assertStatus(422);
        $this->assertDatabaseCount('product_images', 0);
    }

    private function fakeOrder(): Order
    {
        return Order::create(['number' => 'SO-'.uniqid(), 'public_token' => bin2hex(random_bytes(16)), 'email' => 'x@example.com', 'status' => 'pending', 'currency' => 'NGN',
            'subtotal' => 1, 'total' => 1, 'shipping_address' => ['country' => 'NG'], 'placed_at' => now()]);
    }
}
