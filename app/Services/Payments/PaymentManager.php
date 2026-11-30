<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Models\PaymentMethod;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class PaymentManager
{
    public function gateway(string $code): PaymentGateway
    {
        $class = config("shop.payment_gateways.$code");
        if (! $class) {
            throw new InvalidArgumentException("Unknown payment gateway: $code");
        }
        return app($class);
    }

    /** Methods the admin enabled that can handle this currency/country/amount. */
    public function availableFor(string $currency, ?string $country, int $amount): Collection
    {
        return PaymentMethod::where('is_active', true)->orderBy('position')->get()
            ->filter(fn (PaymentMethod $m) => config("shop.payment_gateways.{$m->code}") && $m->supports($currency, $country, $amount))
            ->values();
    }
}
