<?php

namespace App\Services\Orders;

use App\Events\OrderPlaced;
use App\Exceptions\BusinessRuleException;
use App\Models\BankAccount;
use App\Models\Cart;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\Catalog\InventoryService;
use App\Services\Discounts\DiscountService;
use App\Services\Payments\PaymentManager;
use App\Services\Payments\PaymentService;
use App\Services\Shipping\ShipmentRequest;
use App\Services\Shipping\ShippingManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CheckoutService
{
    public function __construct(
        private CartService $carts,
        private InventoryService $inventory,
        private DiscountService $discounts,
        private ShippingManager $shipping,
        private PaymentManager $paymentManager,
        private PaymentService $payments,
        private OrderService $orders,
    ) {}

    public function shipmentRequest(array $summary, array $address): ShipmentRequest
    {
        $items = [];
        foreach ($summary['lines'] as $l) {
            if (! $l['product']->requires_shipping) {
                continue;
            }
            $items[] = [
                'weight_grams' => $l['variant']->weight_grams ?? $l['product']->weight_grams ?? 0,
                'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'product_id' => $l['product']->id,
                'length_mm' => $l['product']->length_mm, 'width_mm' => $l['product']->width_mm, 'height_mm' => $l['product']->height_mm,
            ];
        }
        return new ShipmentRequest($items, config('shop.shipping.origin'), $address, $summary['currency'], $summary['totals']['subtotal']);
    }

    /** Shipping options for the current cart + destination. */
    public function quoteShipping(Cart $cart, array $address, ?User $user = null): array
    {
        $summary = $this->carts->summary($cart, $address, 0, $user);
        if (! $summary['needs_shipping']) {
            return [];
        }
        return array_map(fn ($r) => $r->toArray(), $this->shipping->rates($this->shipmentRequest($summary, $address)));
    }

    /**
     * Turn a cart into an order. Everything is recomputed server-side.
     * @param array $data email, phone?, shipping_address, billing_address?, shipping_rate_id?, payment_method, note?, source?, session_id?
     * @return array{order: Order, payment: \App\Models\Payment, payment_data: array}
     */
    public function place(Cart $cart, array $data, ?User $user = null, array $options = []): array
    {
        $staff = (bool) ($options['staff'] ?? false);   // staff-created order: manual shipping, offline methods allowed
        $address = $data['shipping_address'];
        $email = strtolower($user?->email ?? $data['email']);
        $cart->update(['email' => $email]);

        $method = PaymentMethod::where('code', $data['payment_method'])->when(! $staff, fn ($q) => $q->where('is_active', true))->first();
        if (! $method || ! config("shop.payment_gateways.{$method->code}")) {
            throw new BusinessRuleException('That payment method is not available.', 422, 'payment_method_unavailable');
        }

        // First pass without shipping, to know whether shipping is needed and the subtotal.
        $summary = $this->carts->summary($cart, $address, 0, $user);
        if (! $summary['lines']) {
            throw new BusinessRuleException('Your cart is empty.', 422, 'empty_cart');
        }
        foreach ($summary['warnings'] as $w) {
            if ($w['type'] === 'stock') {
                throw new BusinessRuleException($w['message'], 422, 'insufficient_stock');
            }
        }

        $rate = null;
        $shippingAmount = 0;
        if ($summary['needs_shipping']) {
            if ($staff && isset($options['manual_shipping'])) {
                $rate = new \App\Services\Shipping\ShippingRate('manual', $options['manual_shipping']['label'] ?? 'Shipping', null, (int) $options['manual_shipping']['amount'], $cart->currency);
            } else {
                if (empty($data['shipping_rate_id'])) {
                    throw new BusinessRuleException('Choose a shipping method.', 422, 'shipping_required');
                }
                $rate = $this->shipping->find($data['shipping_rate_id'], $this->shipmentRequest($summary, $address));
                if (! $rate) {
                    throw new BusinessRuleException('That shipping option is not available for your address.', 422, 'shipping_unavailable');
                }
            }
            $shippingAmount = $rate->price;
        }

        $summary = $this->carts->summary($cart, $address, $shippingAmount, $user);
        $totals = $summary['totals'];

        if (! $staff && ! $method->supports($cart->currency, $address['country'] ?? null, $totals['total'])) {
            throw new BusinessRuleException('That payment method cannot be used for this order amount or country.', 422, 'payment_method_unavailable');
        }
        if ($method->code === 'bank_transfer' && ! BankAccount::where('is_active', true)->where('currency', $cart->currency)->exists()) {
            throw new BusinessRuleException('Bank transfer is not available for this currency right now.');
        }
        if ($summary['discount']['code_error'] && $cart->discount_code) {
            throw new BusinessRuleException($summary['discount']['code_error'], 422, 'discount_invalid');
        }

        $offline = in_array($method->code, PaymentService::OFFLINE, true);
        $reservedUntil = $offline
            ? now()->addHours(config('shop.reservation_hours_transfer'))
            : now()->addMinutes(config('shop.reservation_minutes_online'));

        // ---- atomic: order + items + stock reservation + discount usage + payment row
        [$order, $payment] = DB::transaction(function () use ($cart, $data, $user, $email, $address, $summary, $totals, $rate, $method, $reservedUntil) {
            $order = Order::create([
                'number' => $this->newNumber(),
                'public_token' => Str::random(40),
                'user_id' => $user?->id,
                'email' => $email,
                'phone' => $data['phone'] ?? $address['phone'] ?? null,
                'status' => Order::PENDING,
                'payment_status' => Order::UNPAID,
                'fulfillment_status' => Order::UNFULFILLED,
                'currency' => $cart->currency,
                'subtotal' => $totals['subtotal'],
                'discount_total' => $totals['discount_total'],
                'shipping_total' => $totals['shipping_total'],
                'tax_total' => $totals['tax_total'],
                'total' => $totals['total'],
                'shipping_address' => $address,
                'billing_address' => $data['billing_address'] ?? $address,
                'shipping_method' => $rate?->toArray(),
                'discount_snapshot' => $summary['discount']['applied'] ?: null,
                'customer_note' => $data['note'] ?? $cart->note,
                'payment_method_code' => $method->code,
                'source' => $data['source'] ?? null,
                'session_id' => $data['session_id'] ?? null,
                'reserved_until' => $reservedUntil,
                'placed_at' => now(),
            ]);

            foreach ($summary['lines'] as $l) {
                $v = $l['variant'];
                $line = $totals['lines'][$l['index']];
                $order->items()->create([
                    'product_variant_id' => $v->id,
                    'product_id' => $l['product']->id,
                    'name' => $l['product']->name,
                    'variant_title' => $v->title,
                    'sku' => $v->sku,
                    'options' => $v->optionValues->mapWithKeys(fn ($ov) => [$ov->option->name => $ov->value])->all(),
                    'image_url' => $v->images->first()?->url ?? $l['product']->images->first()?->url,
                    'unit_price' => $l['unit_price'],
                    'unit_cost' => $v->cost_price ?? $l['product']->cost_price,
                    'quantity' => $l['quantity'],
                    'discount_total' => $line['discount'],
                    'tax_total' => $line['tax'],
                    'total' => $line['total'],
                ]);
                $this->inventory->reserve($v, $l['quantity']);   // throws if someone else just bought the last one
            }

            $this->discounts->redeem($summary['discount']['applied'], $order, $user?->id, $email);
            $cart->update(['converted_order_id' => $order->id]);
            $this->orders->log($order, 'status', null, Order::PENDING, 'Order placed', $user?->id, true);

            $payment = $this->payments->create($order, $method);
            return [$order, $payment];
        });

        // ---- outside the transaction: external call
        try {
            $paymentData = $this->payments->initialize($payment, $order);
        } catch (\Throwable $e) {
            $this->orders->cancel($order, 'Payment could not be started', null, true);
            throw $e instanceof BusinessRuleException ? $e : new BusinessRuleException('We could not start the payment. Please try again.', 502, 'payment_init_failed');
        }

        event(new OrderPlaced($order));

        return ['order' => $order->fresh(['items']), 'payment' => $payment->fresh(), 'payment_data' => $paymentData];
    }

    private function newNumber(): string
    {
        do {
            $n = 'SO-'.date('ymd').'-'.strtoupper(Str::random(5));
        } while (Order::where('number', $n)->exists());
        return $n;
    }
}
