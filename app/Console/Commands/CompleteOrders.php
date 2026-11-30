<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Orders\OrderService;
use Illuminate\Console\Command;

class CompleteOrders extends Command
{
    protected $signature = 'shop:complete-orders';
    protected $description = 'Mark delivered orders as completed after the return window.';

    public function handle(OrderService $orders): int
    {
        $n = 0;
        Order::where('status', Order::DELIVERED)->where('delivered_at', '<=', now()->subDays(config('shop.completed_after_days')))->limit(500)->get()
            ->each(function ($o) use ($orders, &$n) {
                $orders->transition($o, Order::COMPLETED, null, 'Return window closed');
                $n++;
            });
        $this->info("Completed $n orders.");
        return self::SUCCESS;
    }
}
