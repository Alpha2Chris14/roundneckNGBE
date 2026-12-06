<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Str;

/** Shapes products for the storefront. Expects relations to be eager loaded (no N+1). */
class ProductPresenter
{
    public function __construct(private PricingService $pricing, private InventoryService $inventory) {}

    public const LIST_RELATIONS = ['images', 'variants' => null, 'variants.prices', 'variants.levels', 'categories:id,name,slug', 'brand:id,name,slug'];

    public function card(Product $p, string $currency): array
    {
        $variants = $p->variants->where('is_active', true);
        $hoverImage = $p->images->skip(1)->first();
        $prices = $variants->map(function (ProductVariant $v) use ($p, $currency) {
            $v->setRelation('product', $p);

            return $this->pricing->unitPrice($v, $currency);
        });
        $min = $prices->sortBy('price')->first();

        return [
            'id' => $p->id, 'name' => $p->name, 'slug' => $p->slug, 'short_description' => $p->short_description,
            'image' => $p->images->first()?->url, 'image_alt' => $p->images->first()?->alt,
            'hover_image' => $hoverImage?->url, 'hover_image_alt' => $hoverImage?->alt,
            'currency' => $currency,
            'price_from' => $min['price'] ?? null,
            'original_price_from' => $min['original'] ?? null,
            'on_sale' => (bool) ($min['on_sale'] ?? false),
            'has_variants' => $variants->count() > 1,
            'default_variant_id' => $variants->count() === 1 ? $variants->first()->id : null,
            'in_stock' => $this->inStock($p, $variants),
            'is_featured' => $p->is_featured,
            'rating' => ['avg' => (float) $p->rating_avg, 'count' => $p->rating_count],
        ];
    }

    private function inStock(Product $p, $variants): bool
    {
        if (! $p->track_stock || $p->allow_backorder) {
            return true;
        }

        return $variants->contains(fn ($v) => $v->levels->sum(fn ($l) => $l->on_hand - $l->reserved) > 0);
    }

    public function detail(Product $p, string $currency): array
    {
        $variants = $p->variants->where('is_active', true)->values();
        $variantRows = $variants->map(function (ProductVariant $v) use ($p, $currency) {
            $v->setRelation('product', $p);
            $price = $this->pricing->unitPrice($v, $currency);
            $available = $v->levels->sum(fn ($l) => $l->on_hand - $l->reserved);
            $images = $v->images->isNotEmpty() ? $v->images : $p->images->whereNull('product_variant_id');

            return [
                'id' => $v->id, 'sku' => $v->sku, 'title' => $v->title,
                'option_values' => $v->optionValues->mapWithKeys(fn ($ov) => [$ov->option->name => $ov->value])->all(),
                'price' => $price['price'], 'original_price' => $price['original'], 'on_sale' => $price['on_sale'], 'currency' => $currency,
                'in_stock' => ! $p->track_stock || $p->allow_backorder || $available > 0,
                'low_stock' => $p->track_stock && $available > 0 && $available <= $p->low_stock_threshold ? $available : null,
                'weight_grams' => $v->weight_grams ?? $p->weight_grams,
                'images' => $images->map(fn ($i) => ['url' => $i->url, 'alt' => $i->alt])->values(),
            ];
        });
        $cover = $p->images->first();
        $minPrice = $variantRows->min('price');

        return [
            'id' => $p->id, 'name' => $p->name, 'slug' => $p->slug, 'sku' => $p->sku,
            'short_description' => $p->short_description, 'description' => $p->description,
            'brand' => $p->brand?->only(['id', 'name', 'slug']),
            'categories' => $p->categories->map->only(['id', 'name', 'slug']),
            'tags' => $p->tags ?? [],
            'options' => $p->options->map(fn ($o) => ['name' => $o->name, 'values' => $o->values->map(fn ($v) => ['value' => $v->value, 'swatch' => $v->swatch])])->values(),
            'variants' => $variantRows,
            'images' => $p->images->map(fn ($i) => ['url' => $i->url, 'alt' => $i->alt, 'variant_id' => $i->product_variant_id])->values(),
            'requires_shipping' => $p->requires_shipping,
            'min_per_order' => $p->min_per_order, 'max_per_order' => $p->max_per_order,
            'rating' => ['avg' => (float) $p->rating_avg, 'count' => $p->rating_count],
            'seo' => [
                'title' => $p->meta_title ?: $p->name,
                'description' => $p->meta_description ?: Str::limit(strip_tags((string) $p->short_description), 160),
                'canonical_url' => $p->canonical_url,
                'og_image' => $p->og_image_url ?: $cover?->url,
                'json_ld' => [
                    '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $p->name, 'sku' => $p->sku,
                    'description' => Str::limit(strip_tags((string) $p->short_description), 300),
                    'image' => $p->images->pluck('url')->all(),
                    'offers' => ['@type' => 'Offer', 'priceCurrency' => $currency, 'price' => $minPrice === null ? null : $minPrice / (10 ** $this->pricing->decimals($currency)),
                        'availability' => $variantRows->contains('in_stock', true) ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock'],
                ],
            ],
        ];
    }
}
