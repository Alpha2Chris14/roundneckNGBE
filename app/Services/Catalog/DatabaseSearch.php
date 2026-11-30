<?php

namespace App\Services\Catalog;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

class DatabaseSearch implements SearchEngine
{
    public function apply(Builder $query, string $term): Builder
    {
        $words = array_filter(preg_split('/\s+/', trim($term)) ?: []);
        foreach (array_slice($words, 0, 6) as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $query->where(function (Builder $q) use ($like) {
                $q->where('products.name', 'like', $like)
                    ->orWhere('products.short_description', 'like', $like)
                    ->orWhere('products.sku', 'like', $like)
                    ->orWhereRaw(\App\Support\Sql::text('products.tags').' LIKE ?', [$like])
                    ->orWhereHas('variants', fn ($v) => $v->where('sku', 'like', $like))
                    ->orWhereHas('categories', fn ($c) => $c->where('name', 'like', $like));
            });
        }
        return $query;
    }

    public function suggest(string $term, int $limit = 6): array
    {
        $like = addcslashes(trim($term), '%_\\').'%';
        return Product::active()->where('name', 'like', $like)->orderBy('sold_count', 'desc')->limit($limit)->pluck('name')->all();
    }
}
