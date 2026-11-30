<?php

namespace App\Services\Analytics;

use App\Models\AnalyticsEvent;
use App\Models\Conversation;
use App\Models\DiscountRedemption;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Review;
use App\Models\Shipment;
use App\Models\User;
use App\Models\Visit;
use App\Services\Catalog\PricingService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * All dashboard numbers come from here so every metric has ONE definition (see definitions()).
 * Timestamps are UTC. Money is converted to the requested reporting currency at the current stored rate.
 */
class AnalyticsService
{
    public function __construct(private PricingService $pricing) {}

    public static function definitions(): array
    {
        return [
            'sales' => 'Orders with a recorded payment (paid_at set), excluding cancelled/failed orders, dated by paid_at.',
            'gross_sales' => 'Sum of order totals (items - discounts + shipping + tax).',
            'refunds' => 'Sum of amounts refunded on those orders.',
            'net_sales' => 'Gross sales minus refunds.',
            'aov' => 'Average order value = gross sales / orders.',
            'conversion_rate' => 'Paid orders / sessions in the same period.',
            'sessions' => 'Distinct tracked visits (first-party tracking, consent-aware).',
            'new_customer' => 'A customer email whose first-ever paid order falls in the period.',
            'returning_customer' => 'A customer email with a paid order in the period whose first paid order was earlier.',
            'profit' => 'Item revenue excluding tax minus recorded unit cost x quantity, for items with a cost. Requires analytics.view_profit.',
            'days_of_stock_left' => 'Available stock / average daily units sold over the last 30 days.',
        ];
    }

    // ------------------------------------------------------------------ periods

    /** @return array{from:Carbon,to:Carbon,prev_from:?Carbon,prev_to:?Carbon,days:int} */
    public function period(?string $from, ?string $to, string $compare = 'previous_period'): array
    {
        $to = $to ? Carbon::parse($to)->endOfDay() : now()->endOfDay();
        $from = $from ? Carbon::parse($from)->startOfDay() : (clone $to)->subDays(29)->startOfDay();
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        $days = (int) $from->diffInDays($to) + 1;
        abort_if($days > 800, 422, 'Date range too large (max ~2 years).');

        $prevFrom = $prevTo = null;
        if ($compare === 'previous_period') {
            $prevTo = $from->copy()->subSecond();
            $prevFrom = $prevTo->copy()->subDays($days - 1)->startOfDay();
        } elseif ($compare === 'previous_year') {
            $prevFrom = $from->copy()->subYear();
            $prevTo = $to->copy()->subYear();
        }
        return ['from' => $from, 'to' => $to, 'prev_from' => $prevFrom, 'prev_to' => $prevTo, 'days' => $days];
    }

    private function delta(float|int|null $cur, float|int|null $prev): ?float
    {
        if ($prev === null || (float) $prev == 0.0) {
            return null;
        }
        return round(((float) $cur - (float) $prev) / (float) $prev * 100, 1);
    }

    private function withDelta(array $cur, ?array $prev, array $keys): array
    {
        $out = ['current' => $cur, 'previous' => $prev, 'delta_pct' => []];
        foreach ($keys as $k) {
            $out['delta_pct'][$k] = $prev === null ? null : $this->delta($cur[$k] ?? 0, $prev[$k] ?? 0);
        }
        return $out;
    }

    private function conv(int $amount, string $from, string $to): int
    {
        return $this->pricing->convert($amount, $from, $to);
    }

    // ------------------------------------------------------------------ sales

    private function paid(Carbon $from, Carbon $to): Builder
    {
        return Order::query()->whereNotNull('paid_at')->whereBetween('paid_at', [$from, $to])->whereNotIn('status', [Order::CANCELLED, Order::FAILED]);
    }

    public function salesTotals(Carbon $from, Carbon $to, string $currency): array
    {
        $t = ['orders' => 0, 'gross' => 0, 'refunds' => 0, 'net' => 0, 'discounts' => 0, 'shipping' => 0, 'tax' => 0, 'items' => 0, 'aov' => 0];
        $rows = $this->paid($from, $to)->selectRaw('currency, COUNT(*) as c, SUM(total) as gross, SUM(amount_refunded) as refunds, SUM(discount_total) as disc, SUM(shipping_total) as ship, SUM(tax_total) as tax')->groupBy('currency')->get();
        foreach ($rows as $r) {
            $t['orders'] += (int) $r->c;
            $t['gross'] += $this->conv((int) $r->gross, $r->currency, $currency);
            $t['refunds'] += $this->conv((int) $r->refunds, $r->currency, $currency);
            $t['discounts'] += $this->conv((int) $r->disc, $r->currency, $currency);
            $t['shipping'] += $this->conv((int) $r->ship, $r->currency, $currency);
            $t['tax'] += $this->conv((int) $r->tax, $r->currency, $currency);
        }
        $t['net'] = $t['gross'] - $t['refunds'];
        $t['aov'] = $t['orders'] ? (int) round($t['gross'] / $t['orders']) : 0;
        $t['items'] = (int) OrderItem::whereIn('order_id', $this->paid($from, $to)->select('id'))->sum('quantity');
        return $t;
    }

