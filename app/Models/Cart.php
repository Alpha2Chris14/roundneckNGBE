<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class Cart extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ["last_activity_at" => "datetime", "abandoned_notified_at" => "datetime"];
    }

    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }
}
