<?php

namespace App\Services\Discounts;

use App\Exceptions\BusinessRuleException;
use App\Models\Discount;
use App\Models\DiscountRedemption;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

class DiscountService
{
    /**
     * @param array $lines  each: ['index','product_id','category_ids'=>[],'quantity','unit_price','on_sale'=>bool]
     * @return array{applied:array, line_discounts:array<int,int>, free_shipping:bool, total:int, code_error:?string, skipped:array}
     */
    public function evaluate(array $lines, string $currency, ?string $code, ?int $userId, ?string $email, ?string $country): array
    {
        $result = ['applied' => [], 'line_discounts' => [], 'free_shipping' => false, 'total' => 0, 'code_error' => null, 'skipped' => []];
        if (! $lines) {
            return $result;
        }

        $active = fn ($q) => $q->where('is_active', true)
            ->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>=', now()));

        $candidates = Discount::query()->where('is_automatic', true)->where($active)->get();

        $codeDiscount = null;
        if ($code) {
            $codeDiscount = Discount::whereRaw('LOWER(code) = ?', [strtolower(trim($code))])->first();
            if (! $codeDiscount || ! $codeDiscount->is_active
                || ($codeDiscount->starts_at && $codeDiscount->starts_at->isFuture())
                || ($codeDiscount->ends_at && $codeDiscount->ends_at->isPast())) {
                $result['code_error'] = 'This discount code is invalid or expired.';
                $codeDiscount = null;
            }
        }

        $ordered = $candidates->sortByDesc('priority')->values();
        if ($codeDiscount) {
            $ordered = $ordered->reject(fn ($d) => $d->id === $codeDiscount->id)->prepend($codeDiscount)->values();
        }

        $remaining = [];
        foreach ($lines as $l) {
            $remaining[$l['index']] = $l['unit_price'] * $l['quantity'];
        }

        $allCombinable = true;
        foreach ($ordered as $d) {
            if ($result['applied'] && ! ($d->combinable && $allCombinable)) {
                $result['skipped'][] = ['discount_id' => $d->id, 'reason' => 'not_combinable'];
                if ($codeDiscount && $d->id === $codeDiscount->id) {
                    $result['code_error'] = 'This code cannot be combined with other discounts.';
                }
                continue;
            }

            [$ok, $reason] = $this->eligible($d, $lines, $currency, $userId, $email, $country, $remaining);
            if (! $ok) {
                $result['skipped'][] = ['discount_id' => $d->id, 'reason' => $reason];
                if ($codeDiscount && $d->id === $codeDiscount->id) {
                    $result['code_error'] = $reason;
                }
                continue;
            }

            [$amount, $alloc, $free] = $this->compute($d, $lines, $remaining);
            if ($amount <= 0 && ! $free) {
                $result['skipped'][] = ['discount_id' => $d->id, 'reason' => 'no_eligible_items'];
                if ($codeDiscount && $d->id === $codeDiscount->id) {
                    $result['code_error'] = 'This code does not apply to the items in your cart.';
                }
                continue;
            }

            foreach ($alloc as $idx => $share) {
                $remaining[$idx] -= $share;
                $result['line_discounts'][$idx] = ($result['line_discounts'][$idx] ?? 0) + $share;
            }
            $result['free_shipping'] = $result['free_shipping'] || $free;
            $result['total'] += $amount;
            $result['applied'][] = ['discount_id' => $d->id, 'name' => $d->name, 'code' => $d->code, 'type' => $d->type, 'amount' => $amount, 'free_shipping' => $free];
            $allCombinable = $allCombinable && $d->combinable;
        }

        return $result;
    }

    private function eligible(Discount $d, array $lines, string $currency, ?int $userId, ?string $email, ?string $country, array $remaining): array
    {
        if ($d->countries && (! $country || ! in_array($country, $d->countries, true))) {
            return [false, 'This discount is not available in your country.'];
        }
        if ($d->type === 'fixed' && $d->currency && $d->currency !== $currency) {
            return [false, 'This discount is not available in this currency.'];
        }
        $eligibleLines = $this->eligibleLines($d, $lines);
        $eligibleSubtotal = array_sum(array_map(fn ($l) => $l['unit_price'] * $l['quantity'], $eligibleLines));
        $eligibleQty = array_sum(array_column($eligibleLines, 'quantity'));

        if ($d->min_subtotal !== null && $eligibleSubtotal < $d->min_subtotal) {
            return [false, 'Your order does not reach the minimum amount for this discount.'];
        }
        if ($d->min_quantity !== null && $eligibleQty < $d->min_quantity) {
            return [false, 'Add more items to use this discount.'];
        }
        if ($d->usage_limit !== null && $d->used_count >= $d->usage_limit) {
            return [false, 'This discount has reached its usage limit.'];
        }
        if ($d->per_customer_limit !== null && ($userId || $email)) {
            $used = DiscountRedemption::where('discount_id', $d->id)
                ->where(fn ($q) => $q->when($userId, fn ($w) => $w->orWhere('user_id', $userId))->when($email, fn ($w) => $w->orWhere('email', strtolower($email))))
                ->count();
            if ($used >= $d->per_customer_limit) {
                return [false, 'You have already used this discount the maximum number of times.'];
            }
        }
        if ($d->first_order_only && ($userId || $email)) {
            $has = Order::whereNotIn('status', [Order::CANCELLED, Order::FAILED])
                ->where(fn ($q) => $q->when($userId, fn ($w) => $w->orWhere('user_id', $userId))->when($email, fn ($w) => $w->orWhere('email', strtolower($email))))
                ->exists();
            if ($has) {
                return [false, 'This discount is for first orders only.'];
            }
        }
        return [true, null];
    }

