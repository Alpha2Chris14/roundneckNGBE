<?php

namespace App\Console\Commands;

use App\Notifications\AdminAlert;
use App\Services\Analytics\AnalyticsService;
use App\Services\Notifications\NotificationService;
use Illuminate\Console\Command;

class LowStockCheck extends Command
{
    protected $signature = 'shop:low-stock-check';
    protected $description = 'Daily digest alert for variants at or below their low-stock threshold.';

    public function handle(AnalyticsService $analytics, NotificationService $notify): int
    {
        $n = $analytics->needsAttention()['low_stock_variants'];
        if ($n > 0) {
            $notify->alertStaff('inventory.view', new AdminAlert('stock.digest', "$n variants are low on stock", null, '/inventory?low_only=1'));
        }
        $this->info("$n low-stock variants.");
        return self::SUCCESS;
    }
}