    private function profit(Carbon $from, Carbon $to, string $currency): array
    {
        $rows = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNotNull('orders.paid_at')->whereBetween('orders.paid_at', [$from, $to])->whereNotIn('orders.status', [Order::CANCELLED, Order::FAILED])
            ->whereNotNull('order_items.unit_cost')
            ->selectRaw('orders.currency as cur, SUM(order_items.total - order_items.tax_total) as revenue, SUM(order_items.unit_cost * order_items.quantity) as cost')
            ->groupBy('orders.currency')->get();
        $rev = 0;
        $cost = 0;
        foreach ($rows as $r) {
            $rev += $this->conv((int) $r->revenue, $r->cur, $currency);
            $cost += $this->conv((int) $r->cost, $r->cur, $currency);
        }
        return ['revenue_with_cost' => $rev, 'cost' => $cost, 'profit' => $rev - $cost, 'margin_pct' => $rev ? round(($rev - $cost) / $rev * 100, 1) : null];
    }

    /** Daily buckets (zero-filled) between from..to. */
    private function dailySales(Carbon $from, Carbon $to, string $currency): array
    {
        $days = [];
        foreach (CarbonPeriod::create($from->copy()->startOfDay(), $to->copy()->startOfDay()) as $d) {
            $days[$d->toDateString()] = ['orders' => 0, 'gross' => 0, 'net' => 0];
        }
        $rows = $this->paid($from, $to)->selectRaw('DATE(paid_at) as d, currency, COUNT(*) as c, SUM(total) as gross, SUM(amount_refunded) as refunds')->groupBy(DB::raw('DATE(paid_at)'), 'currency')->get();
        foreach ($rows as $r) {
            $d = (string) $r->d;
            if (! isset($days[$d])) {
                continue;
            }
            $gross = $this->conv((int) $r->gross, $r->currency, $currency);
            $days[$d]['orders'] += (int) $r->c;
            $days[$d]['gross'] += $gross;
            $days[$d]['net'] += $gross - $this->conv((int) $r->refunds, $r->currency, $currency);
        }
        return $days;
    }

    private function bucket(array $days, string $group): array
    {
        if ($group === 'day') {
            return $days;
        }
        $out = [];
        foreach ($days as $date => $v) {
            $c = Carbon::parse($date);
            $key = $group === 'week' ? $c->copy()->startOfWeek()->toDateString() : $c->copy()->startOfMonth()->toDateString();
            $out[$key] ??= ['orders' => 0, 'gross' => 0, 'net' => 0];
            foreach ($v as $k => $n) {
                $out[$key][$k] += $n;
            }
        }
        return $out;
    }

    public function sales(array $p, string $group, string $currency, bool $withProfit): array
    {
        $cur = $this->bucket($this->dailySales($p['from'], $p['to'], $currency), $group);
        $prev = $p['prev_from'] ? $this->bucket($this->dailySales($p['prev_from'], $p['prev_to'], $currency), $group) : null;

        $totals = $this->salesTotals($p['from'], $p['to'], $currency);
        $prevTotals = $p['prev_from'] ? $this->salesTotals($p['prev_from'], $p['prev_to'], $currency) : null;
        $keys = ['orders', 'gross', 'net', 'aov', 'discounts', 'refunds', 'items'];

        $out = [
            'currency' => $currency, 'group' => $group,
            'series' => [
                'labels' => array_keys($cur),
                'current' => ['orders' => array_column($cur, 'orders'), 'gross' => array_column($cur, 'gross'), 'net' => array_column($cur, 'net')],
                'previous' => $prev ? ['orders' => array_column($prev, 'orders'), 'gross' => array_column($prev, 'gross'), 'net' => array_column($prev, 'net'), 'labels' => array_keys($prev)] : null,
            ],
            'totals' => $this->withDelta($totals, $prevTotals, $keys),
        ];
        if ($withProfit) {
            $pr = $this->profit($p['from'], $p['to'], $currency);
            $pp = $p['prev_from'] ? $this->profit($p['prev_from'], $p['prev_to'], $currency) : null;
            $out['profit'] = $this->withDelta($pr, $pp, ['profit', 'revenue_with_cost']);
        }
        return $out;
    }

