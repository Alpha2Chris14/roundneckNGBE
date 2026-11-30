<?php

namespace App\Services\Catalog;

use App\Exceptions\BusinessRuleException;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Models\SlugRedirect;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Variant rules (see spec section 5.2):
 *  - a product with no options has exactly one default variant
 *  - max 3 option types; a variant is one combination of option values
 *  - every variant has its own SKU (globally unique), price, stock, images
 *  - variants referenced by orders are archived (soft-deleted), never hard-deleted
 *  - changing option types on a product that has orders needs confirm_option_change=true
 */
class ProductService
{
    public function __construct(private InventoryService $inventory) {}

    private const PRODUCT_FIELDS = [
        'name', 'sku', 'short_description', 'description', 'brand_id', 'status', 'is_featured', 'featured_position',
        'currency', 'base_price', 'sale_price', 'sale_starts_at', 'sale_ends_at', 'cost_price', 'weight_grams',
        'length_mm', 'width_mm', 'height_mm', 'tax_class', 'requires_shipping', 'tags', 'track_stock', 'allow_backorder',
        'low_stock_threshold', 'min_per_order', 'max_per_order', 'meta_title', 'meta_description', 'canonical_url', 'og_image_url',
    ];

    public function save(array $data, ?Product $product = null, ?int $actorId = null): Product
    {
        return DB::transaction(function () use ($data, $product, $actorId) {
            $attrs = array_intersect_key($data, array_flip(self::PRODUCT_FIELDS));
            if (isset($attrs['description'])) {
                $attrs['description'] = \App\Support\Html::clean($attrs['description']);
            }
            if (isset($attrs['sale_price']) && $attrs['sale_price'] !== null) {
                $base = $attrs['base_price'] ?? $product?->base_price;
                if ($base !== null && $attrs['sale_price'] >= $base) {
                    throw new BusinessRuleException('Sale price must be lower than the base price.');
                }
            }

            if ($product) {
                $newSlug = isset($data['slug']) ? Str::slug($data['slug']) : null;
                if ($newSlug && $newSlug !== $product->slug) {
                    SlugRedirect::updateOrCreate(['old_slug' => $product->slug], ['product_id' => $product->id]);
                    $attrs['slug'] = $this->uniqueSlug($newSlug, $product->id);
                }
                $product->update($attrs);
            } else {
                $attrs['slug'] = $this->uniqueSlug(Str::slug($data['slug'] ?? $data['name']));
                $product = Product::create($attrs);
            }

            if (array_key_exists('category_ids', $data)) {
                $product->categories()->sync($data['category_ids'] ?? []);
            }

            $this->syncOptionsAndVariants($product, $data, $actorId);

            return $product->fresh(['variants.optionValues', 'options.values', 'categories', 'images']);
        });
    }

