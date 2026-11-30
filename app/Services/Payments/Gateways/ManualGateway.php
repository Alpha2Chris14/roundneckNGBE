<?php

namespace App\Services\Payments\Gateways;

use App\Contracts\PaymentGateway;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\VerifiedCharge;
use App\Services\Payments\WebhookResult;
use Illuminate\Http\Request;

/** For staff-created orders (phone, WhatsApp, cash, POS). Staff mark it paid from the dashboard. */
class ManualGateway implements PaymentGateway
{
    public function code(): string
    {
        return 'manual';
    }

    public function initialize(Payment $payment, Order $order): array
    {
        $payment->update(['status' => 'pending_verification']);
        return ['type' => 'manual', 'reference' => $payment->reference, 'message' => 'Awaiting manual confirmation by staff.'];
    }

    public function verify(Payment $payment): VerifiedCharge
    {
        return new VerifiedCharge('pending', 0, $payment->currency, $payment->reference);
    }

    public function parseWebhook(string $rawBody, Request $request): ?WebhookResult
    {
        return null;
    }

    public function refund(Payment $payment, int $amount, ?string $reason = null): array
    {
        return ['status' => 'manual', 'reference' => null];
    }
}
