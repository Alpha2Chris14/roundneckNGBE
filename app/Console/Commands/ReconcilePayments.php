<?php

namespace App\Console\Commands;

use App\Services\Payments\PaymentService;
use Illuminate\Console\Command;

class ReconcilePayments extends Command
{
    protected $signature = 'shop:reconcile-payments';
    protected $description = 'Re-check provider-side payments still pending (covers missed webhooks).';

    public function handle(PaymentService $payments): int
    {
        $this->info('Settled '.$payments->reconcile().' payments.');
        return self::SUCCESS;
    }
}
