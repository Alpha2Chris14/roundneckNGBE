<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class ShippingMethod extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ["config" => "array", "is_active" => "boolean"];
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(ShippingZone::class, "shipping_zone_id");
    }
}
