<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\Shipping\ShippingManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ShippingController extends Controller
{
    public function zones(): JsonResponse
    {
        return response()->json([
            'data' => ShippingZone::with('methods')->orderByDesc('priority')->get(),
            'providers' => array_map(fn ($p) => ['code' => $p->code(), 'enabled' => $p->isEnabled()], app(ShippingManager::class)->providers()),
            'live_rates_enabled' => (bool) config('shop.shipping.live_enabled'),
        ]);
    }

    public function storeZone(Request $request): JsonResponse
    {
        $z = ShippingZone::create($this->zoneRules($request));
        AuditLog::record('shipping_zone.created', $z);
        return response()->json(['data' => $z->load('methods')], 201);
    }

    public function updateZone(Request $request, ShippingZone $zone): JsonResponse
    {
        $zone->update($this->zoneRules($request, true));
        return response()->json(['data' => $zone->fresh('methods')]);
    }

    public function destroyZone(ShippingZone $zone): JsonResponse
    {
        $zone->delete();
        AuditLog::record('shipping_zone.deleted', null, ['name' => $zone->name]);
        return response()->json(['message' => 'Zone deleted.']);
    }

    public function storeMethod(Request $request, ShippingZone $zone): JsonResponse
    {
        return response()->json(['data' => $zone->methods()->create($this->methodRules($request))], 201);
    }

    public function updateMethod(Request $request, ShippingMethod $method): JsonResponse
    {
        $method->update($this->methodRules($request, true));
        return response()->json(['data' => $method->fresh()]);
    }

    public function destroyMethod(ShippingMethod $method): JsonResponse
    {
        $method->delete();
        return response()->json(['message' => 'Method deleted.']);
    }

    private function zoneRules(Request $request, bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';
        return $request->validate([
            'name' => [$r, 'string', 'max:120'], 'countries' => [$r, 'array', 'min:1'], 'countries.*' => ['string', 'max:2'],
            'regions' => ['nullable', 'array'], 'regions.*' => ['string', 'max:100'], 'postcodes' => ['nullable', 'array'], 'postcodes.*' => ['string', 'max:20'],
            'priority' => ['sometimes', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function methodRules(Request $request, bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';
        $d = $request->validate([
            'name' => [$r, 'string', 'max:120'], 'type' => [$r, Rule::in(['flat', 'per_item', 'weight', 'subtotal', 'free', 'pickup'])],
            'config' => ['nullable', 'array'], 'config.amount' => ['sometimes', 'integer', 'min:0'],
            'config.brackets' => ['sometimes', 'array'], 'config.brackets.*.amount' => ['required_with:config.brackets', 'integer', 'min:0'],
            'config.brackets.*.up_to_grams' => ['nullable', 'integer', 'min:0'], 'config.brackets.*.up_to' => ['nullable', 'integer', 'min:0'],
            'free_over' => ['nullable', 'integer', 'min:0'], 'handling_fee' => ['sometimes', 'integer', 'min:0'], 'currency' => [$r, 'string', 'size:3'],
            'eta_min_days' => ['nullable', 'integer', 'min:0'], 'eta_max_days' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'], 'position' => ['sometimes', 'integer', 'min:0'],
        ]);
        if (isset($d['currency'])) {
            $d['currency'] = strtoupper($d['currency']);
        }
        return $d;
    }
}