    /** Top-N breakdowns of sales. */
    public function breakdown(array $p, string $by, string $currency): array
    {
        $base = fn () => Order::query()->whereNotNull('orders.paid_at')->whereBetween('orders.paid_at', [$p['from'], $p['to']])->whereNotIn('orders.status', [Order::CANCELLED, Order::FAILED]);
        $rows = collect();

        if ($by === 'country') {
            foreach ($base()->get(['shipping_address', 'total', 'currency']) as $o) {
                $rows->push(['key' => $o->shipping_address['country'] ?? '??', 'orders' => 1, 'gross' => $this->conv($o->total, $o->currency, $currency)]);
            }
        } elseif ($by === 'payment_method') {
            foreach ($base()->selectRaw('payment_method_code as k, currency, COUNT(*) as c, SUM(total) as g')->groupBy('payment_method_code', 'currency')->get() as $r) {
                $rows->push(['key' => $r->k ?? 'unknown', 'orders' => (int) $r->c, 'gross' => $this->conv((int) $r->g, $r->currency, $currency)]);
            }
        } elseif ($by === 'currency') {
            foreach ($base()->selectRaw('currency as k, COUNT(*) as c, SUM(total) as g')->groupBy('currency')->get() as $r) {
                $rows->push(['key' => $r->k, 'orders' => (int) $r->c, 'gross' => $this->conv((int) $r->g, $r->k, $currency)]);
            }
        } elseif ($by === 'channel') {
            foreach ($base()->selectRaw("COALESCE(source,'direct') as k, currency, COUNT(*) as c, SUM(total) as g")->groupBy(DB::raw("COALESCE(source,'direct')"), 'currency')->get() as $r) {
                $rows->push(['key' => $r->k, 'orders' => (int) $r->c, 'gross' => $this->conv((int) $r->g, $r->currency, $currency)]);
            }
        } elseif ($by === 'category') {
            $items = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->whereNotNull('orders.paid_at')->whereBetween('orders.paid_at', [$p['from'], $p['to']])->whereNotIn('orders.status', [Order::CANCELLED, Order::FAILED])
                ->join('category_product', 'category_product.product_id', '=', 'order_items.product_id')->join('categories', 'categories.id', '=', 'category_product.category_id')
                ->selectRaw('categories.name as k, orders.currency as cur, SUM(order_items.quantity) as q, SUM(order_items.total - order_items.tax_total) as g')->groupBy('categories.name', 'orders.currency')->get();
            foreach ($items as $r) {
                $rows->push(['key' => $r->k, 'orders' => (int) $r->q, 'gross' => $this->conv((int) $r->g, $r->cur, $currency)]);
            }
        } else {   // product (default)
            return ['by' => 'product', 'data' => $this->topProducts($p, $currency, 20)];
        }

        $merged = $rows->groupBy('key')->map(fn ($g, $k) => ['key' => $k, 'orders' => $g->sum('orders'), 'gross' => $g->sum('gross')])->sortByDesc('gross')->take(20)->values();
        return ['by' => $by, 'currency' => $currency, 'data' => $merged];
    }

    // ------------------------------------------------------------------ overview (home)

    public function overview(string $currency, bool $profit): array
    {
        $today = [now()->startOfDay(), now()];
        $yest = [now()->subDay()->startOfDay(), now()->subDay()->endOfDay()];
        $lastWeek = [now()->subWeek()->startOfDay(), now()->subWeek()->endOfDay()];
        $snap = fn (array $r) => $this->snapshot($r[0], $r[1], $currency);

        $t = $snap($today);
        $y = $snap($yest);
        $w = $snap($lastWeek);
        $keys = ['orders', 'gross', 'net', 'aov', 'sessions', 'conversion_rate', 'new_customers'];

        $last7 = $this->dailySales(now()->subDays(6)->startOfDay(), now(), $currency);

        return [
            'currency' => $currency,
            'today' => $t,
            'vs_yesterday' => $this->withDelta($t, $y, $keys)['delta_pct'],
            'vs_same_weekday_last_week' => $this->withDelta($t, $w, $keys)['delta_pct'],
            'last_7_days' => ['labels' => array_keys($last7), 'gross' => array_column($last7, 'gross'), 'orders' => array_column($last7, 'orders')],
            'needs_attention' => $this->needsAttention(),
        ];
    }

    private function snapshot(Carbon $from, Carbon $to, string $currency): array
    {
        $s = $this->salesTotals($from, $to, $currency);
        $sessions = Visit::whereBetween('started_at', [$from, $to])->count();
        return [
            'orders' => $s['orders'], 'gross' => $s['gross'], 'net' => $s['net'], 'aov' => $s['aov'], 'items' => $s['items'],
            'sessions' => $sessions, 'conversion_rate' => $sessions ? round($s['orders'] / $sessions * 100, 2) : null,
            'new_customers' => User::where('type', 'customer')->whereBetween('created_at', [$from, $to])->count(),
        ];
    }

