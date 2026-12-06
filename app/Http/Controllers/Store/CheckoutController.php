<?php

namespace App\Http\Controllers\Store;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Services\Cart\CartService;
use App\Services\Orders\CheckoutService;
use App\Services\Orders\OrderPresenter;
use App\Services\Payments\PaymentManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    public function __construct(private CartService $carts, private CheckoutService $checkout, private PaymentManager $payments, private OrderPresenter $presenter) {}

    private function addressRules(string $prefix): array
    {
        return [
            "$prefix.first_name" => ['required', 'string', 'max:80'], "$prefix.last_name" => ['required', 'string', 'max:80'],
            "$prefix.phone" => ['nullable', 'string', 'max:32'], "$prefix.line1" => ['required', 'string', 'max:190'],
            "$prefix.line2" => ['nullable', 'string', 'max:190'], "$prefix.city" => ['required', 'string', 'max:100'],
            "$prefix.region" => ['nullable', 'string', 'max:100'], "$prefix.postal_code" => ['nullable', 'string', 'max:20'],
            "$prefix.country" => ['required', 'string', 'size:2'],
            "$prefix.latitude" => ['nullable', 'numeric', 'between:-90,90', "required_with:$prefix.longitude"],
            "$prefix.longitude" => ['nullable', 'numeric', 'between:-180,180', "required_with:$prefix.latitude"],
        ];
    }

    public function shippingRates(Request $request): JsonResponse
    {
        $request->validate($this->addressRules('shipping_address'));
        $cart = $this->carts->current($request);
        $address = $request->input('shipping_address');
        $address['country'] = strtoupper($address['country']);

        return response()->json(['data' => $this->checkout->quoteShipping($cart, $address, $request->user('sanctum'))]);
    }

    public function paymentMethods(Request $request): JsonResponse
    {
        $request->validate(['country' => ['nullable', 'string', 'size:2']]);
        $cart = $this->carts->current($request);
        $summary = $this->carts->summary($cart, ['country' => strtoupper((string) $request->query('country'))], 0, $request->user('sanctum'));
        $methods = $this->payments->availableFor($cart->currency, strtoupper((string) $request->query('country')) ?: null, $summary['totals']['total']);

        return response()->json(['data' => $methods->map(fn ($m) => ['code' => $m->code, 'name' => $m->display_name, 'instructions' => $m->instructions])]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        $data = $request->validate([
            'email' => [$user ? 'nullable' : 'required', 'email:rfc', 'max:190'], 'phone' => ['nullable', 'string', 'max:32'],
            'shipping_rate_id' => ['nullable', 'string', 'max:120'], 'payment_method' => ['required', 'string', 'max:32'],
            'note' => ['nullable', 'string', 'max:1000'], 'billing_address' => ['nullable', 'array'],
        ] + $this->addressRules('shipping_address'));
        $data['shipping_address']['country'] = strtoupper($data['shipping_address']['country']);
        $data['session_id'] = $request->header('X-Session-Id');
        $data['source'] = $request->header('X-Source');

        $cart = $this->carts->current($request, false);
        if (! $cart) {
            throw new BusinessRuleException('Your cart is empty.', 422, 'empty_cart');
        }
        $result = $this->checkout->place($cart, $data, $user);
        $order = $result['order'];

        return response()->json(['data' => [
            'order' => $this->presenter->forCustomer($order),
            'payment' => $result['payment_data'] + ['payment_id' => $result['payment']->id],
            'order_token' => $user ? null : $order->getRawOriginal('public_token'),   // guests keep this to track / upload proof / create an account
            'create_account_available' => $user === null,
        ]], 201);
    }
}
