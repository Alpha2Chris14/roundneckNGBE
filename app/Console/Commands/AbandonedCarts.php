<?php

namespace App\Console\Commands;

use App\Events\AbandonedCartDetected;
use App\Models\Cart;
use Illuminate\Console\Command;

class AbandonedCarts extends Command
{
    protected $signature = 'shop:abandoned-carts';
    protected $description = 'Find carts with a captured email that were abandoned 2-48h ago and send one recovery email.';

    public function handle(): int
    {
        $n = 0;
        Cart::whereNotNull('email')->whereNull('converted_order_id')->whereNull('abandoned_notified_at')
            ->whereBetween('last_activity_at', [now()->subHours(48), now()->subHours(2)])->has('items')->limit(500)->get()
            ->each(function (Cart $c) use (&$n) {
                $c->update(['abandoned_notified_at' => now()]);
                event(new AbandonedCartDetected($c));
                $n++;
            });
        $this->info("Flagged $n abandoned carts.");
        return self::SUCCESS;
    }
}