    public function needsAttention(): array
    {
        $low = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->leftJoin('inventory_levels as l', 'l.product_variant_id', '=', 'v.id')
            ->whereNull('v.deleted_at')->whereNull('p.deleted_at')->where('v.is_active', true)->where('p.status', 'active')->where('p.track_stock', true)
            ->groupBy('v.id', 'p.low_stock_threshold')->havingRaw('COALESCE(SUM(l.on_hand - l.reserved), 0) <= p.low_stock_threshold')->select('v.id')->get()->count();

        return [
            'pending_transfers' => Payment::whereIn('method_code', ['bank_transfer', 'manual'])->where('status', 'pending_verification')->count(),
            'orders_to_fulfil' => Order::where('payment_status', Order::PAID)->whereIn('status', [Order::CONFIRMED, Order::PROCESSING])->where('fulfillment_status', '!=', Order::FULFILLED)->count(),
            'low_stock_variants' => $low,
            'unanswered_chats' => Conversation::whereIn('status', ['open'])->whereRaw("(SELECT sender_type FROM messages m WHERE m.conversation_id = conversations.id AND m.sender_type IN ('customer','staff') ORDER BY m.id DESC LIMIT 1) = 'customer'")->count(),
            'failed_payments_24h' => Payment::where('status', 'failed')->where('updated_at', '>=', now()->subDay())->count(),
            'reviews_to_moderate' => Review::where('status', 'pending')->count(),
        ];
    }

    // ------------------------------------------------------------------ products

    private function topProducts(array $p, string $currency, int $limit): array
    {
        $rows = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNotNull('orders.paid_at')->whereBetween('orders.paid_at', [$p['from'], $p['to']])->whereNotIn('orders.status', [Order::CANCELLED, Order::FAILED])
            ->selectRaw('order_items.product_id as pid, MAX(order_items.name) as name, orders.currency as cur, SUM(order_items.quantity) as qty, SUM(order_items.total - order_items.tax_total) as revenue')
            ->groupBy('order_items.product_id', 'orders.currency')->get();
        return $rows->groupBy('pid')->map(fn ($g) => [
            'product_id' => $g->first()->pid, 'name' => $g->first()->name, 'units' => (int) $g->sum('qty'),
            'revenue' => $g->sum(fn ($r) => $this->conv((int) $r->revenue, $r->cur, $currency)),
        ])->sortByDesc('revenue')->take($limit)->values()->all();
    }

    public function products(array $p, string $currency): array
    {
        $top = $this->topProducts($p, $currency, 20);
        $soldIds = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')->whereNotNull('orders.paid_at')
            ->whereBetween('orders.paid_at', [$p['from'], $p['to']])->pluck('order_items.product_id')->unique()->all();
        $zero = Product::active()->whereNotIn('id', $soldIds)->orderBy('id')->limit(20)->get(['id', 'name']);

        // viewed but not bought
        $views = AnalyticsEvent::where('type', 'product_view')->whereBetween('created_at', [$p['from'], $p['to']])->whereNotNull('product_id')
            ->selectRaw('product_id, COUNT(DISTINCT session_id) as v')->groupBy('product_id')->orderByDesc('v')->limit(50)->get();
        $units = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')->whereNotNull('orders.paid_at')
            ->whereBetween('orders.paid_at', [$p['from'], $p['to']])->whereIn('order_items.product_id', $views->pluck('product_id'))
            ->selectRaw('order_items.product_id as pid, SUM(order_items.quantity) as q')->groupBy('order_items.product_id')->pluck('q', 'pid');
        $names = Product::withTrashed()->whereIn('id', $views->pluck('product_id'))->pluck('name', 'id');
        $viewedNotBought = $views->map(fn ($r) => ['product_id' => $r->product_id, 'name' => $names[$r->product_id] ?? '?', 'viewers' => (int) $r->v, 'units_sold' => (int) ($units[$r->product_id] ?? 0),
            'view_to_purchase_pct' => $r->v ? round(((int) ($units[$r->product_id] ?? 0)) / $r->v * 100, 1) : null])->sortBy('view_to_purchase_pct')->take(15)->values();

        // which sizes/colours actually sell
        $variantPerf = [];
        OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')->whereNotNull('orders.paid_at')
            ->whereBetween('orders.paid_at', [$p['from'], $p['to']])->whereNotNull('order_items.options')->limit(20000)->get(['order_items.options', 'order_items.quantity'])
            ->each(function ($it) use (&$variantPerf) {
                foreach ((array) $it->options as $name => $value) {
                    $variantPerf[$name][$value] = ($variantPerf[$name][$value] ?? 0) + $it->quantity;
                }
            });
        foreach ($variantPerf as $name => $vals) {
            arsort($vals);
            $variantPerf[$name] = $vals;
        }

        return ['top_sellers' => $top, 'no_sales' => $zero, 'viewed_not_bought' => $viewedNotBought, 'option_performance' => $variantPerf, 'stock_risk' => $this->stockRisk()];
    }

