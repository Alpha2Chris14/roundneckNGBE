<?php

namespace App\Contracts;

use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\VerifiedCharge;
use App\Services\Payments\WebhookResult;
use Illuminate\Http\Request;

/** One adapter per provider. Add Stripe/Flutterwave/PayPal by implementing this and registering in config/shop.php. */
interface PaymentGateway
{
    public function code(): string;

    /** Start a payment. Return data the frontend needs, e.g. ['authorization_url' => ..] or bank details. */
    public function initialize(Payment $payment, Order $order): array;

    /** Ask the provider for the truth about this payment. */
    public function verify(Payment $payment): VerifiedCharge;

    /** Validate signature + parse. Throw InvalidArgumentException on a bad signature. Null if the gateway has no webhooks. */
    public function parseWebhook(string $rawBody, Request $request): ?WebhookResult;

    /** @return array{status:string, reference:?string} status: processed|pending|manual */
    public function refund(Payment $payment, int $amount, ?string $reason = null): array;
}
