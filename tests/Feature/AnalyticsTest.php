<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    private const UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    private function paid(int $total, int $daysAgo = 0, string $email = 'a@example.com', int $refunded = 0, string $status = 'confirmed', ?int $cost = null): Order
    {
        $o = Order::create([
            'number' => 'SO-'.uniqid(), 'public_token' => bin2hex(random_bytes(16)), 'email' => $email, 'status' => $status, 'payment_status' => 'paid', 'currency' => 'NGN',
            'subtotal' => $total, 'total' => $total, 'amount_paid' => $total, 'amount_refunded' => $refunded, 'shipping_address' => ['country' => 'NG'],
            'placed_at' => now()->subDays($daysAgo), 'paid_at' => now()->subDays($daysAgo)->subMinute(), 'payment_method_code' => 'paystack',
        ]);
        OrderItem::create(['order_id' => $o->id, 'name' => 'Thing', 'sku' => 'T', 'unit_price' => $total, 'unit_cost' => $cost, 'quantity' => 1, 'total' => $total, 'options' => ['Size' => 'M']]);
        return $o;
    }

    private function range(int $days = 0): string
    {
        return 'from='.now()->subDays($days)->toDateString().'&to='.now()->toDateString().'&compare=none';
    }

    public function test_sales_numbers_reconcile_with_raw_orders(): void
    {
        $this->paid(100000);
        $this->paid(250000, 0, 'b@example.com', 50000);
        $this->paid(999999, 0, 'c@example.com', 0, 'cancelled');   // excluded
        Order::create(['number' => 'U1', 'public_token' => 'x', 'email' => 'z@example.com', 'status' => 'pending', 'payment_status' => 'unpaid', 'currency' => 'NGN', 'subtotal' => 5, 'total' => 5, 'shipping_address' => ['country' => 'NG'], 'placed_at' => now()]);   // unpaid

        $res = $this->actingAsUser($this->owner())->getJson('/api/v1/admin/analytics/sales?'.$this->range(2))->assertOk();
        $t = $res->json('data.totals.current');
        $this->assertSame(2, $t['orders']);
        $this->assertSame(350000, $t['gross']);
        $this->assertSame(50000, $t['refunds']);
        $this->assertSame(300000, $t['net']);
        $this->assertSame(175000, $t['aov']);
        $this->assertCount(3, $res->json('data.series.labels'));
        $this->assertSame(350000, array_sum($res->json('data.series.current.gross')));   // chart adds up to the headline number
        $this->assertNull($res->json('data.series.previous'));
    }

    public function test_comparison_with_previous_period_reports_deltas(): void
    {
        $this->paid(100000, 0);
        $this->paid(50000, 10);    // previous window (days 7-13 ago)
        $this->paid(100000, 8);    // previous window
        $q = 'from='.now()->subDays(6)->toDateString().'&to='.now()->toDateString().'&compare=previous_period';
        $res = $this->actingAsUser($this->owner())->getJson("/api/v1/admin/analytics/sales?$q")->assertOk();
        $this->assertSame(100000, $res->json('data.totals.current.gross'));
        $this->assertSame(150000, $res->json('data.totals.previous.gross'));
        $this->assertSame(-33.3, (float) $res->json('data.totals.delta_pct.gross'));
        $this->assertCount(7, $res->json('data.series.previous.gross'));        // aligned series for overlay charts
    }

    public function test_weekly_and_monthly_grouping_keep_totals(): void
    {
        $this->paid(100000, 0);
        $this->paid(200000, 20);
        foreach (['week', 'month'] as $g) {
            $res = $this->actingAsUser($this->owner())->getJson('/api/v1/admin/analytics/sales?from='.now()->subDays(40)->toDateString().'&to='.now()->toDateString()."&compare=none&group=$g")->assertOk();
            $this->assertSame(300000, array_sum($res->json('data.series.current.gross')));
        }
    }

    public function test_profit_requires_its_own_permission(): void
    {
        $this->paid(100000, 0, 'a@example.com', 0, 'confirmed', 40000);
        $res = $this->actingAsUser($this->owner())->getJson('/api/v1/admin/analytics/sales?'.$this->range())->assertOk();
        $this->assertSame(60000, $res->json('data.profit.current.profit'));
        $this->assertSame(60.0, (float) $res->json('data.profit.current.margin_pct'));

        $analyst = $this->staff(['analytics.view'], 'an@example.com');
        $res = $this->actingAsUser($analyst)->getJson('/api/v1/admin/analytics/sales?'.$this->range())->assertOk();
        $this->assertNull($res->json('data.profit'));
        $this->assertStringNotContainsString('unit_cost', $res->getContent());
    }

    public function test_analytics_need_permission(): void
    {
        $this->actingAsUser($this->staff(['orders.view']))->getJson('/api/v1/admin/analytics/overview')->assertStatus(403);
        $this->actingAsUser($this->staff(['analytics.view'], 'v@example.com'))->getJson('/api/v1/admin/analytics/overview')->assertOk();
        $this->getJson('/api/v1/admin/analytics/export/sales')->assertStatus(403);
    }

    public function test_overview_compares_today_and_lists_what_needs_attention(): void
    {
        $this->paid(100000, 0);
        $this->paid(50000, 1);
        $o = $this->paid(10000, 0, 'p@example.com', 0, 'pending');
        Payment::create(['order_id' => $o->id, 'method_code' => 'bank_transfer', 'reference' => 'R1', 'status' => 'pending_verification', 'amount' => 10000, 'currency' => 'NGN']);

        $d = $this->actingAsUser($this->owner())->getJson('/api/v1/admin/analytics/overview')->assertOk()->json('data');
        $this->assertSame(2, $d['today']['orders']);
        $this->assertSame(110000, $d['today']['gross']);
        $this->assertSame(120.0, (float) $d['vs_yesterday']['gross']);   // 110k vs 50k
        $this->assertSame(1, $d['needs_attention']['pending_transfers']);
        $this->assertSame(2, $d['needs_attention']['orders_to_fulfil']);   // the two confirmed orders; the pending one is not ready to ship
        $this->assertCount(7, $d['last_7_days']['labels']);
    }

    public function test_breakdowns_and_product_reports(): void
    {
        $this->paid(100000);
        $this->paid(100000, 0, 'b@example.com');
        $owner = $this->owner();
        $this->actingAsUser($owner);
        $c = $this->getJson('/api/v1/admin/analytics/sales/breakdown?by=country&'.$this->range())->assertOk()->json('data.data');
        $this->assertSame('NG', $c[0]['key']);
        $this->assertSame(200000, $c[0]['gross']);
        $m = $this->getJson('/api/v1/admin/analytics/sales/breakdown?by=payment_method&'.$this->range())->json('data.data');
        $this->assertSame('paystack', $m[0]['key']);
        $p = $this->getJson('/api/v1/admin/analytics/products?'.$this->range())->assertOk()->json('data');
        $this->assertSame(['M' => 2], $p['option_performance']['Size']);
        $this->getJson('/api/v1/admin/analytics/sales/breakdown?by=bogus')->assertStatus(422);
    }

    public function test_customers_new_vs_returning_and_segments(): void
    {
        $this->paid(100000, 40, 'old@example.com');           // first order long ago
        $this->paid(100000, 0, 'old@example.com');            // comes back today: returning
        $this->paid(100000, 0, 'fresh@example.com');          // new
        $d = $this->actingAsUser($this->owner())->getJson('/api/v1/admin/analytics/customers?'.$this->range(5))->assertOk()->json('data');
        $this->assertSame(1, $d['new_vs_returning']['new']);
        $this->assertSame(1, $d['new_vs_returning']['returning']);
        $this->assertSame(50.0, (float) $d['repeat_purchase_rate_pct']);
        $this->assertSame(2, $d['segments']['total_buyers']);
    }

    public function test_tracking_endpoint_builds_traffic_and_funnel_reports(): void
    {
        $h = ['User-Agent' => self::UA];
        $events = [
            ['s1', 'page_view', ['utm_source' => 'instagram', 'utm_campaign' => 'launch']],
            ['s1', 'product_view', []], ['s1', 'add_to_cart', []], ['s1', 'checkout_start', []],
            ['s2', 'page_view', ['referrer' => 'https://www.google.com/search']], ['s2', 'product_view', []], ['s2', 'add_to_cart', []],
            ['s3', 'page_view', []],
        ];
        foreach ($events as [$sid, $type, $extra]) {
            $this->withHeaders($h)->postJson('/api/v1/t', ['session_id' => $sid.'-abcdefgh', 'type' => $type, 'path' => '/p/x'] + $extra)->assertNoContent();
        }
        $this->assertSame(3, \App\Models\Visit::count());
        $this->assertSame('instagram', \App\Models\Visit::where('session_id', 's1-abcdefgh')->value('source'));
        $this->assertSame('www.google.com', \App\Models\Visit::where('session_id', 's2-abcdefgh')->value('source'));
        $this->assertSame('direct', \App\Models\Visit::where('session_id', 's3-abcdefgh')->value('source'));

        $owner = $this->owner();
        $f = $this->actingAsUser($owner)->getJson('/api/v1/admin/analytics/funnel?'.$this->range())->assertOk()->json('data.overall');
        $by = collect($f)->keyBy('stage');
        $this->assertSame(3, $by['sessions']['count']);
        $this->assertSame(2, $by['product_view']['count']);
        $this->assertSame(2, $by['add_to_cart']['count']);
        $this->assertSame(1, $by['checkout_start']['count']);
        $this->assertSame(1, $by['product_view']['drop_off']);     // 3 sessions -> 2 viewed a product
        $this->assertSame(1, $by['checkout_start']['drop_off']);   // 2 added to cart -> 1 started checkout
        $t = $this->getJson('/api/v1/admin/analytics/traffic?'.$this->range())->assertOk()->json('data');
        $this->assertSame(3, $t['sessions']['total']);
    }

    public function test_tracking_respects_privacy_signals_and_ignores_bots(): void
    {
        $body = ['session_id' => 'privacy-abcdef', 'type' => 'page_view'];
        $this->withHeaders(['User-Agent' => self::UA, 'DNT' => '1'])->postJson('/api/v1/t', $body)->assertNoContent();
        $this->withHeaders(['User-Agent' => self::UA, 'Sec-GPC' => '1'])->postJson('/api/v1/t', $body)->assertNoContent();
        $this->withHeaders(['User-Agent' => self::UA, 'X-Consent' => 'denied'])->postJson('/api/v1/t', $body)->assertNoContent();
        $this->withHeaders(['User-Agent' => 'Googlebot/2.1'])->postJson('/api/v1/t', $body)->assertNoContent();
        $this->assertSame(0, \App\Models\Visit::count());
        $this->assertSame(0, \App\Models\AnalyticsEvent::count());
    }

    public function test_tracking_validates_input(): void
    {
        $h = ['User-Agent' => self::UA];
        $this->withHeaders($h)->postJson('/api/v1/t', ['session_id' => 'short', 'type' => 'page_view'])->assertStatus(422);
        $this->withHeaders($h)->postJson('/api/v1/t', ['session_id' => 'valid-session-1', 'type' => 'drop_tables'])->assertStatus(422);
        $this->withHeaders($h)->postJson('/api/v1/t', ['session_id' => "bad session'; --", 'type' => 'page_view'])->assertStatus(422);
    }

    public function test_definitions_endpoint_documents_every_metric(): void
    {
        $d = $this->actingAsUser($this->staff(['analytics.view']))->getJson('/api/v1/admin/analytics/definitions')->assertOk()->json('data');
        foreach (['sales', 'net_sales', 'aov', 'conversion_rate', 'new_customer', 'days_of_stock_left'] as $k) {
            $this->assertArrayHasKey($k, $d);
        }
    }

    public function test_csv_export_is_permissioned_and_audited(): void
    {
        $this->paid(100000);
        $this->actingAsUser($this->staff(['analytics.view'], 'x@example.com'))->get('/api/v1/admin/analytics/export/sales?'.$this->range(), ['Accept' => 'application/json'])->assertStatus(403);
        $res = $this->actingAsUser($this->staff(['analytics.view', 'analytics.export'], 'y@example.com'))->get('/api/v1/admin/analytics/export/sales?'.$this->range());
        $res->assertOk();
        $this->assertStringContainsString('date,orders,gross,net', $res->streamedContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'analytics.exported']);
    }
}
