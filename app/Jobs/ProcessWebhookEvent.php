<?php

namespace App\Jobs;

use App\Models\WebhookEvent;
use App\Services\Payments\PaymentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessWebhookEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public int $webhookEventId) {}

    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(PaymentService $payments): void
    {
        $event = WebhookEvent::find($this->webhookEventId);
        if ($event) {
            $payments->processWebhook($event);
        }
    }
}
