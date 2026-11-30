<?php

namespace App\Services\Shipping\Providers;

use App\Contracts\ShippingProvider;
use App\Models\Shipment;
use App\Services\Catalog\PricingService;
use App\Services\Shipping\ShipmentRequest;
use App\Services\Shipping\ShippingRate;
use Illuminate\Support\Facades\Http;

/**
 * Example live-rate adapter (Shippo REST API). Verify field names against the current Shippo docs
 * before enabling in production. Write your own adapter for any other carrier by implementing
 * App\Contracts\ShippingProvider and listing it in config/shop.php.
 */
class ShippoProvider implements ShippingProvider
{
    private const BASE = 'https://api.goshippo.com';

    public function __construct(private PricingService $pricing) {}

    public function code(): string
    {
        return 'shippo';
    }

    public function isEnabled(): bool
    {
        return (bool) config('shop.shipping.shippo_token');
    }

    public function supports(array $origin, array $destination): bool
    {
        return ! empty($origin['country']) && ! empty($destination['country']);
    }

    private function http()
    {
        return Http::withHeaders(['Authorization' => 'ShippoToken '.config('shop.shipping.shippo_token')])
            ->timeout((int) config('shop.shipping.timeout'))->acceptJson();
    }

    public function getRates(ShipmentRequest $req): array
    {
        $o = $req->origin;
        $d = $req->destination;
        $weightKg = max(0.1, $req->totalWeightGrams() / 1000);

        $res = $this->http()->post(self::BASE.'/shipments/', [
            'address_from' => ['name' => $o['name'] ?? 'Warehouse', 'street1' => $o['street1'], 'city' => $o['city'], 'state' => $o['state'], 'zip' => $o['zip'], 'country' => $o['country']],
            'address_to' => ['name' => $d['name'] ?? 'Customer', 'street1' => $d['line1'] ?? '', 'city' => $d['city'] ?? '', 'state' => $d['region'] ?? '', 'zip' => $d['postal_code'] ?? '', 'country' => $d['country']],
            'parcels' => [['length' => '30', 'width' => '20', 'height' => '10', 'distance_unit' => 'cm', 'weight' => (string) $weightKg, 'mass_unit' => 'kg']],
            'async' => false,
        ])->throw()->json();

        $rates = [];
        foreach ($res['rates'] ?? [] as $r) {
            $currency = $r['currency'] ?? $req->currency;
            $minor = (int) round(((float) $r['amount']) * (10 ** $this->pricing->decimals($currency)));
            $days = $r['estimated_days'] ?? null;
            $rates[] = new ShippingRate(
                id: 'shippo:'.$r['object_id'],
                label: ($r['provider'] ?? 'Carrier').' '.($r['servicelevel']['name'] ?? ''),
                carrier: $r['provider'] ?? null,
                price: $this->pricing->convert($minor, $currency, $req->currency),
                currency: $req->currency,
                etaMinDays: $days,
                etaMaxDays: $days,
                provider: 'shippo',
                meta: ['rate_object' => $r['object_id']],
            );
        }
        return $rates;
    }

    public function createLabel(Shipment $shipment, string $rateId): array
    {
        $res = $this->http()->post(self::BASE.'/transactions/', [
            'rate' => str_replace('shippo:', '', $rateId), 'label_file_type' => 'PDF', 'async' => false,
        ])->throw()->json();

        return [
            'tracking_number' => $res['tracking_number'] ?? null,
            'tracking_url' => $res['tracking_url_provider'] ?? null,
            'label_url' => $res['label_url'] ?? null,
            'carrier' => $res['rate']['provider'] ?? null,
            'service' => $res['rate']['servicelevel']['name'] ?? null,
            'cost' => 0,
        ];
    }

    public function track(string $carrier, string $trackingNumber): array
    {
        $res = $this->http()->get(self::BASE."/tracks/{$carrier}/{$trackingNumber}")->throw()->json();
        $status = strtolower($res['tracking_status']['status'] ?? 'unknown');
        return [
            'status' => match ($status) {
                'delivered' => 'delivered', 'transit' => 'in_transit', 'failure', 'returned' => 'exception', default => 'in_transit',
            },
            'estimated_delivery' => isset($res['eta']) ? substr($res['eta'], 0, 10) : null,
            'events' => $res['tracking_history'] ?? [],
        ];
    }
}