    public function stockRisk(): array
    {
        $sold = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')->whereNotNull('orders.paid_at')->where('orders.paid_at', '>=', now()->subDays(30))
            ->whereNotIn('orders.status', [Order::CANCELLED, Order::FAILED])->selectRaw('order_items.product_variant_id as vid, SUM(order_items.quantity) as q')
            ->groupBy('order_items.product_variant_id')->pluck('q', 'vid');
        if ($sold->isEmpty()) {
            return [];
        }
        $stock = DB::table('inventory_levels')->whereIn('product_variant_id', $sold->keys())->selectRaw('product_variant_id as vid, SUM(on_hand - reserved) as a')->groupBy('product_variant_id')->pluck('a', 'vid');
        $meta = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->whereIn('v.id', $sold->keys())->select('v.id', 'v.sku', 'p.name')->get()->keyBy('id');
        $rows = [];
        foreach ($sold as $vid => $q) {
            $velocity = $q / 30;
            $available = (int) ($stock[$vid] ?? 0);
            $days = $velocity > 0 ? round($available / $velocity, 1) : null;
            if ($days !== null && $days <= 30 && isset($meta[$vid])) {
                $rows[] = ['variant_id' => $vid, 'sku' => $meta[$vid]->sku, 'product' => $meta[$vid]->name, 'available' => $available, 'avg_daily_units' => round($velocity, 2), 'days_of_stock_left' => $days];
            }
        }
        usort($rows, fn ($a, $b) => $a['days_of_stock_left'] <=> $b['days_of_stock_left']);
        return array_slice($rows, 0, 20);
    }

    // ------------------------------------------------------------------ customers

    public function customers(array $p, string $currency): array
    {
        $inRange = $this->paid($p['from'], $p['to'])->distinct()->pluck('email');
        $firsts = Order::whereNotNull('paid_at')->whereIn('email', $inRange)->groupBy('email')->selectRaw('email, MIN(paid_at) as first_paid')->pluck('first_paid', 'email');
        $new = $firsts->filter(fn ($d) => Carbon::parse($d)->gte($p['from']))->count();
        $returning = $inRange->count() - $new;

        // all-time per-customer stats (cap rows to keep it fast)
        $per = Order::whereNotNull('paid_at')->whereNotIn('status', [Order::CANCELLED, Order::FAILED])->selectRaw('email, currency, COUNT(*) as c, SUM(total - amount_refunded) as net, MAX(paid_at) as last_paid')->groupBy('email', 'currency')->limit(50000)->get()
            ->groupBy('email')->map(fn ($g) => ['email' => $g->first()->email, 'orders' => (int) $g->sum('c'), 'ltv' => $g->sum(fn ($r) => $this->conv((int) $r->net, $r->currency, $currency)), 'last' => $g->max('last_paid')]);

        $total = $per->count();
        $repeat = $per->where('orders', '>=', 2)->count();
        $sorted = $per->sortByDesc('ltv')->values();
        $vipCut = max(1, (int) ceil($total * 0.10));
        $vipEmails = $sorted->take($vipCut)->pluck('email')->all();
        $atRisk = $per->filter(fn ($c) => $c['orders'] >= 2 && Carbon::parse($c['last'])->lt(now()->subDays(90)))->count();

        // average days between orders (customers with >=2 orders, capped sample)
        $gaps = [];
        Order::whereNotNull('paid_at')->whereIn('email', $per->where('orders', '>=', 2)->keys()->take(2000))->orderBy('paid_at')->get(['email', 'paid_at'])->groupBy('email')
            ->each(function ($orders) use (&$gaps) {
                $dates = $orders->pluck('paid_at')->values();
                for ($i = 1; $i < $dates->count(); $i++) {
                    $gaps[] = $dates[$i - 1]->diffInDays($dates[$i]);
                }
            });

        return [
            'currency' => $currency,
            'new_vs_returning' => ['new' => $new, 'returning' => $returning],
            'repeat_purchase_rate_pct' => $total ? round($repeat / $total * 100, 1) : null,
            'avg_days_between_orders' => $gaps ? round(array_sum($gaps) / count($gaps), 1) : null,
            'average_ltv' => $total ? (int) round($per->sum('ltv') / $total) : 0,
            'top_customers' => $sorted->take(10)->all(),
            'segments' => ['vip' => count($vipEmails), 'at_risk' => $atRisk, 'one_time' => $per->where('orders', 1)->count(), 'total_buyers' => $total],
            'cohorts' => $this->cohorts(),
            'by_country' => $this->customersByCountry($p),
        ];
    }

    private function customersByCountry(array $p): array
    {
        $counts = [];
        $this->paid($p['from'], $p['to'])->get(['email', 'shipping_address'])->unique('email')->each(function ($o) use (&$counts) {
            $c = $o->shipping_address['country'] ?? '??';
            $counts[$c] = ($counts[$c] ?? 0) + 1;
        });
        arsort($counts);
        return array_slice($counts, 0, 15, true);
    }

