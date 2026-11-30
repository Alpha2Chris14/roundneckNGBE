<?php

namespace App\Services\Orders;

use App\Events\OrderStatusChanged;
use App\Events\PaymentNeedsAttention;
use App\Events\PaymentReceived;
use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\InventoryService;
use App\Services\Discounts\DiscountService;
use Illuminate\Support\Facades\DB;

class OrderService
{
    /** Statuses that require the order to be paid first (unless an authorised override is used). */
    private const NEEDS_PAYMENT = [Order::CONFIRMED, Order::PROCESSING, Order::SHIPPED, Order::DELIVERED, Order::COMPLETED];

    public function __construct(private InventoryService $inventory, private DiscountService $discounts) {}

    public function log(Order $order, string $type, ?string $from, ?string $to, ?string $note = null, ?int $actorId = null, bool $visible = false, array $meta = []): OrderEvent
    {
        return OrderEvent::create([
            'order_id' => $order->id, 'actor_id' => $actorId ?? auth()->id(), 'type' => $type,
            'from_status' => $from, 'to_status' => $to, 'note' => $note,
            'visible_to_customer' => $visible, 'meta' => $meta ?: null,
        ]);
    }

    /** Public entry point used by admin/system. Enforces the state machine. */
    public function transition(Order $order, string $to, ?User $actor = null, ?string $note = null, bool $override = false): Order
    {
        return DB::transaction(function () use ($order, $to, $actor, $note, $override) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->status === $to) {
                return $order;
            }
            if (! in_array($to, Order::STATUSES, true)) {
                throw new BusinessRuleException("Unknown status '$to'.");
            }
            if ($order->isFinal()) {
                throw new BusinessRuleException("A {$order->status} order cannot change status.", 422, 'invalid_transition');
            }
            if (! $override && ! $order->canTransitionTo($to)) {
                throw new BusinessRuleException("Cannot move an order from {$order->status} to {$to}.", 422, 'invalid_transition');
            }
            if (! $override && in_array($to, self::NEEDS_PAYMENT, true) && $order->payment_status !== Order::PAID) {
                throw new BusinessRuleException('This order has not been paid yet.', 422, 'unpaid');
            }
            return $this->applyStatus($order, $to, $actor?->id, $note);
        });
    }

    /** Internal: no guards. Caller holds the row lock. */
    private function applyStatus(Order $order, string $to, ?int $actorId = null, ?string $note = null, bool $restock = true): Order
    {
        $from = $order->status;
        $updates = ['status' => $to];
        $now = now();
        match ($to) {
            Order::SHIPPED => $updates['shipped_at'] = $order->shipped_at ?? $now,
            Order::DELIVERED => $updates['delivered_at'] = $order->delivered_at ?? $now,
            Order::CANCELLED => $updates['cancelled_at'] = $now,
            Order::COMPLETED => $updates['completed_at'] = $now,
            default => null,
        };
        if ($to === Order::CANCELLED) {
            $updates['reserved_until'] = null;
        }
        $order->update($updates);

        if ($to === Order::CANCELLED) {
            $this->releaseStock($order, $restock);
            $this->discounts->release($order);
            Payment::where('order_id', $order->id)->whereIn('status', ['initiated', 'pending', 'pending_verification'])->update(['status' => 'abandoned']);
        }

        $this->log($order, 'status', $from, $to, $note, $actorId, true);
        DB::afterCommit(fn () => event(new OrderStatusChanged($order->fresh(), $from, $to)));

        return $order;
    }

    public function cancel(Order $order, ?string $reason = null, ?User $actor = null, bool $restock = true): Order
    {
        return DB::transaction(function () use ($order, $reason, $actor, $restock) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->status === Order::CANCELLED) {
                return $order;
            }
            if (! $order->canTransitionTo(Order::CANCELLED)) {
                throw new BusinessRuleException("A {$order->status} order cannot be cancelled. Create a return/refund instead.", 422, 'invalid_transition');
            }
            $order->update(['cancel_reason' => $reason]);
            return $this->applyStatus($order, Order::CANCELLED, $actor?->id, $reason, $restock);
        });
    }

    /** Unpaid => release reservation. Paid (stock already committed) => put it back on the shelf. */
    private function releaseStock(Order $order, bool $restock): void
    {
        foreach ($order->items()->with('variant.product')->get() as $item) {
            if (! $item->variant) {
                continue;
            }
            if ($order->paid_at === null) {
                $this->inventory->release($item->variant, $item->quantity);
            } elseif ($restock) {
                $qty = max(0, $item->quantity - $item->refunded_quantity);
                $this->inventory->restock($item->variant, $qty, 'return', "Order {$order->number} cancelled", null, 'order', $order->id);
            }
        }
    }

    /**
     * Payment accepted. Idempotent: calling twice for the same payment changes nothing the second time.
     * Partial payments leave the order pending with a balance due.
     */
    public function markPaid(Order $order, Payment $payment, ?int $amountReceived = null, ?User $actor = null): Order
    {
        return DB::transaction(function () use ($order, $payment, $amountReceived, $actor) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            $payment = Payment::lockForUpdate()->findOrFail($payment->id);
            if ($payment->status === 'paid') {
                return $order;
            }

            $received = $amountReceived ?? $payment->amount;
            $payment->update(['status' => 'paid', 'amount_received' => $received, 'paid_at' => now(), 'rejected_reason' => null, 'verified_by' => $actor?->id]);

            $paidSoFar = $order->amount_paid + $received;
            $fullyPaid = $paidSoFar >= $order->total;
            $firstTimePaid = $order->paid_at === null;

            $order->update([
                'amount_paid' => $paidSoFar,
                'payment_status' => $fullyPaid ? Order::PAID : Order::PARTIALLY_PAID,
                'paid_at' => $fullyPaid ? ($order->paid_at ?? now()) : $order->paid_at,
            ]);
            $this->log($order, 'payment', null, $order->payment_status, ($fullyPaid ? 'Payment received' : 'Partial payment received').' via '.$payment->method_code, $actor?->id, true, ['payment_id' => $payment->id, 'amount' => $received]);

            if ($order->status === Order::CANCELLED || $order->isFinal()) {
                $this->log($order, 'system', null, null, 'Payment arrived for a cancelled order. Refund or reopen it.', $actor?->id);
                DB::afterCommit(fn () => event(new PaymentNeedsAttention($order, $payment, 'payment_on_cancelled_order')));
                return $order;
            }

            if ($fullyPaid && $firstTimePaid) {
                foreach ($order->items()->with('variant.product')->get() as $item) {
                    if ($item->variant) {
                        $this->inventory->commit($item->variant, $item->quantity, $order->id);
                    }
                    if ($item->product_id) {
                        Product::where('id', $item->product_id)->increment('sold_count', $item->quantity);
                    }
                }
                $order->update(['reserved_until' => null]);
                if (in_array($order->status, [Order::PENDING, Order::FAILED, Order::ON_HOLD], true)) {
                    $this->applyStatus($order, Order::CONFIRMED, $actor?->id, 'Payment confirmed');
                }
            }

            DB::afterCommit(fn () => event(new PaymentReceived($order->fresh(), $payment->fresh())));
            return $order;
        });
    }

    public function recordPaymentFailure(Order $order, Payment $payment, string $reason): void
    {
        DB::transaction(function () use ($order, $payment, $reason) {
            $payment->update(['status' => 'failed', 'rejected_reason' => $reason]);
            $stillPending = Payment::where('order_id', $order->id)->whereIn('status', ['initiated', 'pending', 'pending_verification'])->exists();
            if (! $stillPending && $order->payment_status !== Order::PAID) {
                $order->update(['payment_status' => Order::PAYMENT_FAILED]);
            }
            $this->log($order, 'payment', null, Order::PAYMENT_FAILED, "Payment failed: $reason", null, true);
        });
    }
}
