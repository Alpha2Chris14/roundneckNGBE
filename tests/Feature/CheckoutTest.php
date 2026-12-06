<?php

namespace Tests\Feature;

use App\Models\Discount;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Services\Orders\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use BuildsShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
        $this->bankAccount();
    }

    public function test_guest_checkout_with_bank_transfer_creates_pending_order_and_reserves_stock(): void
    {
        $v = $this->product(['base_price' => 100000], 10);
        $token = $this->guestCart($v, 2);
        $res = $this->checkout($token)->assertCreated();

        $res->assertJsonPath('data.order.status', 'pending')
            ->assertJsonPath('data.order.payment_status', 'pending_verification')
            ->assertJsonPath('data.order.total', 350000)   // 2 x 1000.00 + 1500.00 domestic shipping
            ->assertJsonPath('data.payment.type', 'bank_transfer')
            ->assertJsonPath('data.payment.account_number', '0123456789');
        $this->assertNotEmpty($res->json('data.order_token'));

        $level = InventoryLevel::where('product_variant_id', $v->id)->first();
        $this->assertSame(10, $level->on_hand);
        $this->assertSame(2, $level->reserved);   // reserved, not yet sold
    }

    public function test_checkout_preserves_coordinates_selected_from_the_map(): void
    {
        $token = $this->guestCart($this->product());
        $address = $this->address() + ['latitude' => 6.4541, 'longitude' => 3.3947];

        $response = $this->checkout($token, 'bank_transfer', ['shipping_address' => $address])->assertCreated();

        $response->assertJsonPath('data.order.shipping_address.latitude', 6.4541)
            ->assertJsonPath('data.order.shipping_address.longitude', 3.3947);
    }

    public function test_client_cannot_tamper_with_prices(): void
    {
        $v = $this->product(['base_price' => 100000], 10);
        $this->withoutHeader('X-Cart-Token');
        $res = $this->postJson('/api/v1/cart/items', ['variant_id' => $v->id, 'quantity' => 1, 'price' => 1, 'unit_price' => 1])->assertCreated();
        $token = $res->headers->get('X-Cart-Token');
        $this->assertSame(100000, $res->json('data.items.0.unit_price'));

        $order = $this->checkout($token, 'bank_transfer', ['total' => 1, 'subtotal' => 1, 'shipping_total' => 0, 'items' => [['unit_price' => 1]]])->assertCreated();
        $this->assertSame(250000, $order->json('data.order.total'));
    }

    public function test_invalid_quantities_are_rejected(): void
    {
        $v = $this->product();
        $this->postJson('/api/v1/cart/items', ['variant_id' => $v->id, 'quantity' => -1])->assertStatus(422);
        $this->postJson('/api/v1/cart/items', ['variant_id' => $v->id, 'quantity' => 0])->assertStatus(422);
        $this->postJson('/api/v1/cart/items', ['variant_id' => $v->id, 'quantity' => 999])->assertStatus(422);   // more than in stock
    }

    public function test_last_item_cannot_be_sold_twice(): void
    {
        $v = $this->product([], 1);
        $a = $this->guestCart($v);
        $b = $this->guestCart($v);
        $this->checkout($a)->assertCreated();
        $this->checkout($b)->assertStatus(422)->assertJsonPath('code', 'insufficient_stock');
        $this->assertSame(1, InventoryLevel::where('product_variant_id', $v->id)->value('reserved'));
    }

    public function test_max_per_order_is_enforced(): void
    {
        $v = $this->product(['max_per_order' => 2], 10);
        $this->postJson('/api/v1/cart/items', ['variant_id' => $v->id, 'quantity' => 3])->assertStatus(422);
    }

    public function test_checkout_requires_shipping_method_and_rejects_unknown_rate(): void
    {
        $v = $this->product();
        $token = $this->guestCart($v);
        $body = ['email' => 'a@example.com', 'shipping_address' => $this->address(), 'payment_method' => 'bank_transfer'];
        $this->withHeaders(['X-Cart-Token' => $token])->postJson('/api/v1/checkout', $body)->assertStatus(422)->assertJsonPath('code', 'shipping_required');
        $this->withHeaders(['X-Cart-Token' => $token])->postJson('/api/v1/checkout', $body + ['shipping_rate_id' => 'zone:9999'])->assertStatus(422)->assertJsonPath('code', 'shipping_unavailable');
    }

    public function test_inactive_payment_method_cannot_be_used(): void
    {
        PaymentMethod::where('code', 'bank_transfer')->update(['is_active' => false]);
        $token = $this->guestCart($this->product());
        $this->checkout($token)->assertStatus(422)->assertJsonPath('code', 'payment_method_unavailable');
    }

    public function test_guest_can_track_with_email_or_token_and_nobody_else_can(): void
    {
        $token = $this->guestCart($this->product());
        $data = $this->checkout($token)->assertCreated()->json('data');
        $number = $data['order']['number'];

        $this->getJson("/api/v1/track-order?number=$number&email=buyer@example.com")->assertOk()->assertJsonPath('data.number', $number);
        $this->getJson("/api/v1/track-order?number=$number&token={$data['order_token']}")->assertOk();
        $this->getJson("/api/v1/track-order?number=$number&email=other@example.com")->assertStatus(404);
        $this->getJson("/api/v1/orders/$number")->assertStatus(404);
        $this->getJson("/api/v1/orders/$number?token=wrong")->assertStatus(404);
        $this->getJson("/api/v1/orders/$number?token={$data['order_token']}")->assertOk()->assertJsonMissingPath('data.public_token');
    }

    public function test_customer_cannot_read_another_customers_order(): void
    {
        $alice = $this->customer('alice@example.com');
        $this->actingAsUser($alice);
        $token = $this->guestCart($this->product());
        $number = $this->checkout($token)->assertCreated()->json('data.order.number');
        $this->getJson("/api/v1/orders/$number")->assertOk();

        $this->actingAsUser($this->customer('mallory@example.com'));
        $this->getJson("/api/v1/orders/$number")->assertStatus(404);
        $this->getJson('/api/v1/orders')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_guest_cart_merges_into_user_cart_on_login(): void
    {
        $v = $this->product();
        $guestToken = $this->guestCart($v, 2);
        $user = $this->customer('merge@example.com');

        $this->actingAsUser($user);
        $this->withoutHeader('X-Cart-Token');
        $this->postJson('/api/v1/cart/items', ['variant_id' => $v->id, 'quantity' => 1])->assertCreated();   // the user's own cart

        $cart = $this->withHeaders(['X-Cart-Token' => $guestToken])->getJson('/api/v1/cart')->assertOk();
        $this->assertSame(3, collect($cart->json('data.items'))->sum('quantity'));
        $this->assertDatabaseMissing('carts', ['token' => $guestToken]);   // guest cart folded into the user's
    }

    public function test_expired_unpaid_orders_are_cancelled_and_stock_released(): void
    {
        $v = $this->product([], 5);
        $number = $this->checkout($this->guestCart($v, 2))->assertCreated()->json('data.order.number');
        Order::query()->update(['reserved_until' => now()->subMinute()]);

        $this->artisan('shop:expire-orders')->assertSuccessful();
        $this->assertSame('cancelled', Order::where('number', $number)->value('status'));
        $this->assertSame(0, InventoryLevel::where('product_variant_id', $v->id)->value('reserved'));
    }

    public function test_orders_with_uploaded_proof_are_not_auto_cancelled(): void
    {
        Storage::fake('local');
        $v = $this->product([], 5);
        $data = $this->checkout($this->guestCart($v))->assertCreated()->json('data');
        $this->post("/api/v1/orders/{$data['order']['number']}/payment-proof", ['token' => $data['order_token'], 'proof' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json'])->assertCreated();
        Order::query()->update(['reserved_until' => now()->subMinute()]);
        $this->artisan('shop:expire-orders')->assertSuccessful();
        $this->assertSame('pending', Order::first()->status);
    }

    public function test_coupon_usage_is_counted_and_returned_on_cancellation(): void
    {
        Discount::create(['name' => 'Ten', 'code' => 'SAVE10', 'type' => 'percentage', 'value' => 1000, 'usage_limit' => 1]);
        $v = $this->product(['base_price' => 100000], 5);
        $token = $this->guestCart($v);
        $this->withHeaders(['X-Cart-Token' => $token])->postJson('/api/v1/cart/coupon', ['code' => 'save10'])->assertOk()->assertJsonPath('data.totals.discount_total', 10000);
        $number = $this->checkout($token)->assertCreated()->json('data.order.number');
        $this->assertSame(1, Discount::first()->used_count);

        // limit reached: next customer is refused
        $token2 = $this->guestCart($v);
        $this->withHeaders(['X-Cart-Token' => $token2])->postJson('/api/v1/cart/coupon', ['code' => 'SAVE10'])->assertStatus(422);

        $order = Order::where('number', $number)->first();
        app(OrderService::class)->cancel($order, 'test');
        $this->assertSame(0, Discount::first()->fresh()->used_count);
    }

    public function test_staff_can_create_a_manual_order(): void
    {
        $v = $this->product(['base_price' => 100000], 5);
        $staff = $this->staff(['orders.create', 'payments.verify_transfer', 'orders.view']);
        $res = $this->actingAsUser($staff)->postJson('/api/v1/admin/orders', [
            'email' => 'phone@example.com', 'items' => [['variant_id' => $v->id, 'quantity' => 2]], 'shipping_address' => $this->address(),
            'shipping_amount' => 50000, 'mark_paid' => true,
        ])->assertCreated();
        $this->assertSame('paid', $res->json('data.payment_status'));
        $this->assertSame('confirmed', $res->json('data.status'));
        $this->assertSame(250000, $res->json('data.total'));
        $this->assertSame(3, InventoryLevel::where('product_variant_id', $v->id)->value('on_hand'));
    }
}
