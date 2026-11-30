<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class ProductCollection extends Model
{
    protected $table = "collections";
    protected $guarded = [];

    protected function casts(): array
    {
        return ["rules" => "array", "is_active" => "boolean"];
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, "collection_product", "collection_id", "product_id");
    }
}
