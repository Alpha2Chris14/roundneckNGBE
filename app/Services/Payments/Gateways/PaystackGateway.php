<?php

namespace App\Services\Payments\Gateways;

use App\Contracts\PaymentGateway;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\VerifiedCharge;
use App\Services\Payments\WebhookResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

class PaystackGateway implements PaymentGateway
{
    public function code(): string
    {
        return 'paystack';
    }

    private function http()
    {
        return Http::withToken((string) config('shop.paystack.secret'))
            ->baseUrl(config('shop.paystack.base_url'))->acceptJson()->timeout(15);
    }

    public function initialize(Payment $payment, Order $order): array
    {
        $res = $this->http()->post('/transaction/initialize', array_filter([
            'email' => $order->email,
            'amount' => $payment->amount,          // minor units (kobo/pesewas/cents) - same as our storage
            'currency' => $payment->currency,
            'reference' => $payment->reference,
            'callback_url' => config('shop.paystack.callback_url') ?: rtrim(config('shop.frontend_url'), '/').'/orders/'.$order->number,
            'metadata' => ['order_number' => $order->number, 'payment_id' => $payment->id],
        ]))->throw()->json();

        $data = $res['data'] ?? [];
        $payment->update([
            'status' => 'pending',
            'authorization_url' => $data['authorization_url'] ?? null,
            'provider_reference' => $data['access_code'] ?? null,
        ]);

        return [
            'type' => 'redirect',
            'authorization_url' => $data['authorization_url'] ?? null,
            'access_code' => $data['access_code'] ?? null,   // for the inline popup
            'reference' => $payment->reference,
        ];
    }

    public function verify(Payment $payment): VerifiedCharge
    {
        $res = $this->http()->get('/transaction/verify/'.urlencode($payment->reference))->throw()->json();
        $d = $res['data'] ?? [];
        $status = match ($d['status'] ?? '') {
            'success' => 'success',
            'failed' => 'failed',
            'abandoned' => 'abandoned',
            default => 'pending',
        };
        return new VerifiedCharge($status, (int) ($d['amount'] ?? 0), strtoupper($d['currency'] ?? ''), $d['reference'] ?? $payment->reference, $d);
    }

    public function parseWebhook(string $rawBody, Request $request): ?WebhookResult
    {
        $secret = (string) config('shop.paystack.secret');
        $signature = (string) $request->header('x-paystack-signature', '');
        if ($secret === '' || $signature === '' || ! hash_equals(hash_hmac('sha512', $rawBody, $secret), $signature)) {
            throw new InvalidArgumentException('Invalid webhook signature.');
        }
        $payload = json_decode($rawBody, true) ?: [];
        $type = $payload['event'] ?? 'unknown';
        $data = $payload['data'] ?? [];
        $reference = $data['reference'] ?? null;
        $eventId = $type.'|'.($data['id'] ?? $reference ?? sha1($rawBody));

        return new WebhookResult($eventId, $type, $reference, $payload);
    }

    public function refund(Payment $payment, int $amount, ?string $reason = null): array
    {
        $res = $this->http()->post('/refund', array_filter([
            'transaction' => $payment->reference,
            'amount' => $amount,
            'merchant_note' => $reason,
        ]))->throw()->json();

        return ['status' => ($res['status'] ?? false) ? 'processed' : 'pending', 'reference' => (string) ($res['data']['id'] ?? '')];
    }
}
