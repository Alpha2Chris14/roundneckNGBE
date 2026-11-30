<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class Product extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            "tags" => "array",
            "is_featured" => "boolean",
            "track_stock" => "boolean",
            "allow_backorder" => "boolean",
            "requires_shipping" => "boolean",
            "sale_starts_at" => "datetime",
            "sale_ends_at" => "datetime",
        ];
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy("position");
    }

    public function options(): HasMany
    {
        return $this->hasMany(ProductOption::class)->orderBy("position");
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy("position");
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function scopeActive($q)
    {
        return $q->where("status", "active");
    }

    public function saleIsActive(): bool
    {
        if ($this->sale_price === null || $this->sale_price >= $this->base_price) {
            return false;
        }
        $now = now();
        return (! $this->sale_starts_at || $this->sale_starts_at <= $now)
            && (! $this->sale_ends_at || $this->sale_ends_at >= $now);
    }
}
