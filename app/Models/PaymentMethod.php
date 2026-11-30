<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class PaymentMethod extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ["currencies" => "array", "countries" => "array", "config" => "array", "is_active" => "boolean"];
    }

    public function supports(string $currency, ?string $country, int $amount): bool
    {
        return $this->is_active
            && (! $this->currencies || in_array($currency, $this->currencies, true))
            && (! $this->countries || ($country && in_array($country, $this->countries, true)))
            && ($this->min_amount === null || $amount >= $this->min_amount)
            && ($this->max_amount === null || $amount <= $this->max_amount);
    }
}
