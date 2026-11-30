<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Analytics\AnalyticsService;
use App\Services\Catalog\PricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsController extends Controller
{
    public function __construct(private AnalyticsService $a, private PricingService $pricing) {}

    private function p(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'compare' => ['nullable', 'in:previous_period,previous_year,none'],
            'currency' => ['nullable', 'string', 'size:3'], 'group' => ['nullable', 'in:day,week,month'],
        ]);
        return $this->a->period($request->query('from'), $request->query('to'), $request->query('compare', 'previous_period'));
    }

    private function cur(Request $request): string
    {
        $c = strtoupper((string) $request->query('currency', config('shop.base_currency')));
        return $this->pricing->isEnabled($c) ? $c : config('shop.base_currency');
    }

    private function meta(array $p, array $data): JsonResponse
    {
        return response()->json(['range' => ['from' => $p['from']->toDateString(), 'to' => $p['to']->toDateString(), 'days' => $p['days'],
            'previous' => $p['prev_from'] ? ['from' => $p['prev_from']->toDateString(), 'to' => $p['prev_to']->toDateString()] : null], 'data' => $data]);
    }

    public function overview(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->a->overview($this->cur($request), $request->user()->hasPermission('analytics.view_profit'))]);
    }

    public function sales(Request $request): JsonResponse
    {
        $p = $this->p($request);
        $group = $request->query('group', $p['days'] > 120 ? 'month' : ($p['days'] > 45 ? 'week' : 'day'));
        return $this->meta($p, $this->a->sales($p, $group, $this->cur($request), $request->user()->hasPermission('analytics.view_profit')));
    }

    public function breakdown(Request $request): JsonResponse
    {
        $request->validate(['by' => ['required', 'in:product,category,country,payment_method,currency,channel']]);
        $p = $this->p($request);
        return $this->meta($p, $this->a->breakdown($p, $request->query('by'), $this->cur($request)));
    }

    public function products(Request $request): JsonResponse
    {
        $p = $this->p($request);
        return $this->meta($p, $this->a->products($p, $this->cur($request)));
    }

    public function customers(Request $request): JsonResponse
    {
        $p = $this->p($request);
        return $this->meta($p, $this->a->customers($p, $this->cur($request)));
    }

    public function traffic(Request $request): JsonResponse
    {
        $p = $this->p($request);
        return $this->meta($p, $this->a->traffic($p, $this->cur($request)));
    }

    public function funnel(Request $request): JsonResponse
    {
        $p = $this->p($request);
        return $this->meta($p, $this->a->funnel($p, $request->query('split')));
    }

    public function journey(User $user): JsonResponse
    {
        abort_unless($user->type === 'customer', 404);
        return response()->json(['data' => $this->a->journey($user)]);
    }

    public function payments(Request $request): JsonResponse
    {
        $p = $this->p($request);
        return $this->meta($p, $this->a->payments($p, $this->cur($request)));
    }

    public function shipping(Request $request): JsonResponse
    {
        $p = $this->p($request);
        return $this->meta($p, $this->a->shipping($p, $this->cur($request)));
    }

    public function support(Request $request): JsonResponse
    {
        $p = $this->p($request);
        return $this->meta($p, $this->a->support($p));
    }

    public function marketing(Request $request): JsonResponse
    {
        $p = $this->p($request);
        return $this->meta($p, $this->a->marketing($p, $this->cur($request)));
    }

    public function definitions(): JsonResponse
    {
        return response()->json(['data' => AnalyticsService::definitions()]);
    }

    /** CSV of the sales series (analytics.export). */
    public function exportSales(Request $request): StreamedResponse
    {
        $p = $this->p($request);
        $cur = $this->cur($request);
        $data = $this->a->sales($p, $request->query('group', 'day'), $cur, false);
        AuditLog::record('analytics.exported', null, ['report' => 'sales']);
        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['date', 'orders', 'gross', 'net']);
            foreach ($data['series']['labels'] as $i => $label) {
                fputcsv($out, [$label, $data['series']['current']['orders'][$i], $data['series']['current']['gross'][$i], $data['series']['current']['net'][$i]]);
            }
            fclose($out);
        }, 'sales-'.date('Ymd').'.csv', ['Content-Type' => 'text/csv']);
    }
}