    private function eligibleLines(Discount $d, array $lines): array
    {
        $productIds = $d->applies_to['product_ids'] ?? [];
        $categoryIds = $d->applies_to['category_ids'] ?? [];
        return array_values(array_filter($lines, function ($l) use ($d, $productIds, $categoryIds) {
            if (! $d->applies_to_sale_items && $l['on_sale']) {
                return false;
            }
            if (! $productIds && ! $categoryIds) {
                return true;
            }
            return in_array($l['product_id'], $productIds, true) || array_intersect($categoryIds, $l['category_ids']);
        }));
    }

    /** @return array{0:int,1:array<int,int>,2:bool} amount, per-line allocation, free_shipping */
    private function compute(Discount $d, array $lines, array $remaining): array
    {
        $eligible = $this->eligibleLines($d, $lines);
        $base = [];
        foreach ($eligible as $l) {
            $base[$l['index']] = max(0, $remaining[$l['index']]);
        }
        $eligibleTotal = array_sum($base);
        $eligibleQty = array_sum(array_column($eligible, 'quantity'));

        switch ($d->type) {
            case 'free_shipping':
                return [0, [], true];

            case 'percentage':
                $bps = $d->value;
                foreach (collect($d->tiers ?? [])->sortBy('min_quantity') as $tier) {
                    if ($eligibleQty >= $tier['min_quantity']) {
                        $bps = $tier['value'];
                    }
                }
                $amount = (int) round($eligibleTotal * $bps / 10000);
                break;

            case 'fixed':
                $amount = min($d->value, $eligibleTotal);
                break;

            case 'buy_x_get_y':
                $buy = max(1, (int) $d->buy_quantity);
                $get = max(1, (int) $d->get_quantity);
                $units = [];
                foreach ($eligible as $l) {
                    for ($i = 0; $i < $l['quantity']; $i++) {
                        $units[] = $l['unit_price'];
                    }
                }
                sort($units);
                $groups = intdiv(count($units), $buy + $get);
                $freeUnits = array_slice($units, 0, $groups * $get);
                $pct = $d->get_percent_bps ?? 10000;
                $amount = (int) round(array_sum($freeUnits) * $pct / 10000);
                $amount = min($amount, $eligibleTotal);
                break;

            default:
                return [0, [], false];
        }

        return [$amount, $this->allocate($amount, $base), false];
    }

    /** Spread $amount over lines proportionally; the last line absorbs rounding. */
    public function allocate(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        if ($amount <= 0 || $total <= 0) {
            return [];
        }
        $out = [];
        $left = $amount;
        $keys = array_keys($weights);
        $last = end($keys);
        foreach ($weights as $idx => $w) {
            $share = $idx === $last ? $left : (int) floor($amount * $w / $total);
            $share = min($share, $w, $left);
            $out[$idx] = $share;
            $left -= $share;
        }
        return $out;
    }

    /** Called inside the checkout transaction: re-checks limits under a row lock, then records usage. */
    public function redeem(array $applied, Order $order, ?int $userId, string $email): void
    {
        foreach ($applied as $a) {
            $d = Discount::lockForUpdate()->find($a['discount_id']);
            if (! $d) {
                continue;
            }
            if ($d->usage_limit !== null && $d->used_count >= $d->usage_limit) {
                throw new BusinessRuleException("Discount '{$d->name}' has just reached its usage limit.", 422, 'discount_exhausted');
            }
            DiscountRedemption::create([
                'discount_id' => $d->id, 'order_id' => $order->id, 'user_id' => $userId,
                'email' => strtolower($email), 'amount' => $a['amount'],
            ]);
            $d->increment('used_count');
        }
    }

    /** Order cancelled / expired: give the usage back. */
    public function release(Order $order): void
    {
        DB::transaction(function () use ($order) {
            foreach (DiscountRedemption::where('order_id', $order->id)->get() as $r) {
                Discount::where('id', $r->discount_id)->where('used_count', '>', 0)->decrement('used_count');
                $r->delete();
            }
        });
    }
}
