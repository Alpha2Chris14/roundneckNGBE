<?php

namespace App\Services\Orders;

/**
 * Single source of truth for money: cart, checkout, invoices and refunds all go through here.
 * All values are integers in minor units.
 */
class TotalsEngine
{
    public function __construct(private TaxService $tax) {}

    /**
     * @param array $lines each: ['index','unit_price','quantity','tax_class'?,'discount'?]
     * @return array{subtotal:int,discount_total:int,shipping_total:int,tax_total:int,total:int,tax_inclusive:bool,lines:array}
     */
    public function calculate(array $lines, int $shipping, ?string $country, ?string $region): array
    {
        $inclusive = (bool) config('shop.prices_include_tax');
        $subtotal = 0;
        $discountTotal = 0;
        $taxTotal = 0;
        $netTotal = 0;
        $out = [];

        foreach ($lines as $l) {
            $gross = $l['unit_price'] * $l['quantity'];
            $discount = min($l['discount'] ?? 0, $gross);
            $net = $gross - $discount;
            $rate = $this->tax->rateFor($country, $region, $l['tax_class'] ?? 'standard');

            $tax = $inclusive
                ? (int) round($net - ($net * 10000 / (10000 + $rate['bps'])))
                : (int) round($net * $rate['bps'] / 10000);

            $out[$l['index']] = [
                'line_subtotal' => $gross,
                'discount' => $discount,
                'tax' => $tax,
                'total' => $inclusive ? $net : $net + $tax,
            ];
            $subtotal += $gross;
            $discountTotal += $discount;
            $taxTotal += $tax;
            $netTotal += $net;
        }

        // shipping tax
        if ($shipping > 0) {
            $shipRate = $this->tax->rateFor($country, $region, 'standard');
            if ($shipRate['applies_to_shipping']) {
                $shipTax = $inclusive
                    ? (int) round($shipping - ($shipping * 10000 / (10000 + $shipRate['bps'])))
                    : (int) round($shipping * $shipRate['bps'] / 10000);
                $taxTotal += $shipTax;
            }
        }

        $total = $netTotal + $shipping + ($inclusive ? 0 : $taxTotal);

        return [
            'subtotal' => $subtotal,
            'discount_total' => $discountTotal,
            'shipping_total' => $shipping,
            'tax_total' => $taxTotal,
            'total' => max(0, $total),
            'tax_inclusive' => $inclusive,
            'lines' => $out,
        ];
    }
}
