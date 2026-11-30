<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\AnalyticsEvent;
use App\Models\Visit;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * First-party, privacy-friendly event stream. No cookies are set by the API: the storefront generates a random
 * session id and sends it. Respects Do-Not-Track / Global Privacy Control and an explicit consent header.
 */
class TrackingController extends Controller
{
    private const TYPES = ['page_view', 'product_view', 'add_to_cart', 'remove_from_cart', 'checkout_start', 'payment_submitted', 'search'];

    public function store(Request $request): Response
    {
        if ($request->header('DNT') === '1' || $request->header('Sec-GPC') === '1' || $request->header('X-Consent') === 'denied') {
            return response()->noContent();
        }
        $ua = strtolower((string) $request->userAgent());
        if ($ua === '' || preg_match('/bot|crawl|spider|slurp|headless|monitor|curl|wget/', $ua)) {
            return response()->noContent();
        }
        $d = $request->validate([
            'session_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'type' => ['required', 'in:'.implode(',', self::TYPES)],
            'path' => ['nullable', 'string', 'max:500'], 'product_id' => ['nullable', 'integer'],
            'referrer' => ['nullable', 'string', 'max:500'],
            'utm_source' => ['nullable', 'string', 'max:100'], 'utm_medium' => ['nullable', 'string', 'max:100'], 'utm_campaign' => ['nullable', 'string', 'max:150'],
            'meta' => ['nullable', 'array', 'max:10'],
        ]);

        if (! Visit::where('session_id', $d['session_id'])->exists()) {
            $refHost = isset($d['referrer']) ? parse_url($d['referrer'], PHP_URL_HOST) : null;
            $own = parse_url(config('shop.frontend_url'), PHP_URL_HOST);
            Visit::create([
                'session_id' => $d['session_id'], 'user_id' => $request->user('sanctum')?->id,
                'source' => $d['utm_source'] ?? (($refHost && $refHost !== $own) ? $refHost : 'direct'),
                'medium' => $d['utm_medium'] ?? ($refHost && $refHost !== $own ? 'referral' : null), 'campaign' => $d['utm_campaign'] ?? null,
                'referrer' => $d['referrer'] ?? null, 'landing_path' => $d['path'] ?? null,
                'device' => str_contains($ua, 'ipad') || str_contains($ua, 'tablet') ? 'tablet' : (str_contains($ua, 'mobi') ? 'mobile' : 'desktop'),
                'country' => strlen((string) $request->header('CF-IPCountry')) === 2 ? strtoupper($request->header('CF-IPCountry')) : null,
            ]);
        }
        AnalyticsEvent::create([
            'session_id' => $d['session_id'], 'user_id' => $request->user('sanctum')?->id, 'type' => $d['type'],
            'path' => $d['path'] ?? null, 'product_id' => $d['product_id'] ?? null,
            'meta' => isset($d['meta']) ? array_slice(array_map(fn ($v) => is_scalar($v) ? mb_substr((string) $v, 0, 200) : null, $d['meta']), 0, 10, true) : null,
            'created_at' => now(),
        ]);
        return response()->noContent();
    }
}