    /** Monthly cohorts (month of first paid order): % of the cohort who ordered again k months later. */
    public function cohorts(int $months = 6): array
    {
        $start = now()->startOfMonth()->subMonths($months - 1);
        $firsts = Order::whereNotNull('paid_at')->groupBy('email')->selectRaw('email, MIN(paid_at) as first_paid')->havingRaw('MIN(paid_at) >= ?', [$start])->limit(20000)->pluck('first_paid', 'email');
        if ($firsts->isEmpty()) {
            return [];
        }
        $orders = Order::whereNotNull('paid_at')->whereIn('email', $firsts->keys())->get(['email', 'paid_at']);
        $cohortSizes = [];
        $active = [];
        foreach ($firsts as $email => $first) {
            $c = Carbon::parse($first)->startOfMonth()->format('Y-m');
            $cohortSizes[$c] = ($cohortSizes[$c] ?? 0) + 1;
        }
        foreach ($orders as $o) {
            $c = Carbon::parse($firsts[$o->email])->startOfMonth();
            $k = (int) $c->diffInMonths($o->paid_at->copy()->startOfMonth());
            $active[$c->format('Y-m')][$k][$o->email] = true;
        }
        ksort($cohortSizes);
        $out = [];
        foreach ($cohortSizes as $cohort => $size) {
            $row = ['cohort' => $cohort, 'customers' => $size, 'retention_pct' => []];
            $maxK = (int) Carbon::parse($cohort.'-01')->diffInMonths(now()->startOfMonth());
            for ($k = 0; $k <= min($maxK, $months - 1); $k++) {
                $row['retention_pct'][] = round(count($active[$cohort][$k] ?? []) / $size * 100, 1);
            }
            $out[] = $row;
        }
        return $out;
    }

    // ------------------------------------------------------------------ traffic, funnel, journey

    public function traffic(array $p, string $currency): array
    {
        $between = fn () => Visit::query()->whereBetween('started_at', [$p['from'], $p['to']]);
        $group = fn (string $col) => $between()->selectRaw("COALESCE($col,'(none)') as k, COUNT(*) as sessions")->groupBy(DB::raw("COALESCE($col,'(none)')"))->orderByDesc('sessions')->limit(15)->get();

        $revenue = DB::table('orders')->join('visits', 'visits.session_id', '=', 'orders.session_id')->whereNotNull('orders.paid_at')
            ->whereBetween('orders.paid_at', [$p['from'], $p['to']])->whereNotIn('orders.status', ['cancelled', 'failed'])
            ->selectRaw('visits.source as k, orders.currency as cur, COUNT(*) as orders, SUM(orders.total) as gross')->groupBy('visits.source', 'orders.currency')->get()
            ->groupBy('k')->map(fn ($g, $k) => ['source' => $k, 'orders' => (int) $g->sum('orders'), 'revenue' => $g->sum(fn ($r) => $this->conv((int) $r->gross, $r->cur, $currency))])->sortByDesc('revenue')->values();

        $daily = $between()->selectRaw('DATE(started_at) as d, COUNT(*) as s')->groupBy(DB::raw('DATE(started_at)'))->pluck('s', 'd');
        $labels = [];
        $series = [];
        foreach (CarbonPeriod::create($p['from']->copy()->startOfDay(), $p['to']->copy()->startOfDay()) as $d) {
            $labels[] = $d->toDateString();
            $series[] = (int) ($daily[$d->toDateString()] ?? 0);
        }
        $prevTotal = $p['prev_from'] ? Visit::whereBetween('started_at', [$p['prev_from'], $p['prev_to']])->count() : null;
        $total = $between()->count();

        $searches = AnalyticsEvent::where('type', 'search')->whereBetween('created_at', [$p['from'], $p['to']])->limit(20000)->get(['meta']);
        $terms = [];
        $zero = [];
        foreach ($searches as $s) {
            $q = strtolower($s->meta['q'] ?? '');
            if ($q === '') {
                continue;
            }
            $terms[$q] = ($terms[$q] ?? 0) + 1;
            if (($s->meta['results'] ?? 1) == 0) {
                $zero[$q] = ($zero[$q] ?? 0) + 1;
            }
        }
        arsort($terms);
        arsort($zero);

        return [
            'sessions' => ['total' => $total, 'previous' => $prevTotal, 'delta_pct' => $prevTotal === null ? null : $this->delta($total, $prevTotal), 'series' => ['labels' => $labels, 'values' => $series]],
            'by_source' => $group('source'), 'by_medium' => $group('medium'), 'by_campaign' => $group('campaign'),
            'by_device' => $group('device'), 'by_country' => $group('country'), 'landing_pages' => $group('landing_path'),
            'revenue_by_source' => $revenue, 'top_searches' => array_slice($terms, 0, 15, true), 'zero_result_searches' => array_slice($zero, 0, 15, true),
        ];
    }

