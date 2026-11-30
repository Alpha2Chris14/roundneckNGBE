<?php

namespace App\Services\Orders;

use App\Events\ShipmentCreated;
use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Shipping\ShippingManager;
use Illuminate\Support\Facades\DB;

class ShipmentService
{
    public function __construct(private OrderService $orders, private ShippingManager $shipping) {}

    /**
     * @param array $data items:[{order_item_id,quantity}], carrier?, service?, tracking_number?, tracking_url?, estimated_delivery?, provider?, rate_id?, buy_label?
     */
    public function create(Order $order, array $data, User $actor): Shipment
    {
        $label = [];
        if (! empty($data['buy_label']) && ! empty($data['provider']) && ! empty($data['rate_id'])) {
            $provider = $this->shipping->provider($data['provider']) ?? throw new BusinessRuleException('Unknown shipping provider.');
            $label = $provider->createLabel(new Shipment(['order_id' => $order->id]), $data['rate_id']);   // external call BEFORE the DB transaction
        }

        $shipment = DB::transaction(function () use ($order, $data, $actor, $label) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->payment_status !== Order::PAID) {
                throw new BusinessRuleException('Only paid orders can be shipped.', 422, 'unpaid');
            }
            if (! in_array($order->status, [Order::CONFIRMED, Order::PROCESSING, Order::SHIPPED], true)) {
                throw new BusinessRuleException("A {$order->status} order cannot be shipped.");
            }
            $items = $order->items()->get()->keyBy('id');
            $lines = [];
            foreach ($data['items'] as $row) {
                $item = $items[$row['order_item_id']] ?? throw new BusinessRuleException('Item does not belong to this order.');
                $remaining = $item->quantity - $item->fulfilled_quantity - $item->refunded_quantity;
                if ($row['quantity'] < 1 || $row['quantity'] > $remaining) {
                    throw new BusinessRuleException("Only {$remaining} of '{$item->name}' left to ship.");
                }
                $lines[] = [$item, (int) $row['quantity']];
            }

            $shipment = Shipment::create([
                'order_id' => $order->id, 'provider' => $data['provider'] ?? null,
                'carrier' => $label['carrier'] ?? $data['carrier'] ?? null, 'service' => $label['service'] ?? $data['service'] ?? null,
                'tracking_number' => $label['tracking_number'] ?? $data['tracking_number'] ?? null,
                'tracking_url' => $label['tracking_url'] ?? $data['tracking_url'] ?? null, 'label_url' => $label['label_url'] ?? null,
                'status' => 'shipped', 'estimated_delivery' => $data['estimated_delivery'] ?? null, 'shipped_at' => now(),
            ]);
            foreach ($lines as [$item, $qty]) {
                $shipment->items()->create(['order_item_id' => $item->id, 'quantity' => $qty]);
                $item->increment('fulfilled_quantity', $qty);
            }

            $order->refresh();
            $all = $order->items()->get();
            $fully = $all->every(fn ($i) => $i->fulfilled_quantity + $i->refunded_quantity >= $i->quantity);
            $order->update(['fulfillment_status' => $fully ? Order::FULFILLED : Order::PARTIALLY_FULFILLED]);

            if ($order->status !== Order::SHIPPED) {
                $this->orders->transition($order, Order::SHIPPED, $actor, 'Shipment created');
            }
            return $shipment;
        });

        event(new ShipmentCreated($shipment->load('order')));
        return $shipment;
    }

    public function updateStatus(Shipment $shipment, string $status, ?User $actor = null): Shipment
    {
        if (! in_array($status, ['in_transit', 'out_for_delivery', 'delivered', 'exception'], true)) {
            throw new BusinessRuleException('Invalid shipment status.');
        }
        DB::transaction(function () use ($shipment, $status, $actor) {
            $shipment->update(['status' => $status, 'delivered_at' => $status === 'delivered' ? now() : $shipment->delivered_at]);
            $order = $shipment->order;
            $this->orders->log($order, 'fulfillment', null, $status, "Shipment {$shipment->tracking_number}: $status", $actor?->id, true);

            if ($status === 'delivered') {
                $undelivered = $order->shipments()->where('status', '!=', 'delivered')->exists();
                $allShipped = $order->items()->get()->every(fn ($i) => $i->fulfilled_quantity + $i->refunded_quantity >= $i->quantity);
                if (! $undelivered && $allShipped && $order->status === Order::SHIPPED) {
                    $this->orders->transition($order, Order::DELIVERED, $actor, 'All shipments delivered');
                }
            }
        });
        return $shipment->fresh();
    }
}
