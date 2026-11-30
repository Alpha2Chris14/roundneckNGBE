<?php

namespace App\Services\Orders;

use App\Models\Order;

class OrderPresenter
{
    /** What a customer may see. Never includes internal notes, staff ids or secrets. */
    public function forCustomer(Order $o): array
    {
        $o->loadMissing(['items', 'events', 'shipments.items', 'payments.bankAccount']);
        $pendingTransfer = $o->payments->where('method_code', 'bank_transfer')->whereIn('status', ['pending_verification', 'rejected'])->sortByDesc('id')->first();

        return [
            'number' => $o->number,
            'status' => $o->status, 'payment_status' => $o->payment_status, 'fulfillment_status' => $o->fulfillment_status,
            'currency' => $o->currency,
            'subtotal' => $o->subtotal, 'discount_total' => $o->discount_total, 'shipping_total' => $o->shipping_total,
            'tax_total' => $o->tax_total, 'total' => $o->total, 'amount_paid' => $o->amount_paid, 'balance_due' => $o->balanceDue(),
            'placed_at' => $o->placed_at, 'paid_at' => $o->paid_at, 'reserved_until' => $o->payment_status === Order::PAID ? null : $o->reserved_until,
            'shipping_address' => $o->shipping_address, 'shipping_method' => $o->shipping_method ? ['label' => $o->shipping_method['label'] ?? null, 'carrier' => $o->shipping_method['carrier'] ?? null] : null,
            'items' => $o->items->map(fn ($i) => [
                'id' => $i->id, 'name' => $i->name, 'variant_title' => $i->variant_title, 'sku' => $i->sku, 'options' => $i->options, 'image_url' => $i->image_url,
                'unit_price' => $i->unit_price, 'quantity' => $i->quantity, 'total' => $i->total,
            ]),
            'timeline' => $o->events->where('visible_to_customer', true)->map(fn ($e) => [
                'type' => $e->type, 'to' => $e->to_status, 'note' => $e->note, 'at' => $e->created_at,
            ])->values(),
            'shipments' => $o->shipments->map(fn ($s) => [
                'carrier' => $s->carrier, 'service' => $s->service, 'tracking_number' => $s->tracking_number, 'tracking_url' => $s->tracking_url,
                'status' => $s->status, 'shipped_at' => $s->shipped_at, 'delivered_at' => $s->delivered_at, 'estimated_delivery' => $s->estimated_delivery,
                'items' => $s->items->map(fn ($si) => ['order_item_id' => $si->order_item_id, 'quantity' => $si->quantity]),
            ]),
            'payment_instructions' => $pendingTransfer && $pendingTransfer->bankAccount ? [
                'type' => 'bank_transfer', 'reference' => $pendingTransfer->reference, 'amount' => $pendingTransfer->amount, 'currency' => $pendingTransfer->currency,
                'bank_name' => $pendingTransfer->bankAccount->bank_name, 'account_name' => $pendingTransfer->bankAccount->account_name,
                'account_number' => $pendingTransfer->bankAccount->account_number, 'status' => $pendingTransfer->status, 'rejected_reason' => $pendingTransfer->rejected_reason,
            ] : null,
        ];
    }
}
