<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Payment;
use App\Models\PaymentProof;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use BuildsShop, RefreshDatabase;

    private int $verifyAmount = 350000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.paystack.secret' => 'sk_test_secret']);
        $this->seedShop();
        $this->bankAccount();
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/transaction/initialize')) {
                return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc']]);
            }
            if (str_contains($request->url(), '/transaction/verify/')) {
                $ref = basename(parse_url($request->url(), PHP_URL_PATH));

                return Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => $this->verifyAmount, 'currency' => 'NGN', 'reference' => $ref]]);
            }
            if (str_contains($request->url(), '/refund')) {
                return Http::response(['status' => true, 'data' => ['id' => 777]]);
            }

            return Http::response([], 404);
        });
    }

    private function paystackOrder(int $qty = 2): array
    {
        $v = $this->product(['base_price' => 100000], 10);
        $res = $this->checkout($this->guestCart($v, $qty), 'paystack')->assertCreated();

        return [$v, $res->json('data')];
    }

    private function webhook(string $reference, ?string $secret = 'sk_test_secret', string $event = 'charge.success', int $id = 555)
    {
        $raw = json_encode(['event' => $event, 'data' => ['id' => $id, 'reference' => $reference, 'amount' => 350000, 'currency' => 'NGN', 'status' => 'success']]);
        $sig = $secret ? hash_hmac('sha512', $raw, $secret) : '';

        return $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], ['HTTP_X_PAYSTACK_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $raw);
    }

    public function test_paystack_checkout_returns_authorization_url_and_order_stays_unpaid(): void
    {
        [$v, $data] = $this->paystackOrder();
        $this->assertSame('https://checkout.paystack.com/abc', $data['payment']['authorization_url']);
        $this->assertSame('unpaid', $data['order']['payment_status']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/transaction/initialize') && $r['amount'] === 350000 && $r['currency'] === 'NGN');
    }

    public function test_verified_webhook_marks_order_paid_and_commits_stock(): void
    {
        [$v, $data] = $this->paystackOrder();
        $this->webhook($data['payment']['reference'])->assertOk();

        $order = Order::first();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('confirmed', $order->status);
        $this->assertNotNull($order->paid_at);
        $level = InventoryLevel::where('product_variant_id', $v->id)->first();
        $this->assertSame(8, $level->on_hand);
        $this->assertSame(0, $level->reserved);
        $this->assertSame('paid', Payment::first()->status);
        $this->assertDatabaseHas('inventory_movements', ['product_variant_id' => $v->id, 'type' => 'sale', 'quantity' => -2]);
    }

    public function test_forged_or_unsigned_webhook_is_rejected_and_changes_nothing(): void
    {
        [, $data] = $this->paystackOrder();
        $this->webhook($data['payment']['reference'], 'wrong-secret')->assertStatus(401);
        $this->webhook($data['payment']['reference'], null)->assertStatus(401);
        $this->assertSame('unpaid', Order::first()->payment_status);
        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_replayed_webhook_is_idempotent(): void
    {
        [$v, $data] = $this->paystackOrder();
        $this->webhook($data['payment']['reference'])->assertOk();
        $this->webhook($data['payment']['reference'])->assertOk();
        $this->webhook($data['payment']['reference'])->assertOk();

        $this->assertSame(1, WebhookEvent::count());
        $this->assertSame(8, InventoryLevel::where('product_variant_id', $v->id)->value('on_hand'));   // decremented once
        $this->assertSame(350000, Order::first()->amount_paid);
        $this->assertSame(1, OrderEvent::where('type', 'payment')->count());
    }

    public function test_amount_mismatch_is_not_marked_paid(): void
    {
        [, $data] = $this->paystackOrder();
        $this->verifyAmount = 1000;   // provider says only 10.00 was paid
        $this->webhook($data['payment']['reference'])->assertOk();
        $this->assertNotSame('paid', Order::first()->payment_status);
        $this->assertSame('pending_verification', Payment::first()->status);
    }

    public function test_redirect_callback_alone_never_marks_paid(): void
    {
        [, $data] = $this->paystackOrder();
        $this->getJson("/api/v1/orders/{$data['order']['number']}?token={$data['order_token']}&status=success&trxref=x")->assertOk()->assertJsonPath('data.payment_status', 'unpaid');
    }

    public function test_reconcile_command_settles_missed_webhooks(): void
    {
        [, $data] = $this->paystackOrder();
        Payment::query()->update(['created_at' => now()->subHour()]);
        $this->artisan('shop:reconcile-payments')->assertSuccessful();
        $this->assertSame('paid', Order::first()->payment_status);
    }

    // ------------------------------------------------------------ bank transfer

    private function transferOrder(int $qty = 2): array
    {
        $v = $this->product(['base_price' => 100000], 10);
        $data = $this->checkout($this->guestCart($v, $qty))->assertCreated()->json('data');

        return [$v, $data];
    }

    public function test_transfer_stays_pending_until_an_authorised_admin_approves(): void
    {
        Storage::fake('local');
        [$v, $data] = $this->transferOrder();
        $number = $data['order']['number'];

        $this->post("/api/v1/orders/$number/payment-proof", ['token' => $data['order_token'], 'proof' => UploadedFile::fake()->image('p.jpg'), 'sender_name' => 'Jane', 'amount' => '3500.00'], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame('pending', Order::first()->status);

        $payment = Payment::first();
        $this->actingAsUser($this->customer())->postJson("/api/v1/admin/payments/{$payment->id}/approve")->assertStatus(403);
        $viewer = $this->staff(['payments.view'], 'viewer@example.com');
        $this->actingAsUser($viewer)->postJson("/api/v1/admin/payments/{$payment->id}/approve")->assertStatus(403);

        $admin = $this->staff(['payments.verify_transfer']);
        $this->actingAsUser($admin)->getJson('/api/v1/admin/payments/pending-transfers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.proofs.0.sender_name', 'Jane');
        $this->postJson("/api/v1/admin/payments/{$payment->id}/approve")->assertOk();

        $order = Order::first();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('confirmed', $order->status);
        $this->assertSame(8, InventoryLevel::where('product_variant_id', $v->id)->value('on_hand'));
        $this->assertSame($admin->id, Payment::first()->verified_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.transfer_approved', 'actor_id' => $admin->id]);
        $this->postJson("/api/v1/admin/payments/{$payment->id}/approve")->assertStatus(422);   // cannot approve twice
    }

    public function test_rejected_transfer_returns_to_unpaid_and_customer_can_resubmit(): void
    {
        Storage::fake('local');
        [, $data] = $this->transferOrder();
        $payment = Payment::first();
        $admin = $this->staff(['payments.verify_transfer']);
        $this->actingAsUser($admin)->postJson("/api/v1/admin/payments/{$payment->id}/reject", ['reason' => 'Amount does not match'])->assertOk();
        $this->assertSame('unpaid', Order::first()->payment_status);
        $this->assertSame('rejected', $payment->fresh()->status);

        $this->app['auth']->forgetGuards();
        $this->post("/api/v1/orders/{$data['order']['number']}/payment-proof", ['token' => $data['order_token'], 'proof' => UploadedFile::fake()->image('p2.jpg')], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame('pending_verification', $payment->fresh()->status);
    }

    public function test_partial_transfer_keeps_order_pending_with_balance_due(): void
    {
        [$v, $data] = $this->transferOrder();
        $payment = Payment::first();
        $admin = $this->staff(['payments.verify_transfer']);
        $this->actingAsUser($admin)->postJson("/api/v1/admin/payments/{$payment->id}/approve", ['received_amount' => 100000])->assertOk();
        $order = Order::first();
        $this->assertSame('partially_paid', $order->payment_status);
        $this->assertSame('pending', $order->status);
        $this->assertSame(250000, $order->balanceDue());
        $this->assertSame(10, InventoryLevel::where('product_variant_id', $v->id)->value('on_hand'));   // stock not committed yet
    }

    public function test_proof_files_are_only_served_to_authorised_staff(): void
    {
        Storage::fake('local');
        [, $data] = $this->transferOrder();
        $this->post("/api/v1/orders/{$data['order']['number']}/payment-proof", ['token' => $data['order_token'], 'proof' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json'])->assertCreated();
        $proof = PaymentProof::first();

        $this->getJson("/api/v1/admin/payment-proofs/{$proof->id}")->assertStatus(401);
        $this->actingAsUser($this->customer())->getJson("/api/v1/admin/payment-proofs/{$proof->id}")->assertStatus(403);
        $this->actingAsUser($this->staff(['payments.verify_transfer']))->get("/api/v1/admin/payment-proofs/{$proof->id}")->assertOk();
    }

    public function test_proof_upload_rejects_non_image_non_pdf(): void
    {
        [, $data] = $this->transferOrder();
        $bad = UploadedFile::fake()->createWithContent('evil.php', '<?php echo 1;');
        $this->post("/api/v1/orders/{$data['order']['number']}/payment-proof", ['token' => $data['order_token'], 'proof' => $bad], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_admin_can_manage_the_dedicated_account_number(): void
    {
        $admin = $this->staff(['payments.manage_bank_accounts']);
        $this->actingAsUser($admin)->postJson('/api/v1/admin/bank-accounts', ['bank_name' => 'GTBank', 'account_name' => 'My Shop', 'account_number' => '0987654321', 'currency' => 'ngn'])->assertCreated();
        $this->assertDatabaseMissing('bank_accounts', ['account_number' => '0987654321']);   // stored encrypted
        $this->assertSame('0987654321', BankAccount::where('bank_name', 'GTBank')->first()->account_number);
        $this->postJson('/api/v1/admin/bank-accounts', ['bank_name' => 'X', 'account_name' => 'Y', 'account_number' => '12; DROP TABLE', 'currency' => 'NGN'])->assertStatus(422);
    }

    public function test_full_refund_via_paystack_restocks_and_marks_order_refunded(): void
    {
        [$v, $data] = $this->paystackOrder();
        $this->webhook($data['payment']['reference'])->assertOk();
        $order = Order::first();
        $admin = $this->staff(['orders.refund', 'orders.view']);
        $items = $order->items->map(fn ($i) => ['order_item_id' => $i->id, 'quantity' => $i->quantity])->all();

        $this->actingAsUser($admin)->postJson("/api/v1/admin/orders/{$order->id}/refund", ['amount' => 350000, 'restock' => true, 'items' => $items, 'reason' => 'Changed mind'])->assertCreated();
        $order->refresh();
        $this->assertSame('refunded', $order->payment_status);
        $this->assertSame('refunded', $order->status);
        $this->assertSame(10, InventoryLevel::where('product_variant_id', $v->id)->value('on_hand'));
        $this->postJson("/api/v1/admin/orders/{$order->id}/refund", ['amount' => 1])->assertStatus(422);   // nothing left to refund
    }
}