    private function syncOptionsAndVariants(Product $product, array $data, ?int $actorId): void
    {
        $options = $data['options'] ?? [];
        $variants = $data['variants'] ?? null;

        if ($variants === null && $product->wasRecentlyCreated === false) {
            return; // product-only update
        }
        // Variants edited without resending the option definitions: keep the product's current options.
        if (! array_key_exists('options', $data) && $product->wasRecentlyCreated === false) {
            $options = $product->options()->with('values')->get()->map(fn ($o) => [
                'name' => $o->name,
                'values' => $o->values->map(fn ($v) => ['value' => $v->value, 'swatch' => $v->swatch])->all(),
            ])->all();
        }
        if (count($options) > 3) {
            throw new BusinessRuleException('A product can have at most 3 option types.');
        }

        // No options => exactly one default variant.
        if (empty($options)) {
            $variants = $variants ?: [['sku' => $data['sku'] ?? null]];
            if (count($variants) !== 1) {
                throw new BusinessRuleException('A product without options must have exactly one variant.');
            }
        } elseif (empty($variants)) {
            throw new BusinessRuleException('Provide variants for the product options (use the generate-variants endpoint).');
        }

        $this->guardOptionChange($product, $options, $data);

        // --- upsert options + values
        $valueIds = []; // [optionName][value] => id
        $keepOptionIds = [];
        foreach (array_values($options) as $pos => $opt) {
            $option = ProductOption::updateOrCreate(['product_id' => $product->id, 'name' => $opt['name']], ['position' => $pos]);
            $keepOptionIds[] = $option->id;
            $keepValueIds = [];
            foreach (array_values($opt['values']) as $vpos => $val) {
                $val = is_array($val) ? $val : ['value' => $val];
                $row = ProductOptionValue::updateOrCreate(
                    ['product_option_id' => $option->id, 'value' => $val['value']],
                    ['swatch' => $val['swatch'] ?? null, 'position' => $vpos]
                );
                $valueIds[$opt['name']][$val['value']] = $row->id;
                $keepValueIds[] = $row->id;
            }
            ProductOptionValue::where('product_option_id', $option->id)->whereNotIn('id', $keepValueIds)->delete();
        }
        ProductOption::where('product_id', $product->id)->whereNotIn('id', $keepOptionIds)->delete();

        // --- upsert variants
        $seenKeys = [];
        $seenSkus = [];
        foreach (array_values($variants) as $pos => $v) {
            $ids = [];
            $titleParts = [];
            if (! empty($options)) {
                $selection = $v['option_values'] ?? [];
                foreach ($options as $opt) {
                    $chosen = $selection[$opt['name']] ?? null;
                    $id = $valueIds[$opt['name']][$chosen] ?? null;
                    if (! $id) {
                        throw new BusinessRuleException("Variant is missing a valid value for option '{$opt['name']}'.");
                    }
                    $ids[] = $id;
                    $titleParts[] = $chosen;
                }
                sort($ids);
            }
            $key = $ids ? implode('-', $ids) : 'default';
            if (isset($seenKeys[$key])) {
                throw new BusinessRuleException('Duplicate variant combination: '.implode(' / ', $titleParts));
            }
            $seenKeys[$key] = true;

            $sku = trim((string) ($v['sku'] ?? ''));
            if ($sku === '') {
                throw new BusinessRuleException('Every variant needs its own SKU.');
            }
            if (isset($seenSkus[strtolower($sku)])) {
                throw new BusinessRuleException("SKU '$sku' is used twice in this request.");
            }
            $seenSkus[strtolower($sku)] = true;

            // A variant is identified by its option combination, or (when option types changed) by its SKU.
            $variant = ProductVariant::withTrashed()->where('product_id', $product->id)->where('options_key', $key)->first()
                ?? ProductVariant::withTrashed()->where('product_id', $product->id)->where('sku', $sku)->first();
            $skuTaken = ProductVariant::withTrashed()->where('sku', $sku)->when($variant, fn ($q) => $q->where('id', '!=', $variant->id))->exists();
            if ($skuTaken) {
                throw new BusinessRuleException("SKU '$sku' is already in use.", 422, 'duplicate_sku');
            }

            $attrs = [
                'sku' => $sku,
                'title' => $titleParts ? implode(' / ', $titleParts) : 'Default',
                'price' => $v['price'] ?? null,
                'sale_price' => $v['sale_price'] ?? null,
                'cost_price' => $v['cost_price'] ?? null,
                'barcode' => $v['barcode'] ?? null,
                'weight_grams' => $v['weight_grams'] ?? null,
                'is_active' => $v['is_active'] ?? true,
                'is_default' => $key === 'default' || $pos === 0,
                'position' => $pos,
                'options_key' => $key,
            ];
            if ($attrs['price'] !== null && $attrs['sale_price'] !== null && $attrs['sale_price'] >= $attrs['price']) {
                throw new BusinessRuleException("Variant {$sku}: sale price must be lower than price.");
            }

            if ($variant) {
                if ($variant->trashed()) {
                    $variant->restore();
                }
                $variant->update($attrs);
            } else {
                $variant = ProductVariant::create($attrs + ['product_id' => $product->id, 'options_key' => $key]);
            }
            $variant->optionValues()->sync($ids);

            if (isset($v['prices'])) { // per-currency overrides
                $variant->prices()->delete();
                foreach ($v['prices'] as $cur => $p) {
                    $variant->prices()->create(['currency' => $cur, 'price' => $p['price'], 'sale_price' => $p['sale_price'] ?? null]);
                }
            }
            if (array_key_exists('image_ids', $v)) {
                $product->images()->where('product_variant_id', $variant->id)->update(['product_variant_id' => null]);
                $product->images()->whereIn('id', $v['image_ids'] ?? [])->update(['product_variant_id' => $variant->id]);
            }
            if (isset($v['stock'])) {
                $variant->setRelation('product', $product);
                $this->inventory->setOnHand($variant, (int) $v['stock'], 'Set from product editor', $actorId, $variant->wasRecentlyCreated ? 'initial' : 'adjustment');
            }
        }

        // variants not in payload are archived (soft-deleted) so order history stays intact
        $product->variants()->whereNotIn('options_key', array_keys($seenKeys))->get()->each->delete();
    }

    private function guardOptionChange(Product $product, array $options, array $data): void
    {
        if (! $product->exists || $product->wasRecentlyCreated) {
            return;
        }
        $hasOrders = OrderItem::where('product_id', $product->id)->exists();
        if (! $hasOrders) {
            return;
        }
        $current = $product->options()->pluck('name')->sort()->values()->all();
        $incoming = collect($options)->pluck('name')->sort()->values()->all();
        if ($current !== $incoming && empty($data['confirm_option_change'])) {
            throw new BusinessRuleException(
                'This product has orders. Changing its option types archives existing variants. Resend with confirm_option_change=true.',
                409,
                'confirm_required'
            );
        }
    }

    /** Preview all combinations for option lists, with suggested SKUs. */
    public function combinations(array $options, string $skuPrefix): array
    {
        $combos = [[]];
        foreach ($options as $opt) {
            $next = [];
            foreach ($combos as $combo) {
                foreach ($opt['values'] as $val) {
                    $val = is_array($val) ? $val['value'] : $val;
                    $next[] = $combo + [$opt['name'] => $val];
                }
            }
            $combos = $next;
        }
        return array_map(fn ($c) => [
            'option_values' => $c,
            'sku' => strtoupper($skuPrefix.'-'.implode('-', array_map(fn ($v) => Str::slug($v), $c))),
        ], $combos);
    }

    public function uniqueSlug(string $slug, ?int $ignoreId = null): string
    {
        $slug = $slug ?: 'product';
        $base = $slug;
        $i = 2;
        while (Product::withTrashed()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$i++;
        }
        return $slug;
    }
}
