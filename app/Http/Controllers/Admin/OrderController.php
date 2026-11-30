<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Cart\CartService;
use App\Services\Orders\CheckoutService;
use App\Services\Orders\OrderService;
use App\Services\Orders\ShipmentService;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function __construct(private OrderService $orders, private ShipmentService $shipments, private PaymentService $payments, private CartService $carts, private CheckoutService $checkout) {}

    public function index(Request $request): JsonResponse
    {
        $q = Order::query()->with('items:id,order_id,quantity');
        foreach (['status', 'payment_status', 'fulfillment_status', 'currency'] as $f) {
            if ($v = $request->query($f)) {
                $q->where($f, $v);
            }
        }
        if ($s = trim((string) $request->query('q'))) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->where('number', 'like', $like)->orWhere('email', 'like', $like));
        }
        if ($from = $request->query('from')) {
            $q->where('placed_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $q->where('placed_at', '<=', $to.' 23:59:59');
        }
        $page = $q->latest('id')->paginate(min(100, $request->integer('per_page', 25)));
        return response()->json([
            'data' => $page->getCollection()->map(fn ($o) => $o->only(['id', 'number', 'email', 'status', 'payment_status', 'fulfillment_status', 'currency', 'total', 'placed_at']) + ['items' => $o->items->sum('quantity')]),
            'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $order->load(['items', 'events', 'payments.proofs', 'payments.bankAccount', 'shipments.items', 'refunds', 'user:id,name,email']);
        $canSeeCost = $request->user()->hasPermission('analytics.view_profit');
        $data = $order->makeVisible([])->toArray();
        if (! $canSeeCost) {
            foreach ($data['items'] as &$i) {
                unset($i['unit_cost']);
            }
        }
        return response()->json(['data' => $data]);
    }

    public function updateStatus(Request $request, Order $order): JsonResponse
    {
        $d = $request->validate(['status' => ['required', Rule::in(Order::STATUSES)], 'note' => ['nullable', 'string', 'max:500'], 'override' => ['sometimes', 'boolean']]);
        $override = (bool) ($d['override'] ?? false);
        abort_if($override && ! $request->user()->hasPermission('orders.override_transitions'), 403, 'You cannot override status rules.');
        if ($d['status'] === Order::CANCELLED) {
            abort_unless($request->user()->hasPermission('orders.cancel'), 403, 'You cannot cancel orders.');
            $order = $this->orders->cancel($order, $d['note'] ?? null, $request->user());
        } else {
            $order = $this->orders->transition($order, $d['status'], $request->user(), $d['note'] ?? null, $override);
        }
        AuditLog::record('order.status', $order, ['to' => $d['status'], 'override' => $override]);
        return response()->json(['data' => $order->only(['id', 'number', 'status', 'payment_status', 'fulfillment_status'])]);
    }

    public function note(Request $request, Order $order): JsonResponse
    {
        $d = $request->validate(['note' => ['required', 'string', 'max:2000'], 'visible_to_customer' => ['sometimes', 'boolean']]);
        $e = $this->orders->log($order, 'note', null, null, $d['note'], $request->user()->id, (bool) ($d['visible_to_customer'] ?? false));
        return response()->json(['data' => $e], 201);
    }

    public function refund(Request $request, Order $order): JsonResponse
    {
        $d = $request->validate([
            'amount' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:255'], 'restock' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array'], 'items.*.order_item_id' => ['required', 'integer'], 'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);
        $refund = $this->payments->refund($order, $d['amount'], $d['reason'] ?? null, $d['items'] ?? [], (bool) ($d['restock'] ?? false), $request->user());
        return response()->json(['data' => $refund], 201);
    }

    // ---------------------------------------------------------------- shipments

    public function createShipment(Request $request, Order $order): JsonResponse
    {
        $d = $request->validate([
            'items' => ['required', 'array', 'min:1'], 'items.*.order_item_id' => ['required', 'integer'], 'items.*.quantity' => ['required', 'integer', 'min:1'],
            'carrier' => ['nullable', 'string', 'max:80'], 'service' => ['nullable', 'string', 'max:80'], 'tracking_number' => ['nullable', 'string', 'max:100'],
            'tracking_url' => ['nullable', 'url', 'max:500'], 'estimated_delivery' => ['nullable', 'date'],
            'provider' => ['nullable', 'string', 'max:32'], 'rate_id' => ['nullable', 'string', 'max:120'], 'buy_label' => ['sometimes', 'boolean'],
        ]);
        $shipment = $this->shipments->create($order, $d, $request->user());
        return response()->json(['data' => $shipment->load('items')], 201);
    }

    public function updateShipment(Request $request, Shipment $shipment): JsonResponse
    {
        $d = $request->validate(['status' => ['required', 'string']]);
        return response()->json(['data' => $this->shipments->updateStatus($shipment, $d['status'], $request->user())]);
    }

    // ---------------------------------------------------------------- manual order (phone / WhatsApp sale)

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'email' => ['required', 'email'], 'phone' => ['nullable', 'string', 'max:32'], 'currency' => ['sometimes', 'string', 'size:3'],
            'items' => ['required', 'array', 'min:1'], 'items.*.variant_id' => ['required', 'integer'], 'items.*.quantity' => ['required', 'integer', 'min:1'],
            'shipping_address' => ['required', 'array'], 'shipping_address.first_name' => ['required', 'string'], 'shipping_address.last_name' => ['required', 'string'],
            'shipping_address.line1' => ['required', 'string'], 'shipping_address.city' => ['required', 'string'], 'shipping_address.country' => ['required', 'string', 'size:2'],
            'shipping_address.region' => ['nullable', 'string'], 'shipping_address.postal_code' => ['nullable', 'string'], 'shipping_address.phone' => ['nullable', 'string'],
            'shipping_amount' => ['sometimes', 'integer', 'min:0'], 'shipping_label' => ['nullable', 'string', 'max:80'],
            'payment_method' => ['sometimes', Rule::in(['manual', 'bank_transfer'])], 'mark_paid' => ['sometimes', 'boolean'], 'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $d['shipping_address']['country'] = strtoupper($d['shipping_address']['country']);

        $cart = Cart::create(['token' => 'staff_'.Str::random(32), 'currency' => strtoupper($d['currency'] ?? config('shop.base_currency')), 'email' => strtolower($d['email']), 'last_activity_at' => now()]);
        foreach ($d['items'] as $row) {
            $this->carts->add($cart, $row['variant_id'], $row['quantity']);
        }
        $result = $this->checkout->place($cart, [
            'email' => $d['email'], 'phone' => $d['phone'] ?? null, 'shipping_address' => $d['shipping_address'],
            'payment_method' => $d['payment_method'] ?? 'manual', 'note' => $d['note'] ?? null, 'source' => 'staff',
        ], null, ['staff' => true, 'manual_shipping' => ['amount' => $d['shipping_amount'] ?? 0, 'label' => $d['shipping_label'] ?? 'Shipping']]);

        $order = $result['order'];
        if (! empty($d['mark_paid'])) {
            abort_unless($request->user()->hasPermission('payments.verify_transfer'), 403, 'You cannot mark payments as received.');
            $order = $this->payments->approveTransfer($result['payment'], $request->user());
        }
        AuditLog::record('order.created_manually', $order, ['number' => $order->number]);
        return response()->json(['data' => $order->fresh(['items', 'payments'])], 201);
    }
}
