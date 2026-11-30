<?php

namespace App\Listeners;

use App\Events\AbandonedCartDetected;
use App\Events\ConversationStarted;
use App\Events\OrderPlaced;
use App\Events\OrderStatusChanged;
use App\Events\PaymentNeedsAttention;
use App\Events\PaymentReceived;
use App\Events\RefundIssued;
use App\Events\ReviewSubmitted;
use App\Events\ShipmentCreated;
use App\Events\StockLow;
use App\Events\TransferRejected;
use App\Events\TransferSubmitted;
use App\Models\AnalyticsEvent;
use App\Models\Order;
use App\Notifications\AdminAlert;
use App\Services\Catalog\PricingService;
use App\Services\Notifications\NotificationService;
use App\Support\Money;
use Illuminate\Events\Dispatcher;

class NotificationSubscriber
{
    public function __construct(private NotificationService $notify, private PricingService $pricing) {}

    public function subscribe(Dispatcher $events): array
    {
        return [
            OrderPlaced::class => 'onOrderPlaced',
            PaymentReceived::class => 'onPaymentReceived',
            OrderStatusChanged::class => 'onStatusChanged',
            ShipmentCreated::class => 'onShipment',
            TransferSubmitted::class => 'onTransferSubmitted',
            TransferRejected::class => 'onTransferRejected',
            PaymentNeedsAttention::class => 'onPaymentNeedsAttention',
            RefundIssued::class => 'onRefund',
            StockLow::class => 'onStockLow',
            ReviewSubmitted::class => 'onReview',
            ConversationStarted::class => 'onConversation',
            AbandonedCartDetected::class => 'onAbandonedCart',
        ];
    }

    private function vars(Order $o, array $extra = []): array
    {
        return $extra + [
            'name' => $o->shipping_address['first_name'] ?? 'there',
            'order_number' => $o->number,
            'total' => Money::format($o->total, $o->currency, $this->pricing->decimals($o->currency)),
            'track_url' => rtrim(config('shop.frontend_url'), '/').'/track/'.$o->number.'?token='.$o->public_token,
        ];
    }

    public function onOrderPlaced(OrderPlaced $e): void
    {
        $payment = $e->order->payments()->latest('id')->with('bankAccount')->first();
        $instructions = '';
        if ($payment?->method_code === 'bank_transfer' && $payment->bankAccount) {
            $b = $payment->bankAccount;
            $instructions = "Please transfer {$this->vars($e->order)['total']} to:\n{$b->bank_name}\n{$b->account_name}\n{$b->account_number}\nReference: {$payment->reference}\nThen upload your proof of payment from your order page.\n";
        }
        $this->notify->sendToCustomer('order.placed', $e->order->email, $this->vars($e->order, ['payment_instructions' => $instructions]), $e->order->user);
        $this->notify->alertStaff('orders.view', new AdminAlert('order.new', "New order {$e->order->number}", $this->vars($e->order)['total'], "/orders/{$e->order->id}"));
    }

    public function onPaymentReceived(PaymentReceived $e): void
    {
        $this->notify->sendToCustomer('order.payment_received', $e->order->email, $this->vars($e->order), $e->order->user);
        AnalyticsEvent::create([
            'session_id' => $e->order->session_id ?: 'server-'.$e->order->id, 'user_id' => $e->order->user_id,
            'type' => 'purchase', 'order_id' => $e->order->id, 'meta' => ['total' => $e->order->total, 'currency' => $e->order->currency],
            'created_at' => now(),
        ]);
    }

    public function onStatusChanged(OrderStatusChanged $e): void
    {
        $key = match ($e->to) {
            Order::PROCESSING => 'order.processing',
            Order::DELIVERED => 'order.delivered',
            Order::CANCELLED => 'order.cancelled',
            Order::SHIPPED => $e->order->shipments()->exists() ? null : 'order.shipped',
            default => null,
        };
        if ($key) {
            $this->notify->sendToCustomer($key, $e->order->email, $this->vars($e->order, ['reason' => $e->order->cancel_reason ?? '', 'carrier' => '', 'tracking_number' => '']), $e->order->user);
        }
    }

    public function onShipment(ShipmentCreated $e): void
    {
        $o = $e->shipment->order;
        $this->notify->sendToCustomer('order.shipped', $o->email, $this->vars($o, [
            'carrier' => $e->shipment->carrier ?? '-', 'tracking_number' => $e->shipment->tracking_number ?? '-',
            'track_url' => $e->shipment->tracking_url ?: $this->vars($o)['track_url'],
        ]), $o->user);
    }

    public function onTransferSubmitted(TransferSubmitted $e): void
    {
        $this->notify->alertStaff('payments.verify_transfer', new AdminAlert('payment.transfer', "Transfer to verify: {$e->order->number}", $this->vars($e->order)['total'], "/payments/pending-transfers"));
    }

    public function onTransferRejected(TransferRejected $e): void
    {
        $this->notify->sendToCustomer('order.transfer_rejected', $e->order->email, $this->vars($e->order, ['reason' => $e->payment->rejected_reason ?? '']), $e->order->user);
    }

    public function onPaymentNeedsAttention(PaymentNeedsAttention $e): void
    {
        $this->notify->alertStaff('payments.view', new AdminAlert('payment.attention', "Payment needs review: {$e->order->number}", $e->reason, "/orders/{$e->order->id}"));
    }

    public function onRefund(RefundIssued $e): void
    {
        $this->notify->sendToCustomer('order.refunded', $e->order->email, $this->vars($e->order, [
            'refund_amount' => Money::format($e->refund->amount, $e->order->currency, $this->pricing->decimals($e->order->currency)),
        ]), $e->order->user);
    }

    public function onStockLow(StockLow $e): void
    {
        $this->notify->alertStaff('inventory.view', new AdminAlert('stock.low', "Low stock: {$e->variant->sku}", "{$e->available} left", "/products/{$e->variant->product_id}"));
    }

    public function onReview(ReviewSubmitted $e): void
    {
        $this->notify->alertStaff('reviews.moderate', new AdminAlert('review.new', 'New review to moderate', null, '/reviews'));
    }

    public function onConversation(ConversationStarted $e): void
    {
        $this->notify->alertStaff('support.view', new AdminAlert('chat.new', 'New support conversation', $e->conversation->subject, "/support/{$e->conversation->id}"));
    }

    public function onAbandonedCart(AbandonedCartDetected $e): void
    {
        if ($e->cart->email) {
            $this->notify->sendToCustomer('cart.abandoned', $e->cart->email, [
                'name' => 'there', 'cart_url' => rtrim(config('shop.frontend_url'), '/').'/cart?token='.$e->cart->token,
            ]);
        }
    }
}
