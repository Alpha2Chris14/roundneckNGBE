<?php

namespace App\Contracts;

use App\Models\Shipment;
use App\Services\Shipping\ShipmentRequest;
use App\Services\Shipping\ShippingRate;

/**
 * Implement this to plug in any carrier or aggregator (Shippo, EasyPost, DHL, a local courier...).
 * The checkout never knows which provider answered: it only sees normalised ShippingRate objects.
 */
interface ShippingProvider
{
    public function code(): string;

    public function isEnabled(): bool;

    public function supports(array $origin, array $destination): bool;

    /** @return ShippingRate[] */
    public function getRates(ShipmentRequest $request): array;

    /** @return array{tracking_number:?string, tracking_url:?string, label_url:?string, carrier:?string, service:?string, cost:int} */
    public function createLabel(Shipment $shipment, string $rateId): array;

    /** @return array{status:string, estimated_delivery:?string, events:array} */
    public function track(string $carrier, string $trackingNumber): array;
}
