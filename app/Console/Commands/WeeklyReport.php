<?php

namespace App\Console\Commands;

use App\Mail\TemplatedMail;
use App\Models\Setting;
use App\Models\User;
use App\Services\Analytics\AnalyticsService;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class WeeklyReport extends Command
{
    protected $signature = 'shop:weekly-report';
    protected $description = 'Email the weekly sales summary to staff who can view analytics (if enabled in settings).';

    public function handle(AnalyticsService $a): int
    {
        if (! Setting::get('weekly_report_enabled', false)) {
            return self::SUCCESS;
        }
        $cur = config('shop.base_currency');
        $p = $a->period(now()->subDays(7)->toDateString(), now()->subDay()->toDateString(), 'previous_period');
        $s = $a->sales($p, 'day', $cur, false)['totals'];
        $fmt = fn ($v) => Money::format((int) $v, $cur);
        $arrow = fn ($d) => $d === null ? 'n/a' : ($d >= 0 ? '+' : '').$d.'%';
        $body = "Last 7 days\nOrders: {$s['current']['orders']} (".$arrow($s['delta_pct']['orders']).")\nGross sales: ".$fmt($s['current']['gross']).' ('.$arrow($s['delta_pct']['gross']).")\nNet sales: ".$fmt($s['current']['net'])."\nAverage order: ".$fmt($s['current']['aov']);
        foreach (User::where('type', 'staff')->where('status', 'active')->get()->filter(fn ($u) => $u->hasPermission('analytics.view')) as $u) {
            Mail::to($u->email)->queue(new TemplatedMail(config('shop.name').' weekly summary', $body));
        }
        return self::SUCCESS;
    }
}
