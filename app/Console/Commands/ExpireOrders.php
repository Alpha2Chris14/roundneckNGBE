<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Notifications\NotificationService;
use App\Services\Orders\OrderService;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ExpireOrders extends Command
{
    protected $signature = 'shop:expire-orders';
    protected $description = 'Release stock and cancel unpaid orders whose payment window has passed (with a reminder before bank-transfer orders expire).';

    public function handle(OrderService $orders, NotificationService $notify): int
    {
        // 1) reminder ~6h before a transfer order expires, if no proof was uploaded yet
        Order::where('status', Order::PENDING)->where('payment_method_code', 'bank_transfer')->where('payment_status', Order::PENDING_VERIFICATION)
            ->whereBetween('reserved_until', [now(), now()->addHours(6)])->whereDoesntHave('payments.proofs')->get()
            ->each(function (Order $o) use ($notify) {
                if (Cache::add("reminded:{$o->id}", 1, now()->addDay())) {
                    $notify->sendToCustomer('order.payment_reminder', $o->email, [
                        'name' => $o->shipping_address['first_name'] ?? 'there', 'order_number' => $o->number, 'total' => Money::format($o->total, $o->currency),
                        'track_url' => rtrim(config('shop.frontend_url'), '/').'/track/'.$o->number.'?token='.$o->getRawOriginal('public_token'),
                    ], $o->user);
                }
            });

        // 2) cancel expired unpaid orders (orders with proof awaiting an admin decision are left alone)
        $n = 0;
        Order::whereIn('status', [Order::PENDING, Order::FAILED])->whereNotIn('payment_status', [Order::PAID, Order::PARTIALLY_PAID])
            ->whereNotNull('reserved_until')->where('reserved_until', '<', now())
            ->whereDoesntHave('payments', fn ($p) => $p->whereHas('proofs')->where('status', 'pending_verification'))
            ->limit(500)->get()->each(function (Order $o) use ($orders, &$n) {
                $orders->cancel($o, 'Payment window expired');
                $n++;
            });
        $this->info("Expired $n orders.");
        return self::SUCCESS;
    }
}
