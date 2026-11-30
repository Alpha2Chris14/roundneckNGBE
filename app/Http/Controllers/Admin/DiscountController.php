<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Discount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DiscountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = Discount::query();
        if ($s = $request->query('q')) {
            $q->where(fn ($w) => $w->where('name', 'like', '%'.addcslashes($s, '%_\\').'%')->orWhere('code', 'like', '%'.addcslashes($s, '%_\\').'%'));
        }
        return response()->json(['data' => $q->latest('id')->paginate(30)]);
    }

    public function show(Discount $discount): JsonResponse
    {
        return response()->json(['data' => $discount]);
    }

    /** With `generate: {count, prefix}` this creates many single-use-style codes from one template. */
    public function store(Request $request): JsonResponse
    {
        $d = $this->rules($request);
        $gen = $request->validate(['generate' => ['sometimes', 'array'], 'generate.count' => ['required_with:generate', 'integer', 'between:1,500'], 'generate.prefix' => ['nullable', 'string', 'max:12', 'alpha_dash']]);

        if (isset($gen['generate'])) {
            $codes = [];
            for ($i = 0; $i < $gen['generate']['count']; $i++) {
                do {
                    $code = strtoupper(($gen['generate']['prefix'] ?? '').Str::random(8));
                } while (Discount::where('code', $code)->exists());
                Discount::create($d + ['code' => $code, 'is_automatic' => false]);
                $codes[] = $code;
            }
            AuditLog::record('discount.bulk_generated', null, ['count' => count($codes), 'name' => $d['name']]);
            return response()->json(['codes' => $codes], 201);
        }
        $disc = Discount::create($d);
        AuditLog::record('discount.created', $disc);
        return response()->json(['data' => $disc], 201);
    }

    public function update(Request $request, Discount $discount): JsonResponse
    {
        $discount->update($this->rules($request, $discount));
        AuditLog::record('discount.updated', $discount);
        return response()->json(['data' => $discount->fresh()]);
    }

    public function destroy(Discount $discount): JsonResponse
    {
        $discount->update(['is_active' => false]);   // keep for redemption history
        AuditLog::record('discount.deactivated', $discount);
        return response()->json(['message' => 'Discount deactivated.']);
    }

    private function rules(Request $request, ?Discount $d = null): array
    {
        $r = $d ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$r, 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:64', Rule::unique('discounts', 'code')->ignore($d?->id)],
            'type' => [$r, Rule::in(['percentage', 'fixed', 'free_shipping', 'buy_x_get_y'])],
            'value' => ['sometimes', 'integer', 'min:0'], 'currency' => ['nullable', 'string', 'size:3'],
            'is_automatic' => ['sometimes', 'boolean'], 'min_subtotal' => ['nullable', 'integer', 'min:0'], 'min_quantity' => ['nullable', 'integer', 'min:1'],
            'applies_to' => ['nullable', 'array'], 'applies_to.product_ids' => ['sometimes', 'array'], 'applies_to.category_ids' => ['sometimes', 'array'],
            'buy_quantity' => ['nullable', 'integer', 'min:1'], 'get_quantity' => ['nullable', 'integer', 'min:1'], 'get_percent_bps' => ['nullable', 'integer', 'between:1,10000'],
            'tiers' => ['nullable', 'array'], 'tiers.*.min_quantity' => ['required_with:tiers', 'integer', 'min:1'], 'tiers.*.value' => ['required_with:tiers', 'integer', 'between:1,10000'],
            'countries' => ['nullable', 'array'], 'countries.*' => ['string', 'size:2'],
            'first_order_only' => ['sometimes', 'boolean'], 'applies_to_sale_items' => ['sometimes', 'boolean'], 'combinable' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:0'], 'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'usage_limit' => ['nullable', 'integer', 'min:1'], 'per_customer_limit' => ['nullable', 'integer', 'min:1'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        if (($data['type'] ?? $d?->type) === 'percentage' && isset($data['value']) && $data['value'] > 10000) {
            abort(422, 'Percentage is in basis points (10000 = 100%).');
        }
        if (isset($data['code'])) {
            $data['code'] = strtoupper(trim($data['code']));
        }
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }
        return $data;
    }
}