    public function funnel(array $p, ?string $splitBy = null): array
    {
        $stages = ['product_view', 'add_to_cart', 'checkout_start', 'payment_submitted', 'purchase'];
        $build = function (?string $col, ?string $val) use ($p, $stages) {
            $visits = Visit::whereBetween('started_at', [$p['from'], $p['to']])->when($col, fn ($q) => $q->where($col, $val))->count();
            $q = AnalyticsEvent::query()->whereBetween('events.created_at', [$p['from'], $p['to']])->whereIn('events.type', $stages);
            if ($col) {
                $q->join('visits', 'visits.session_id', '=', 'events.session_id')->where('visits.'.$col, $val);
            }
            $counts = $q->selectRaw('events.type as t, COUNT(DISTINCT events.session_id) as c')->groupBy('events.type')->pluck('c', 't');
            $rows = [['stage' => 'sessions', 'count' => $visits, 'pct_of_previous' => null, 'pct_of_sessions' => 100.0]];
            $prev = $visits;
            foreach ($stages as $s) {
                $c = (int) ($counts[$s] ?? 0);
                $rows[] = ['stage' => $s, 'count' => $c, 'pct_of_previous' => $prev ? round($c / $prev * 100, 1) : null, 'pct_of_sessions' => $visits ? round($c / $visits * 100, 1) : null, 'drop_off' => max(0, $prev - $c)];
                $prev = $c;
            }
            return $rows;
        };

        $out = ['overall' => $build(null, null)];
        $abandoned = DB::table('carts')->join('cart_items', 'cart_items.cart_id', '=', 'carts.id')->whereNull('carts.converted_order_id')->whereBetween('carts.last_activity_at', [$p['from'], $p['to']])
            ->selectRaw('COUNT(DISTINCT carts.id) as n')->value('n');
        $out['abandoned_carts'] = (int) $abandoned;

        if ($splitBy === 'device' || $splitBy === 'source') {
            $col = $splitBy === 'device' ? 'device' : 'source';
            $values = Visit::whereBetween('started_at', [$p['from'], $p['to']])->whereNotNull($col)->groupBy($col)->orderByRaw('COUNT(*) DESC')->limit(6)->pluck($col);
            foreach ($values as $v) {
                $out['split'][$v] = $build($col, $v);
            }
        }
        return $out;
    }

    /** One customer's story: visits, key events, orders, chats - newest first. */
    public function journey(User $user): array
    {
        $items = collect();
        Visit::where('user_id', $user->id)->latest('started_at')->limit(50)->get()->each(fn ($v) => $items->push(['at' => $v->started_at, 'type' => 'visit', 'detail' => "Visit from {$v->source}".($v->campaign ? " ({$v->campaign})" : '').", landed on {$v->landing_path}"]));
        AnalyticsEvent::where('user_id', $user->id)->whereIn('type', ['add_to_cart', 'checkout_start', 'search'])->latest('created_at')->limit(80)->get()->each(fn ($e) => $items->push(['at' => $e->created_at, 'type' => $e->type, 'detail' => $e->type === 'search' ? 'Searched: '.($e->meta['q'] ?? '') : ($e->path ?? '')]));
        Order::where(fn ($q) => $q->where('user_id', $user->id)->orWhere('email', $user->email))->latest('id')->limit(30)->get()->each(fn ($o) => $items->push(['at' => $o->placed_at, 'type' => 'order', 'detail' => "Order {$o->number} ({$o->status}, {$o->payment_status})"]));
        Conversation::where('user_id', $user->id)->latest('id')->limit(10)->get()->each(fn ($c) => $items->push(['at' => $c->created_at, 'type' => 'chat', 'detail' => 'Support: '.$c->subject]));
        return $items->filter(fn ($i) => $i['at'])->sortByDesc('at')->values()->take(150)->all();
    }

    // ------------------------------------------------------------------ payments, shipping, support, marketing

    public function payments(array $p, string $currency): array
    {
        $byMethod = Payment::whereBetween('created_at', [$p['from'], $p['to']])->selectRaw('method_code, status, COUNT(*) as c')->groupBy('method_code', 'status')->get()->groupBy('method_code')
            ->map(function ($g, $method) {
                $total = $g->sum('c');
                $paid = (int) $g->where('status', 'paid')->sum('c');
                $failed = (int) $g->whereIn('status', ['failed', 'rejected', 'abandoned'])->sum('c');
                return ['method' => $method, 'attempts' => (int) $total, 'paid' => $paid, 'failed_or_abandoned' => $failed, 'success_rate_pct' => $total ? round($paid / $total * 100, 1) : null];
            })->values();

        $hours = [];
        Payment::whereIn('method_code', ['bank_transfer', 'manual'])->where('status', 'paid')->whereBetween('paid_at', [$p['from'], $p['to']])->limit(5000)->get(['created_at', 'paid_at'])
            ->each(function ($x) use (&$hours) {
                $hours[] = $x->created_at->diffInMinutes($x->paid_at) / 60;
            });
        $refunds = DB::table('refunds')->join('orders', 'orders.id', '=', 'refunds.order_id')->whereBetween('refunds.created_at', [$p['from'], $p['to']])->selectRaw('orders.currency as cur, COUNT(*) as n, SUM(refunds.amount) as amt')->groupBy('orders.currency')->get();

        return [
            'currency' => $currency, 'by_method' => $byMethod,
            'avg_transfer_verification_hours' => $hours ? round(array_sum($hours) / count($hours), 1) : null,
            'refunds' => ['count' => (int) $refunds->sum('n'), 'amount' => $refunds->sum(fn ($r) => $this->conv((int) $r->amt, $r->cur, $currency))],
        ];
    }

