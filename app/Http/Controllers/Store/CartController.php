<?php

namespace App\Http\Controllers\Store;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Services\Cart\CartService;
use App\Services\Catalog\PricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CartController extends Controller
{
    public function __construct(private CartService $carts, private PricingService $pricing) {}

    private function respond(Request $request, Cart $cart, int $status = 200): JsonResponse
    {
        $cart->refresh();
        $address = $request->filled('country') ? ['country' => strtoupper($request->input('country')), 'region' => $request->input('region')] : null;
        $summary = $this->carts->summary($cart, $address, 0, $request->user('sanctum'));

        return response()->json(['data' => $this->carts->present($summary)], $status)->header('X-Cart-Token', $cart->token);
    }

    public function show(Request $request): JsonResponse
    {
        return $this->respond($request, $this->carts->current($request));
    }

    public function add(Request $request): JsonResponse
    {
        $d = $request->validate(['variant_id' => ['required', 'integer'], 'quantity' => ['required', 'integer', 'min:1', 'max:999']]);
        $cart = $this->carts->current($request);
        $this->carts->add($cart, $d['variant_id'], $d['quantity']);

        return $this->respond($request, $cart, 201);
    }

    public function addMany(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:12'],
            'items.*.variant_id' => ['required', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ]);
        $cart = $this->carts->current($request);

        DB::transaction(function () use ($cart, $data): void {
            foreach ($data['items'] as $item) {
                $this->carts->add($cart, $item['variant_id'], $item['quantity']);
            }
        });

        return $this->respond($request, $cart, 201);
    }

    public function update(Request $request, int $variantId): JsonResponse
    {
        $d = $request->validate(['quantity' => ['required', 'integer', 'min:0', 'max:999']]);
        $cart = $this->carts->current($request);
        $this->carts->setQuantity($cart, $variantId, $d['quantity']);

        return $this->respond($request, $cart);
    }

    public function remove(Request $request, int $variantId): JsonResponse
    {
        $cart = $this->carts->current($request);
        $this->carts->remove($cart, $variantId);

        return $this->respond($request, $cart);
    }

    public function updateCart(Request $request): JsonResponse
    {
        $d = $request->validate(['note' => ['nullable', 'string', 'max:1000'], 'email' => ['nullable', 'email'], 'currency' => ['sometimes', 'string', 'size:3']]);
        $cart = $this->carts->current($request);
        if (isset($d['currency'])) {
            $cur = strtoupper($d['currency']);
            if (! $this->pricing->isEnabled($cur)) {
                throw new BusinessRuleException('That currency is not available.');
            }
            $cart->currency = $cur;
        }
        $cart->fill(['note' => $d['note'] ?? $cart->note, 'email' => isset($d['email']) ? strtolower($d['email']) : $cart->email, 'last_activity_at' => now()])->save();

        return $this->respond($request, $cart);
    }

    public function applyCoupon(Request $request): JsonResponse
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:64']]);
        $cart = $this->carts->current($request);
        $cart->update(['discount_code' => trim($d['code'])]);
        $summary = $this->carts->summary($cart->fresh(), null, 0, $request->user('sanctum'));
        if ($summary['discount']['code_error']) {
            $cart->update(['discount_code' => null]);
            throw new BusinessRuleException($summary['discount']['code_error'], 422, 'discount_invalid');
        }

        return $this->respond($request, $cart);
    }

    public function removeCoupon(Request $request): JsonResponse
    {
        $cart = $this->carts->current($request);
        $cart->update(['discount_code' => null]);

        return $this->respond($request, $cart);
    }
}
