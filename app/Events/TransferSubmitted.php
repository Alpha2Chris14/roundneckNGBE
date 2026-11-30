<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TransferSubmitted
{
    use Dispatchable, SerializesModels;

    public function __construct(public \App\Models\Order $order, public \App\Models\Payment $payment) {}
}
