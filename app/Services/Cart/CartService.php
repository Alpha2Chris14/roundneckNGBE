<?php

namespace App\Services\Cart;

use App\Exceptions\BusinessRuleException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Catalog\InventoryService;
use App\Services\Catalog\PricingService;
use App\Services\Discounts\DiscountService;
use App\Services\Orders\TotalsEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CartService
{
    public function __construct(
        private PricingService $pricing,
        private InventoryService $inventory,
        private DiscountService $discounts,
        private TotalsEngine $totals,
    ) {}

    /** Find (or create) the current cart: by user, or by X-Cart-Token for guests. Guest carts merge on login. */
    public function current(Request $request, bool $create = true): ?Cart
    {
        $user = $request->user('sanctum');
        $token = $request->header('X-Cart-Token');

        $guest = $token ? Cart::where('token', $token)->whereNull('converted_order_id')->whereNull('user_id')->first() : null;

        if ($user) {
            $cart = Cart::where('user_id', $user->id)->whereNull('converted_order_id')->latest('id')->first();
            if ($guest) {
                if ($cart) {
                    $this->merge($guest, $cart);
                } else {
                    $guest->update(['user_id' => $user->id, 'email' => $guest->email ?: $user->email]);
                    $cart = $guest;
                }
            }
            if ($cart) {
                return $cart;
            }
        } elseif ($guest) {
            return $guest;
        }

        if (! $create) {
            return null;
        }
        $currency = strtoupper((string) $request->header('X-Currency', config('shop.base_currency')));
        if (! $this->pricing->isEnabled($currency)) {
            $currency = config('shop.base_currency');
        }
        return Cart::create([
            'token' => 'c_'.Str::random(32),
            'user_id' => $user?->id,
            'email' => $user?->email,
            'currency' => $currency,
            'last_activity_at' => now(),
        ]);
    }

    public function merge(Cart $from, Cart $into): void
    {
        foreach ($from->items as $item) {
            $existing = $into->items()->where('product_variant_id', $item->product_variant_id)->first();
            if ($existing) {
                $existing->update(['quantity' => $existing->quantity + $item->quantity]);
            } else {
                $into->items()->create(['product_variant_id' => $item->product_variant_id, 'quantity' => $item->quantity]);
            }
        }
        $from->delete();
    }

    public function add(Cart $cart, int $variantId, int $qty): CartItem
    {
        $variant = $this->loadPurchasable($variantId);
        $existing = $cart->items()->where('product_variant_id', $variantId)->first();
        $newQty = ($existing?->quantity ?? 0) + $qty;
        $this->assertQuantity($variant, $newQty);

        $item = $existing ?: new CartItem(['cart_id' => $cart->id, 'product_variant_id' => $variantId]);
        $item->quantity = $newQty;
        $item->save();
        $this->touch($cart);
        return $item;
    }

    public function setQuantity(Cart $cart, int $variantId, int $qty): void
    {
        $item = $cart->items()->where('product_variant_id', $variantId)->firstOrFail();
        if ($qty <= 0) {
            $item->delete();
        } else {
            $this->assertQuantity($this->loadPurchasable($variantId), $qty);
            $item->update(['quantity' => $qty]);
        }
        $this->touch($cart);
    }

    public function remove(Cart $cart, int $variantId): void
    {
        $cart->items()->where('product_variant_id', $variantId)->delete();
        $this->touch($cart);
    }

    private function touch(Cart $cart): void
    {
        $cart->update(['last_activity_at' => now(), 'abandoned_notified_at' => null]);
    }

    private function loadPurchasable(int $variantId): ProductVariant
    {
        $variant = ProductVariant::with('product')->find($variantId);
        if (! $variant || ! $variant->is_active || $variant->product->status !== 'active' || $variant->product->trashed()) {
            throw new BusinessRuleException('This item is no longer available.', 422, 'unavailable');
        }
        return $variant;
    }

    private function assertQuantity(ProductVariant $variant, int $qty): void
    {
        $p = $variant->product;
        if ($qty < $p->min_per_order) {
            throw new BusinessRuleException("Minimum order quantity for {$p->name} is {$p->min_per_order}.");
        }
        if ($p->max_per_order !== null && $qty > $p->max_per_order) {
            throw new BusinessRuleException("Maximum order quantity for {$p->name} is {$p->max_per_order}.");
        }
        if (! $this->inventory->isPurchasable($variant, $qty)) {
            $left = max(0, $this->inventory->available($variant));
            throw new BusinessRuleException("Only {$left} left in stock for {$variant->title}.", 422, 'insufficient_stock');
        }
    }

    /**
     * Build priced lines + totals. Prices are ALWAYS computed here; the client never sends a price.
     */
    public function summary(Cart $cart, ?array $address = null, int $shippingAmount = 0, ?User $user = null): array
    {
        $items = $cart->items()->with([
            'variant' => fn ($q) => $q->withTrashed(),
            'variant.product.categories:id', 'variant.product.images', 'variant.images', 'variant.prices', 'variant.optionValues.option',
        ])->get();

        $lines = [];
        $discountLines = [];
        $warnings = [];
        $i = 0;
        foreach ($items as $item) {
            $v = $item->variant;
            $p = $v?->product;
            if (! $v || $v->trashed() || ! $v->is_active || ! $p || $p->status !== 'active' || $p->trashed()) {
                $warnings[] = ['type' => 'unavailable', 'variant_id' => $item->product_variant_id, 'message' => 'An item in your cart is no longer available and was left out.'];
                continue;
            }
            $price = $this->pricing->unitPrice($v, $cart->currency);
            $available = $this->inventory->available($v);
            if ($p->track_stock && ! $p->allow_backorder && $item->quantity > $available) {
                $warnings[] = ['type' => 'stock', 'variant_id' => $v->id, 'available' => max(0, $available), 'message' => "Only {$available} left of {$p->name} ({$v->title})."];
            }
            $lines[$i] = [
                'index' => $i, 'item' => $item, 'variant' => $v, 'product' => $p,
                'unit_price' => $price['price'], 'original_price' => $price['original'], 'on_sale' => $price['on_sale'],
                'quantity' => $item->quantity, 'tax_class' => $p->tax_class,
            ];
            $discountLines[] = [
                'index' => $i, 'product_id' => $p->id, 'category_ids' => $p->categories->pluck('id')->all(),
                'quantity' => $item->quantity, 'unit_price' => $price['price'], 'on_sale' => $price['on_sale'],
            ];
            $i++;
        }

        $country = $address['country'] ?? null;
        $region = $address['region'] ?? null;
        $email = $cart->email ?: $user?->email;

        $discount = $this->discounts->evaluate($discountLines, $cart->currency, $cart->discount_code, $user?->id, $email, $country);
        $shipping = $discount['free_shipping'] ? 0 : $shippingAmount;

        $calcLines = array_map(fn ($l) => [
            'index' => $l['index'], 'unit_price' => $l['unit_price'], 'quantity' => $l['quantity'],
            'tax_class' => $l['tax_class'], 'discount' => $discount['line_discounts'][$l['index']] ?? 0,
        ], $lines);
        $totals = $this->totals->calculate($calcLines, $shipping, $country, $region);

        $needsShipping = collect($lines)->contains(fn ($l) => $l['product']->requires_shipping);

        return [
            'cart' => $cart, 'lines' => $lines, 'totals' => $totals, 'discount' => $discount,
            'warnings' => $warnings, 'needs_shipping' => $needsShipping, 'currency' => $cart->currency,
        ];
    }

    /** API-friendly representation. */
    public function present(array $s): array
    {
        return [
            'token' => $s['cart']->token,
            'currency' => $s['currency'],
            'discount_code' => $s['cart']->discount_code,
            'code_error' => $s['discount']['code_error'],
            'items' => array_values(array_map(fn ($l) => [
                'variant_id' => $l['variant']->id,
                'product_id' => $l['product']->id,
                'name' => $l['product']->name,
                'slug' => $l['product']->slug,
                'variant_title' => $l['variant']->title,
                'sku' => $l['variant']->sku,
                'image_url' => $l['variant']->images->first()?->url ?? $l['product']->images->first()?->url,
                'unit_price' => $l['unit_price'],
                'original_price' => $l['original_price'],
                'on_sale' => $l['on_sale'],
                'quantity' => $l['quantity'],
                'line_total' => $s['totals']['lines'][$l['index']]['total'],
                'line_discount' => $s['totals']['lines'][$l['index']]['discount'],
            ], $s['lines'])),
            'applied_discounts' => $s['discount']['applied'],
            'free_shipping' => $s['discount']['free_shipping'],
            'totals' => collect($s['totals'])->except('lines')->all(),
            'warnings' => $s['warnings'],
            'needs_shipping' => $s['needs_shipping'],
        ];
    }
}