    public function shipping(array $p, string $currency): array
    {
        $days = [];
        Shipment::where('status', 'delivered')->whereBetween('delivered_at', [$p['from'], $p['to']])->whereNotNull('shipped_at')->limit(5000)->get(['carrier', 'shipped_at', 'delivered_at'])
            ->each(function ($s) use (&$days) {
                $days[$s->carrier ?: 'unknown'][] = $s->shipped_at->diffInHours($s->delivered_at) / 24;
            });
        $carriers = collect($days)->map(fn ($d, $c) => ['carrier' => $c, 'avg_days' => round(array_sum($d) / count($d), 1), 'deliveries' => count($d)])->values();

        $charged = $this->paid($p['from'], $p['to'])->selectRaw('currency, SUM(shipping_total) as s')->groupBy('currency')->get()->sum(fn ($r) => $this->conv((int) $r->s, $r->currency, $currency));
        $cost = Shipment::whereBetween('shipped_at', [$p['from'], $p['to']])->join('orders', 'orders.id', '=', 'shipments.order_id')->selectRaw('orders.currency as cur, SUM(shipments.cost) as c')->groupBy('orders.currency')->get()
            ->sum(fn ($r) => $this->conv((int) $r->c, $r->cur, $currency));

        return ['currency' => $currency, 'carriers' => $carriers, 'shipping_charged' => $charged, 'shipping_cost' => $cost, 'shipping_margin' => $charged - $cost];
    }

    public function support(array $p): array
    {
        $convs = Conversation::whereBetween('created_at', [$p['from'], $p['to']])->limit(5000)->get(['created_at', 'first_response_at', 'resolved_at']);
        $first = $convs->filter(fn ($c) => $c->first_response_at)->map(fn ($c) => $c->created_at->diffInMinutes($c->first_response_at));
        $resolve = $convs->filter(fn ($c) => $c->resolved_at)->map(fn ($c) => $c->created_at->diffInMinutes($c->resolved_at));
        $daily = Conversation::whereBetween('created_at', [$p['from'], $p['to']])->selectRaw('DATE(created_at) as d, COUNT(*) as c')->groupBy(DB::raw('DATE(created_at)'))->pluck('c', 'd');
        return [
            'conversations' => $convs->count(), 'resolved' => $resolve->count(),
            'avg_first_response_minutes' => $first->isEmpty() ? null : round($first->avg(), 1),
            'avg_resolution_minutes' => $resolve->isEmpty() ? null : round($resolve->avg(), 1),
            'per_day' => $daily,
        ];
    }

    public function marketing(array $p, string $currency): array
    {
        $disc = DiscountRedemption::query()->join('discounts', 'discounts.id', '=', 'discount_redemptions.discount_id')->join('orders', 'orders.id', '=', 'discount_redemptions.order_id')
            ->whereNotNull('orders.paid_at')->whereBetween('orders.paid_at', [$p['from'], $p['to']])
            ->selectRaw('discounts.id as id, discounts.name as name, discounts.code as code, orders.currency as cur, COUNT(*) as redemptions, SUM(discount_redemptions.amount) as discount_given, SUM(orders.total) as revenue')
            ->groupBy('discounts.id', 'discounts.name', 'discounts.code', 'orders.currency')->get()
            ->groupBy('id')->map(fn ($g) => ['discount' => $g->first()->name, 'code' => $g->first()->code, 'redemptions' => (int) $g->sum('redemptions'),
                'discount_given' => $g->sum(fn ($r) => $this->conv((int) $r->discount_given, $r->cur, $currency)), 'revenue_influenced' => $g->sum(fn ($r) => $this->conv((int) $r->revenue, $r->cur, $currency))])->sortByDesc('revenue_influenced')->values();

        // blog -> purchase attribution: sessions that read a post and later bought
        $posts = AnalyticsEvent::where('type', 'page_view')->where('path', 'like', '/blog/%')->whereBetween('created_at', [$p['from'], $p['to']])->get(['session_id', 'path']);
        $bySession = [];
        foreach ($posts as $e) {
            $bySession[$e->session_id][] = trim(substr($e->path, 6), '/');
        }
        $attr = [];
        if ($bySession) {
            Order::whereNotNull('paid_at')->whereBetween('paid_at', [$p['from'], $p['to']])->whereIn('session_id', array_keys($bySession))->get(['session_id', 'total', 'currency'])
                ->each(function ($o) use ($bySession, &$attr, $currency) {
                    foreach (array_unique($bySession[$o->session_id]) as $slug) {
                        $attr[$slug]['orders'] = ($attr[$slug]['orders'] ?? 0) + 1;
                        $attr[$slug]['revenue'] = ($attr[$slug]['revenue'] ?? 0) + $this->conv($o->total, $o->currency, $currency);
                    }
                });
        }
        uasort($attr, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
        return ['currency' => $currency, 'discounts' => $disc, 'blog_attribution' => $attr];
    }
}
