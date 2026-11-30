<?php

namespace App\Services\Catalog;

use App\Events\StockLow;
use App\Exceptions\BusinessRuleException;
use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\Location;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    public function level(ProductVariant $variant, ?Location $location = null): InventoryLevel
    {
        $location ??= Location::default();
        return InventoryLevel::firstOrCreate(
            ['product_variant_id' => $variant->id, 'location_id' => $location->id],
            ['on_hand' => 0, 'reserved' => 0]
        );
    }

    public function available(ProductVariant $variant): int
    {
        return (int) InventoryLevel::where('product_variant_id', $variant->id)->sum(DB::raw('on_hand - reserved'));
    }

    public function onHand(ProductVariant $variant): int
    {
        return (int) InventoryLevel::where('product_variant_id', $variant->id)->sum('on_hand');
    }

    public function isPurchasable(ProductVariant $variant, int $qty = 1): bool
    {
        $p = $variant->product;
        return ! $p->track_stock || $p->allow_backorder || $this->available($variant) >= $qty;
    }

    /** Atomically reserve stock. The conditional UPDATE prevents overselling under concurrency. */
    public function reserve(ProductVariant $variant, int $qty): void
    {
        $p = $variant->product;
        if (! $p->track_stock) {
            return;
        }
        $level = $this->level($variant);

        $q = InventoryLevel::where('id', $level->id);
        if (! $p->allow_backorder) {
            $q->whereRaw('on_hand - reserved >= ?', [$qty]);
        }
        $affected = $q->increment('reserved', $qty);

        if ($affected === 0) {
            $left = max(0, $this->available($variant));
            throw new BusinessRuleException("Only {$left} left in stock for {$variant->title}.", 422, 'insufficient_stock');
        }
    }

    public function release(ProductVariant $variant, int $qty): void
    {
        if (! $variant->product->track_stock) {
            return;
        }
        DB::transaction(function () use ($variant, $qty) {
            $level = InventoryLevel::where('id', $this->level($variant)->id)->lockForUpdate()->first();
            $level->update(['reserved' => max(0, $level->reserved - $qty)]);
        });
    }

    /** Payment accepted: turn the reservation into a real decrement. */
    public function commit(ProductVariant $variant, int $qty, int $orderId): void
    {
        if (! $variant->product->track_stock) {
            return;
        }
        DB::transaction(function () use ($variant, $qty, $orderId) {
            $level = InventoryLevel::where('id', $this->level($variant)->id)->lockForUpdate()->first();
            $level->update([
                'on_hand' => $level->on_hand - $qty,
                'reserved' => max(0, $level->reserved - $qty),
            ]);
            $this->log($variant, $level, 'sale', -$qty, 'Order paid', 'order', $orderId);
        });

        $available = $this->available($variant);
        if ($available <= $variant->product->low_stock_threshold) {
            event(new StockLow($variant, $available));
        }
    }

    public function restock(ProductVariant $variant, int $qty, string $type = 'restock', ?string $reason = null, ?int $actorId = null, ?string $refType = null, ?int $refId = null): void
    {
        if (! $variant->product->track_stock) {
            return;
        }
        DB::transaction(function () use ($variant, $qty, $type, $reason, $actorId, $refType, $refId) {
            $level = InventoryLevel::where('id', $this->level($variant)->id)->lockForUpdate()->first();
            $level->update(['on_hand' => $level->on_hand + $qty]);
            $this->log($variant, $level, $type, $qty, $reason, $refType, $refId, $actorId);
        });
    }

    /** Manual correction to an absolute number. A reason is mandatory. */
    public function setOnHand(ProductVariant $variant, int $newQty, string $reason, ?int $actorId = null, string $type = 'adjustment'): void
    {
        if (trim($reason) === '') {
            throw new BusinessRuleException('A reason is required for stock adjustments.');
        }
        DB::transaction(function () use ($variant, $newQty, $reason, $actorId, $type) {
            $level = InventoryLevel::where('id', $this->level($variant)->id)->lockForUpdate()->first();
            $delta = $newQty - $level->on_hand;
            if ($delta === 0) {
                return;
            }
            $level->update(['on_hand' => $newQty]);
            $this->log($variant, $level, $type, $delta, $reason, null, null, $actorId);
        });
    }

    private function log(ProductVariant $variant, InventoryLevel $level, string $type, int $qty, ?string $reason, ?string $refType = null, ?int $refId = null, ?int $actorId = null): void
    {
        InventoryMovement::create([
            'product_variant_id' => $variant->id,
            'location_id' => $level->location_id,
            'type' => $type,
            'quantity' => $qty,
            'balance_after' => $level->on_hand,
            'reason' => $reason,
            'reference_type' => $refType,
            'reference_id' => $refId,
            'actor_id' => $actorId ?? auth()->id(),
        ]);
    }
}
