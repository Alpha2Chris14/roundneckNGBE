<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\Location;
use App\Models\Setting;
use App\Models\TaxRate;
use App\Services\Catalog\PricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    /** Keys the dashboard may edit. Anything else is rejected, so settings cannot be abused as a free-form store. */
    public const PUBLIC_KEYS = ['store_name', 'store_description', 'support_email', 'support_phone', 'logo_url', 'announcement', 'navigation', 'banners', 'social_links', 'return_policy', 'default_country', 'ceo_name', 'ceo_bio', 'ceo_image_url', 'homepage_videos', 'runway'];

    public const PRIVATE_KEYS = ['canned_replies', 'weekly_report_enabled', 'low_stock_digest'];

    public function __construct(private PricingService $pricing) {}

    public function index(): JsonResponse
    {
        $out = [];
        $defaults = [
            'store_name' => config('shop.name'),
            'default_country' => config('shop.shipping.origin.country', 'NG'),
        ];
        foreach (array_merge(self::PUBLIC_KEYS, self::PRIVATE_KEYS) as $k) {
            $out[$k] = Setting::get($k, $defaults[$k] ?? null);
        }

        return response()->json(['data' => $out]);
    }

    public function update(Request $request): JsonResponse
    {
        $allowed = array_merge(self::PUBLIC_KEYS, self::PRIVATE_KEYS);
        $d = $request->validate([
            'settings' => ['required', 'array'],
            'settings.*' => ['nullable'],
            'settings.ceo_name' => ['nullable', 'string', 'max:120'],
            'settings.ceo_bio' => ['nullable', 'string', 'max:2000'],
            'settings.ceo_image_url' => ['nullable', 'url:https', 'max:2048'],
            'settings.homepage_videos' => ['nullable', 'array', 'max:6'],
            'settings.homepage_videos.*' => ['required', 'url:https', 'max:2048'],
            'settings.runway' => ['nullable', 'array'],
            'settings.runway.title' => ['required_with:settings.runway', 'string', 'max:120'],
            'settings.runway.subtitle' => ['nullable', 'string', 'max:255'],
            'settings.runway.desktop_style' => ['required_with:settings.runway', 'in:cinema,queue'],
            'settings.runway.mobile_style' => ['required_with:settings.runway', 'in:morph,ring,queue'],
            'settings.runway.panel_radius' => ['required_with:settings.runway', 'integer', 'between:0,40'],
        ]);
        foreach ($d['settings'] as $key => $value) {
            abort_unless(in_array($key, $allowed, true), 422, "Unknown setting '$key'.");
            abort_if(is_string($value) && strlen($value) > 20000, 422, "Setting '$key' is too large.");
            Setting::put($key, $value);
        }
        AuditLog::record('settings.updated', null, ['keys' => array_keys($d['settings'])]);

        return $this->index();
    }

    // ---- currencies
    public function currencies(): JsonResponse
    {
        return response()->json(['data' => Currency::orderBy('code')->get(), 'base' => config('shop.base_currency')]);
    }

    public function saveCurrency(Request $request): JsonResponse
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'size:3', 'alpha'], 'name' => ['required', 'string', 'max:60'], 'symbol' => ['required', 'string', 'max:8'],
            'decimals' => ['required', 'integer', 'between:0,4'], 'rate' => ['required', 'numeric', 'gt:0'], 'is_enabled' => ['sometimes', 'boolean'],
        ]);
        $d['code'] = strtoupper($d['code']);
        $c = Currency::updateOrCreate(['code' => $d['code']], $d + ['rate_updated_at' => now()]);
        $this->pricing->flush();
        AuditLog::record('currency.saved', $c, ['rate' => $d['rate']]);

        return response()->json(['data' => $c]);
    }

    // ---- tax
    public function taxRates(): JsonResponse
    {
        return response()->json(['data' => TaxRate::orderByDesc('priority')->get()]);
    }

    public function saveTaxRate(Request $request, ?TaxRate $rate = null): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'country' => ['nullable', 'string', 'size:2'], 'region' => ['nullable', 'string', 'max:100'],
            'tax_class' => ['sometimes', 'string', 'max:32'], 'rate_bps' => ['required', 'integer', 'between:0,10000'],
            'applies_to_shipping' => ['sometimes', 'boolean'], 'is_active' => ['sometimes', 'boolean'], 'priority' => ['sometimes', 'integer', 'min:0'],
        ]);
        if (isset($d['country'])) {
            $d['country'] = strtoupper($d['country']);
        }
        $rate = $rate?->exists ? tap($rate)->update($d) : TaxRate::create($d);
        AuditLog::record('tax_rate.saved', $rate);

        return response()->json(['data' => $rate], 201);
    }

    public function destroyTaxRate(TaxRate $rate): JsonResponse
    {
        $rate->delete();

        return response()->json(['message' => 'Tax rate deleted.']);
    }

    // ---- locations (warehouses)
    public function locations(): JsonResponse
    {
        return response()->json(['data' => Location::all()]);
    }

    public function saveLocation(Request $request, ?Location $location = null): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:32', 'alpha_dash'],
            'address' => ['nullable', 'array'],
            'address.latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:address.longitude'],
            'address.longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:address.latitude'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $location = $location?->exists ? tap($location)->update($d) : Location::create($d);

        return response()->json(['data' => $location], 201);
    }
}
