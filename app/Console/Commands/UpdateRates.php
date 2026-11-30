<?php

namespace App\Console\Commands;

use App\Models\Currency;
use App\Services\Catalog\PricingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class UpdateRates extends Command
{
    protected $signature = 'shop:update-rates';
    protected $description = 'Refresh exchange rates for enabled currencies (rate = units of that currency per 1 unit of the base currency).';

    public function handle(PricingService $pricing): int
    {
        $base = config('shop.base_currency');
        // Free, keyless rates endpoint. Swap for your preferred provider; verify its terms and response shape.
        $res = Http::timeout(10)->get('https://open.er-api.com/v6/latest/'.$base);
        $rates = $res->json('rates');
        if (! $res->ok() || ! is_array($rates)) {
            $this->error('Could not fetch rates; keeping the current ones.');
            return self::FAILURE;
        }
        $n = 0;
        foreach (Currency::where('is_enabled', true)->get() as $c) {
            if (isset($rates[$c->code])) {
                $c->update(['rate' => $rates[$c->code], 'rate_updated_at' => now()]);
                $n++;
            }
        }
        $pricing->flush();
        $this->info("Updated $n currencies.");
        return self::SUCCESS;
    }
}
