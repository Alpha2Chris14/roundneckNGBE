<?php

namespace App\Support;

class Money
{
    public static function format(int $minor, string $currency, int $decimals = 2): string
    {
        return $currency.' '.number_format($minor / (10 ** $decimals), $decimals);
    }
}
