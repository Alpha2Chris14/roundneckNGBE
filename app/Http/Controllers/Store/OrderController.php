<?php

namespace App\Http\Controllers\Store;

use App\Events\PaymentNeedsAttention;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Concerns\ResolvesOrders;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Catalog\PricingService;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\OrderService;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    use ResolvesOrders;

    public function __construct(private OrderPresenter $presenter, private OrderService $orders, private PaymentService $payments, private PricingService $pricing) {}

    public function index(Request $request): JsonResponse
    {
        $page = Order::where('user_id', $request->user()->id)->latest('id')->with('items')->paginate(15);
        return response()->json([
            'data' => $page->getCollection()->map(fn ($o) => [
                'number' => $o->number, 'status' => $o->status, 'payment_status' => $o->payment_status, 'total' => $o->total, 'currency' => $o->currency,
                'placed_at' => $o->placed_at, 'item_count' => $o->items->sum('quantity'),
            ]),
            'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function show(Request $request, string $number): JsonResponse
    {
        return response()->json(['data' => $this->presenter->forCustomer($this->resolveOrder($request, $number))]);
    }

    /** Guest tracking: order number + email, or order number + secret token from the email link. */
    public function track(Request $request): JsonResponse
    {
        $request->validate(['number' => ['required', 'string', 'max:40'], 'email' => ['required_without:token', 'nullable', 'email'], 'token' => ['required_without:email', 'nullable', 'string']]);
        $order = Order::where('number', $request->input('number'))->first();
        $ok = $order && (
            ($request->filled('token') && hash_equals((string) $order->getRawOriginal('public_token'), (string) $request->input('token')))
            || ($request->filled('email') && hash_equals(strtolower($order->email), strtolower((string) $request->input('email'))))
        );
        abort_unless($ok, 404, 'We could not find an order with those details.');
        return response()->json(['data' => $this->presenter->forCustomer($order)]);
    }

    public function uploadProof(Request $request, string $number): JsonResponse
    {
        $order = $this->resolveOrder($request, $number);
        $data = $request->validate([
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'], 'sender_name' => ['nullable', 'string', 'max:120'],
            'amount' => ['nullable', 'numeric', 'min:0'], 'paid_on' => ['nullable', 'date', 'before_or_equal:today'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $payment = $order->payments()->where('method_code', 'bank_transfer')->whereIn('status', ['pending_verification', 'rejected'])->latest('id')->first();
        if (! $payment) {
            throw new BusinessRuleException('This order has no bank transfer waiting for proof.');
        }
        $dec = $this->pricing->decimals($order->currency);
        $this->payments->attachProof($payment, $request->file('proof'), [
            'sender_name' => $data['sender_name'] ?? null, 'paid_on' => $data['paid_on'] ?? null, 'note' => $data['note'] ?? null,
            'amount' => isset($data['amount']) ? (int) round($data['amount'] * 10 ** $dec) : null,
        ]);
        return response()->json(['message' => 'Proof received. We will confirm your payment shortly.'], 201);
    }

    /** Retry a failed payment, switch method, or pay the remaining balance. */
    public function pay(Request $request, string $number): JsonResponse
    {
        $order = $this->resolveOrder($request, $number);
        $d = $request->validate(['payment_method' => ['required', 'string', 'max:32']]);
        if (in_array($order->status, [Order::CANCELLED, Order::REFUNDED], true) || $order->payment_status === Order::PAID) {
            throw new BusinessRuleException('This order can no longer be paid.');
        }
        $method = PaymentMethod::where('is_active', true)->where('code', $d['payment_method'])->first();
        if (! $method || ! $method->supports($order->currency, $order->shipping_address['country'] ?? null, $order->balanceDue())) {
            throw new BusinessRuleException('That payment method is not available.', 422, 'payment_method_unavailable');
        }
        $order->update(['reserved_until' => $method->code === 'bank_transfer' ? now()->addHours(config('shop.reservation_hours_transfer')) : now()->addMinutes(config('shop.reservation_minutes_online'))]);
        $payment = $this->payments->create($order, $method);
        $data = $this->payments->initialize($payment, $order);
        return response()->json(['data' => $data + ['payment_id' => $payment->id]], 201);
    }

    public function cancel(Request $request, string $number): JsonResponse
    {
        $order = $this->resolveOrder($request, $number);
        $d = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $cancellable = $order->status === Order::PENDING || ($order->status === Order::CONFIRMED && $order->fulfillment_status === Order::UNFULFILLED);
        if (! $cancellable) {
            throw new BusinessRuleException('This order can no longer be cancelled online. Please contact support.');
        }
        $wasPaid = $order->payment_status === Order::PAID;
        $order = $this->orders->cancel($order, $d['reason'] ?? 'Cancelled by customer', $request->user('sanctum'));
        if ($wasPaid) {
            $payment = $order->payments()->where('status', 'paid')->latest('id')->first();
            event(new PaymentNeedsAttention($order, $payment, 'cancelled_by_customer_refund_due'));
        }
        return response()->json(['data' => $this->presenter->forCustomer($order->fresh())]);
    }

    /** "Create an account" after a guest checkout. Past orders attach once the email is verified. */
    public function createAccount(Request $request, string $number): JsonResponse
    {
        $order = $this->resolveOrder($request, $number);
        $d = $request->validate(['password' => ['required', 'confirmed', Password::defaults()], 'name' => ['nullable', 'string', 'max:120']]);
        if (User::where('email', strtolower($order->email))->exists()) {
            throw ValidationException::withMessages(['email' => ['An account with this email already exists. Please sign in.']]);
        }
        $name = $d['name'] ?? trim(($order->shipping_address['first_name'] ?? '').' '.($order->shipping_address['last_name'] ?? '')) ?: 'Customer';
        $user = User::create(['name' => $name, 'email' => strtolower($order->email), 'password' => $d['password'], 'phone' => $order->phone]);
        $user->sendEmailVerificationNotification();
        return response()->json([
            'message' => 'Account created. Verify your email to see your past orders in your account.',
            'token' => $user->createToken('web', ['*'], now()->addDays(30))->plainTextToken,
        ], 201);
    }

    /** Printable invoice (HTML; "print to PDF" in the browser). */
    public function invoice(Request $request, string $number)
    {
        $o = $this->resolveOrder($request, $number)->load('items');
        $dec = $this->pricing->decimals($o->currency);
        $m = fn (int $v) => e($o->currency.' '.number_format($v / 10 ** $dec, $dec));
        $rows = $o->items->map(fn ($i) => '<tr><td>'.e($i->name).($i->variant_title && $i->variant_title !== 'Default' ? ' - '.e($i->variant_title) : '').'<br><small>'.e($i->sku).'</small></td><td>'.$i->quantity.'</td><td>'.$m($i->unit_price).'</td><td>'.$m($i->total).'</td></tr>')->implode('');
        $a = $o->shipping_address;
        $html = '<!doctype html><meta charset="utf-8"><title>Invoice '.e($o->number).'</title><style>body{font-family:Arial,sans-serif;max-width:720px;margin:32px auto;color:#222}table{width:100%;border-collapse:collapse}td,th{padding:8px;border-bottom:1px solid #ddd;text-align:left}.r{text-align:right}</style>'
            .'<h1>'.e(config('shop.name')).'</h1><h2>Invoice '.e($o->number).'</h2><p>Date: '.e($o->placed_at?->toDateString()).'<br>Status: '.e($o->payment_status).'</p>'
            .'<p><strong>Ship to</strong><br>'.e(($a['first_name'] ?? '').' '.($a['last_name'] ?? '')).'<br>'.e($a['line1'] ?? '').'<br>'.e(($a['city'] ?? '').' '.($a['postal_code'] ?? '')).'<br>'.e($a['country'] ?? '').'</p>'
            .'<table><tr><th>Item</th><th>Qty</th><th>Price</th><th>Total</th></tr>'.$rows.'</table>'
            .'<p class="r">Subtotal: '.$m($o->subtotal).'<br>Discount: -'.$m($o->discount_total).'<br>Shipping: '.$m($o->shipping_total).'<br>Tax: '.$m($o->tax_total).'<br><strong>Total: '.$m($o->total).'</strong></p>';
        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'"]);
    }
}
