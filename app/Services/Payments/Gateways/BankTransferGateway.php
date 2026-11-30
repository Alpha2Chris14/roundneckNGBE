<?php

namespace App\Services\Payments\Gateways;

use App\Contracts\PaymentGateway;
use App\Exceptions\BusinessRuleException;
use App\Models\BankAccount;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\VerifiedCharge;
use App\Services\Payments\WebhookResult;
use Illuminate\Http\Request;

/** Manual transfer: stays "pending verification" until an authorised admin approves or rejects it. */
class BankTransferGateway implements PaymentGateway
{
    public function code(): string
    {
        return 'bank_transfer';
    }

    public function initialize(Payment $payment, Order $order): array
    {
        $account = BankAccount::where('is_active', true)->where('currency', $payment->currency)
            ->when($order->shipping_address['country'] ?? null, fn ($q, $c) => $q->orderByRaw('CASE WHEN country = ? THEN 0 ELSE 1 END', [$c]))
            ->first();

        if (! $account) {
            throw new BusinessRuleException('Bank transfer is not available for this currency right now.');
        }

        $payment->update(['status' => 'pending_verification', 'bank_account_id' => $account->id]);

        return [
            'type' => 'bank_transfer',
            'reference' => $payment->reference,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'bank_name' => $account->bank_name,
            'account_name' => $account->account_name,
            'account_number' => $account->account_number,
            'instructions' => $account->instructions,
            'proof_upload' => true,
            'message' => 'Use your order reference as the transfer narration, then upload your proof of payment.',
        ];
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
        return ['status' => 'manual', 'reference' => null];   // money is returned outside the system
    }
}
