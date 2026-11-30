<?php

namespace App\Console\Commands;

use App\Models\Shipment;
use App\Services\Orders\ShipmentService;
use App\Services\Shipping\ShippingManager;
use Illuminate\Console\Command;
use Throwable;

class SyncTracking extends Command
{
    protected $signature = 'shop:sync-tracking';
    protected $description = 'Poll carrier tracking for in-flight shipments that came from a live provider.';

    public function handle(ShippingManager $shipping, ShipmentService $shipments): int
    {
        $n = 0;
        Shipment::whereIn('status', ['shipped', 'in_transit', 'out_for_delivery'])->whereNotNull('provider')->whereNotNull('tracking_number')->limit(200)->get()
            ->each(function (Shipment $s) use ($shipping, $shipments, &$n) {
                try {
                    $info = $shipping->provider($s->provider)?->track((string) $s->carrier, $s->tracking_number);
                    if ($info && $info['status'] !== $s->status) {
                        $shipments->updateStatus($s, $info['status']);
                        $n++;
                    }
                } catch (Throwable $e) {
                    $this->warn("Tracking failed for {$s->tracking_number}: ".$e->getMessage());
                }
            });
        $this->info("Updated $n shipments.");
        return self::SUCCESS;
    }
}
