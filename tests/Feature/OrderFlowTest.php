<?php

namespace Tests\Feature;

use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class OrderFlowTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
        $this->bankAccount();
    }

    /** @return array{0:\App\Models\ProductVariant,1:Order,2:array} */
    private function placed(int $qty = 2, bool $pay = false): array
    {
        $v = $this->product(['base_price' => 100000], 10);
        $data = $this->checkout($this->guestCart($v, $qty))->assertCreated()->json('data');
        $order = Order::where('number', $data['order']['number'])->first();
        if ($pay) {
            $admin = $this->staff(['payments.verify_transfer'], 'payer'.uniqid().'@example.com');
            app(PaymentService::class)->approveTransfer(Payment::where('order_id', $order->id)->first(), $admin);
            $order->refresh();
        }
        return [$v, $order, $data];
    }

    public function test_invalid_transitions_are_refused_by_the_state_machine(): void
    {
        [, $order] = $this->placed();
        $this->actingAsUser($this->staff(['orders.update_status']));
        $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'shipped'])->assertStatus(422)->assertJsonPath('code', 'invalid_transition');
        $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'delivered'])->assertStatus(422);
        $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertStatus(422)->assertJsonPath('code', 'unpaid');
        $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'nonsense'])->assertStatus(422);
    }

    public function test_override_needs_its_own_permission(): void
    {
        [, $order] = $this->placed();
        $this->actingAsUser($this->staff(['orders.update_status']))->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'confirmed', 'override' => true])->assertStatus(403);
        $this->actingAsUser($this->staff(['orders.update_status', 'orders.override_transitions'], 'ov@example.com'))->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'confirmed', 'override' => true, 'note' => 'cash in hand'])->assertOk();
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_cancelled_orders_are_final(): void
    {
        [, $order] = $this->placed();
        $admin = $this->staff(['orders.update_status', 'orders.cancel', 'orders.override_transitions']);
        $this->actingAsUser($admin)->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'cancelled', 'note' => 'fraud'])->assertOk();
        $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'pending', 'override' => true])->assertStatus(422);
    }

    public function test_cancelling_requires_the_cancel_permission(): void
    {
        [, $order] = $this->placed();
        $this->actingAsUser($this->staff(['orders.update_status']))->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'cancelled'])->assertStatus(403);
    }

    public function test_cancelling_an_unpaid_order_releases_the_reservation(): void
    {
        [$v, $order] = $this->placed(3);
        $this->assertSame(3, InventoryLevel::where('product_variant_id', $v->id)->value('reserved'));
        $this->actingAsUser($this->staff(['orders.cancel', 'orders.update_status']))->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'cancelled'])->assertOk();
        $level = InventoryLevel::where('product_variant_id', $v->id)->first();
        $this->assertSame(0, $level->reserved);
        $this->assertSame(10, $level->on_hand);
    }

    public function test_cancelling_a_paid_order_puts_stock_back(): void
    {
        [$v, $order] = $this->placed(3, true);
        $this->assertSame(7, InventoryLevel::where('product_variant_id', $v->id)->value('on_hand'));
        $this->actingAsUser($this->staff(['orders.cancel', 'orders.update_status'], 'c@example.com'))->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertSame(10, InventoryLevel::where('product_variant_id', $v->id)->value('on_hand'));
    }

    public function test_partial_shipments_then_delivery(): void
    {
        [, $order] = $this->placed(2, true);
        $item = $order->items()->first();
        $admin = $this->staff(['shipping.fulfill', 'orders.view'], 'ship@example.com');
        $this->actingAsUser($admin);

        $a = $this->postJson("/api/v1/admin/orders/{$order->id}/shipments", ['items' => [['order_item_id' => $item->id, 'quantity' => 1]], 'carrier' => 'DHL', 'tracking_number' => 'TRK1'])->assertCreated()->json('data');
        $order->refresh();
        $this->assertSame('shipped', $order->status);
        $this->assertSame('partially_fulfilled', $order->fulfillment_status);

        $this->postJson("/api/v1/admin/orders/{$order->id}/shipments", ['items' => [['order_item_id' => $item->id, 'quantity' => 2]]])->assertStatus(422);   // only 1 left
        $b = $this->postJson("/api/v1/admin/orders/{$order->id}/shipments", ['items' => [['order_item_id' => $item->id, 'quantity' => 1]], 'carrier' => 'DHL', 'tracking_number' => 'TRK2'])->assertCreated()->json('data');
        $this->assertSame('fulfilled', $order->fresh()->fulfillment_status);

        $this->patchJson("/api/v1/admin/shipments/{$a['id']}", ['status' => 'delivered'])->assertOk();
        $this->assertSame('shipped', $order->fresh()->status);   // one shipment still on its way
        $this->patchJson("/api/v1/admin/shipments/{$b['id']}", ['status' => 'delivered'])->assertOk();
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->delivered_at);
    }

    public function test_unpaid_orders_cannot_be_shipped(): void
    {
        [, $order] = $this->placed();
        $item = $order->items()->first();
        $this->actingAsUser($this->staff(['shipping.fulfill']))->postJson("/api/v1/admin/orders/{$order->id}/shipments", ['items' => [['order_item_id' => $item->id, 'quantity' => 1]]])->assertStatus(422)->assertJsonPath('code', 'unpaid');
    }

    public function test_items_from_another_order_cannot_be_shipped(): void
    {
        [, $order] = $this->placed(1, true);
        [, $other] = $this->placed(1, true);
        $foreign = $other->items()->first();
        $this->actingAsUser($this->staff(['shipping.fulfill'], 'sf@example.com'))->postJson("/api/v1/admin/orders/{$order->id}/shipments", ['items' => [['order_item_id' => $foreign->id, 'quantity' => 1]]])->assertStatus(422);
    }

    public function test_customer_can_cancel_pending_but_not_shipped_orders(): void
    {
        [, $order, $data] = $this->placed();
        $this->postJson("/api/v1/orders/{$order->number}/cancel", ['token' => $data['order_token']])->assertOk()->assertJsonPath('data.status', 'cancelled');

        [, $paid, $d2] = $this->placed(1, true);
        $paid->update(['status' => 'shipped']);
        $this->postJson("/api/v1/orders/{$paid->number}/cancel", ['token' => $d2['order_token']])->assertStatus(422);
    }

    public function test_internal_notes_never_reach_the_customer(): void
    {
        [, $order, $data] = $this->placed();
        $this->actingAsUser($this->staff(['orders.note', 'orders.view']))->postJson("/api/v1/admin/orders/{$order->id}/notes", ['note' => 'customer is rude, double-check address'])->assertCreated();
        $this->postJson("/api/v1/admin/orders/{$order->id}/notes", ['note' => 'Packed with care', 'visible_to_customer' => true])->assertCreated();
        $this->app['auth']->forgetGuards();
        $timeline = collect($this->getJson("/api/v1/orders/{$order->number}?token={$data['order_token']}")->assertOk()->json('data.timeline'))->pluck('note')->all();
        $this->assertContains('Packed with care', $timeline);
        $this->assertNotContains('customer is rude, double-check address', $timeline);
    }

    public function test_delivered_orders_complete_after_the_return_window(): void
    {
        [, $order] = $this->placed(1, true);
        $order->update(['status' => 'delivered', 'delivered_at' => now()->subDays(30)]);
        $this->artisan('shop:complete-orders')->assertSuccessful();
        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_late_payment_on_a_cancelled_order_is_flagged_not_fulfilled(): void
    {
        [$v, $order] = $this->placed(2);
        app(\App\Services\Orders\OrderService::class)->cancel($order, 'expired');
        $payment = Payment::first();
        $payment->update(['status' => 'pending_verification']);
        app(\App\Services\Orders\OrderService::class)->markPaid($order->fresh(), $payment, null, null);

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame(10, InventoryLevel::where('product_variant_id', $v->id)->value('on_hand'));   // stock untouched
        $this->assertDatabaseHas('order_events', ['order_id' => $order->id, 'type' => 'system']);
    }
}
