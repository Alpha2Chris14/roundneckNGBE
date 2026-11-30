<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;

class StoreInfoController extends Controller
{
    public function show(): JsonResponse
    {
        $settings = [];
        foreach (SettingsController::PUBLIC_KEYS as $k) {
            $settings[$k] = Setting::get($k);
        }
        return response()->json(['data' => [
            'name' => $settings['store_name'] ?: config('shop.name'),
            'base_currency' => config('shop.base_currency'),
            'currencies' => Currency::where('is_enabled', true)->get(['code', 'name', 'symbol', 'decimals', 'rate']),
            'prices_include_tax' => (bool) config('shop.prices_include_tax'),
            'settings' => $settings,
        ]]);
    }
}
