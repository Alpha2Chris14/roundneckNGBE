<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class Discount extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            "applies_to" => "array", "tiers" => "array", "countries" => "array",
            "is_active" => "boolean", "is_automatic" => "boolean", "first_order_only" => "boolean",
            "applies_to_sale_items" => "boolean", "combinable" => "boolean",
            "starts_at" => "datetime", "ends_at" => "datetime",
        ];
    }
}
