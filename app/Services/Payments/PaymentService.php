<?php

namespace App\Services\Payments;

use App\Events\PaymentNeedsAttention;
use App\Events\RefundIssued;
use App\Events\TransferRejected;
use App\Events\TransferSubmitted;
use App\Exceptions\BusinessRuleException;
use App\Jobs\ProcessWebhookEvent;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentProof;
use App\Models\Refund;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Catalog\InventoryService;
use App\Services\Orders\OrderService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class PaymentService
{
    public const OFFLINE = ['bank_transfer', 'manual'];

    public function __construct(
        private PaymentManager $gateways,
        private OrderService $orders,
        private InventoryService $inventory,
    ) {}

    /** Create the payment row (no external call, safe inside a DB transaction). */
    public function create(Order $order, PaymentMethod $method, ?int $amount = null): Payment
    {
        return Payment::create([
            'order_id' => $order->id,
            'method_code' => $method->code,
            'reference' => $order->number.'-'.strtoupper(Str::random(6)),
            'status' => 'initiated',
            'amount' => $amount ?? $order->balanceDue(),
            'currency' => $order->currency,
            'fee' => $this->fee($method, $amount ?? $order->balanceDue()),
            'expires_at' => $order->reserved_until,
        ]);
    }

    /** Talk to the provider. Call AFTER the order transaction has committed. */
    public function initialize(Payment $payment, Order $order): array
    {
        $gateway = $this->gateways->gateway($payment->method_code);
        $data = $gateway->initialize($payment, $order);

        if (in_array($payment->method_code, self::OFFLINE, true)) {
            $order->update(['payment_status' => Order::PENDING_VERIFICATION]);
        }
        return $data;
    }

    private function fee(PaymentMethod $m, int $amount): int
    {
        return (int) round($amount * $m->fee_percent_bps / 10000) + (int) $m->fee_fixed;
    }

    // ---------------------------------------------------------------- webhooks

    /** @throws InvalidArgumentException on a bad signature */
    public function receiveWebhook(string $provider, string $rawBody, Request $request): ?WebhookEvent
    {
        $gateway = $this->gateways->gateway($provider);
        $result = $gateway->parseWebhook($rawBody, $request);   // verifies signature
        if (! $result) {
            return null;
        }
        try {
            $event = WebhookEvent::create([
                'provider' => $provider, 'event_id' => $result->eventId, 'event_type' => $result->type,
                'payload' => $result->payload, 'signature_valid' => true,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;   // replay: already stored, nothing to do
        }
        ProcessWebhookEvent::dispatch($event->id);
        return $event;
    }

    public function processWebhook(WebhookEvent $event): void
    {
        if ($event->processed_at) {
            return;
        }
        try {
            $type = $event->event_type;
            $reference = $event->payload['data']['reference'] ?? null;

            if ($type === 'charge.success' && $reference) {
                $payment = Payment::where('reference', $reference)->first();
                if (! $payment) {
                    $event->update(['error' => 'Unknown payment reference', 'processed_at' => now()]);
                    return;
                }
                // Never trust the webhook body for amounts: re-verify with the provider.
                $verified = $this->gateways->gateway($payment->method_code)->verify($payment);
                $this->settle($payment, $verified);
            } elseif (in_array($type, ['refund.processed', 'refund.failed'], true)) {
                Log::info('Refund webhook received', ['type' => $type]);
            }
            $event->update(['processed_at' => now(), 'error' => null]);
        } catch (Throwable $e) {
            $event->update(['error' => substr($e->getMessage(), 0, 1000)]);
            throw $e;   // let the queue retry
        }
    }

    /** Decide what a provider-verified charge means for a payment. */
    public function settle(Payment $payment, VerifiedCharge $verified): bool
    {
        $order = $payment->order;
        $payment->update(['provider_response' => $verified->raw ?: $payment->provider_response]);

        if ($verified->status === 'success') {
            if ($verified->amount < $payment->amount || ($verified->currency !== '' && $verified->currency !== $payment->currency)) {
                $payment->update(['status' => 'pending_verification']);
                $this->orders->log($order, 'system', null, null, 'Payment amount/currency mismatch. Needs manual review.');
                event(new PaymentNeedsAttention($order, $payment, 'amount_mismatch'));
                return false;
            }
            $this->orders->markPaid($order, $payment, $verified->amount);
            return true;
        }
        if ($verified->status === 'failed') {
            $this->orders->recordPaymentFailure($order, $payment, 'Declined by provider');
        } elseif ($verified->status === 'abandoned') {
            $payment->update(['status' => 'abandoned']);
        }
        return false;
    }

    /** Re-check provider-side payments that are still pending (missed webhooks). */
    public function reconcile(int $olderThanMinutes = 15): int
    {
        $fixed = 0;
        Payment::whereIn('status', ['initiated', 'pending'])->whereNotIn('method_code', self::OFFLINE)
            ->where('created_at', '<=', now()->subMinutes($olderThanMinutes))
            ->where('created_at', '>=', now()->subDay())
            ->with('order')->limit(200)->get()
            ->each(function (Payment $p) use (&$fixed) {
                try {
                    $v = $this->gateways->gateway($p->method_code)->verify($p);
                    if ($v->status !== 'pending' && $this->settle($p, $v)) {
                        $fixed++;
                    }
                } catch (Throwable $e) {
                    Log::warning('Reconcile failed', ['payment' => $p->id, 'error' => $e->getMessage()]);
                }
            });
        return $fixed;
    }

    // ---------------------------------------------------------------- bank transfer

    public function attachProof(Payment $payment, UploadedFile $file, array $meta): PaymentProof
    {
        if (! in_array($payment->method_code, self::OFFLINE, true) || ! in_array($payment->status, ['pending_verification', 'rejected'], true)) {
            throw new BusinessRuleException('Proof of payment cannot be added to this payment.');
        }
        $path = $file->store('payment-proofs/'.$payment->order_id, 'local');   // private disk, served only via signed URLs

        $proof = PaymentProof::create([
            'payment_id' => $payment->id, 'path' => $path, 'original_name' => Str::limit($file->getClientOriginalName(), 120, ''),
            'sender_name' => $meta['sender_name'] ?? null, 'amount' => $meta['amount'] ?? null,
            'paid_on' => $meta['paid_on'] ?? null, 'note' => $meta['note'] ?? null,
        ]);

        $payment->update(['status' => 'pending_verification', 'rejected_reason' => null]);
        $payment->order->update(['payment_status' => Order::PENDING_VERIFICATION]);
        $this->orders->log($payment->order, 'payment', null, Order::PENDING_VERIFICATION, 'Customer uploaded proof of payment', null, true);
        event(new TransferSubmitted($payment->order, $payment));
        return $proof;
    }

    public function approveTransfer(Payment $payment, User $admin, ?int $receivedAmount = null): Order
    {
        if (! in_array($payment->method_code, self::OFFLINE, true) || $payment->status !== 'pending_verification') {
            throw new BusinessRuleException('Only pending bank transfers can be approved.');
        }
        $received = $receivedAmount ?? $payment->amount;
        if ($received <= 0) {
            throw new BusinessRuleException('Received amount must be greater than zero.');
        }
        $order = $this->orders->markPaid($payment->order, $payment, $received, $admin);
        AuditLog::record('payment.transfer_approved', $payment, ['order' => $order->number, 'received' => $received], $admin->id);
        return $order;
    }

    public function rejectTransfer(Payment $payment, User $admin, string $reason): void
    {
        if (! in_array($payment->method_code, self::OFFLINE, true) || $payment->status !== 'pending_verification') {
            throw new BusinessRuleException('Only pending bank transfers can be rejected.');
        }
        DB::transaction(function () use ($payment, $admin, $reason) {
            $payment->update(['status' => 'rejected', 'rejected_reason' => $reason, 'verified_by' => $admin->id]);
            $payment->order->update(['payment_status' => Order::UNPAID]);
            $this->orders->log($payment->order, 'payment', null, Order::UNPAID, "Transfer rejected: $reason", $admin->id, true);
        });
        AuditLog::record('payment.transfer_rejected', $payment, ['reason' => $reason], $admin->id);
        event(new TransferRejected($payment->order, $payment));
    }

    // ---------------------------------------------------------------- refunds

    public function refund(Order $order, int $amount, ?string $reason, array $items, bool $restock, User $admin): Refund
    {
        $refundable = $order->amount_paid - $order->amount_refunded;
        if ($amount <= 0 || $amount > $refundable) {
            throw new BusinessRuleException("Refund must be between 1 and {$refundable} (minor units).");
        }
        $payment = Payment::where('order_id', $order->id)->where('status', 'paid')->latest('id')->first();
        if (! $payment) {
            throw new BusinessRuleException('This order has no paid payment to refund.');
        }

        $result = $this->gateways->gateway($payment->method_code)->refund($payment, $amount, $reason);

        return DB::transaction(function () use ($order, $payment, $amount, $reason, $items, $restock, $admin, $result) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            $refund = Refund::create([
                'order_id' => $order->id, 'payment_id' => $payment->id, 'amount' => $amount, 'reason' => $reason,
                'status' => $result['status'], 'provider_reference' => $result['reference'], 'items' => $items ?: null,
                'restock' => $restock, 'created_by' => $admin->id,
            ]);

            $total = $order->amount_refunded + $amount;
            $full = $total >= $order->amount_paid;
            $order->update([
                'amount_refunded' => $total,
                'payment_status' => $full ? Order::PAYMENT_REFUNDED : Order::PARTIALLY_REFUNDED,
            ]);

            foreach ($items as $row) {
                $item = $order->items()->with('variant.product')->find($row['order_item_id'] ?? 0);
                if (! $item) {
                    continue;
                }
                $qty = min((int) $row['quantity'], $item->quantity - $item->refunded_quantity);
                if ($qty <= 0) {
                    continue;
                }
                $item->increment('refunded_quantity', $qty);
                if ($restock && $item->variant) {
                    $this->inventory->restock($item->variant, $qty, 'return', "Refund on {$order->number}", $admin->id, 'order', $order->id);
                }
            }

            $this->orders->log($order, 'payment', null, $order->payment_status, 'Refund of '.$amount.' recorded'.($reason ? ": $reason" : ''), $admin->id, true, ['refund_id' => $refund->id]);

            if ($full && $order->canTransitionTo(Order::REFUNDED)) {
                $this->orders->transition($order, Order::REFUNDED, $admin, 'Fully refunded');
            }
            AuditLog::record('order.refund', $order, ['amount' => $amount, 'status' => $result['status']], $admin->id);
            DB::afterCommit(fn () => event(new RefundIssued($order, $refund)));
            return $refund;
        });
    }
}
