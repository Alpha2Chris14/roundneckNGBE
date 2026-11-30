<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class ProductOption extends Model
{
    public $timestamps = false;
    protected $guarded = [];

    public function values(): HasMany
    {
        return $this->hasMany(ProductOptionValue::class)->orderBy("position");
    }
}
