<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Product;
use App\Services\Catalog\PricingService;
use App\Services\Catalog\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function __construct(private ProductService $products, private PricingService $pricing) {}

    public function index(Request $request): JsonResponse
    {
        $q = Product::query()->withCount('variants')->with(['images' => fn ($i) => $i->limit(1), 'categories:id,name']);
        if ($s = $request->query('q')) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhereHas('variants', fn ($v) => $v->where('sku', 'like', $like)));
        }
        if ($st = $request->query('status')) {
            $q->where('status', $st);
        }
        if ($c = $request->query('category_id')) {
            $q->whereHas('categories', fn ($x) => $x->where('categories.id', $c));
        }
        if ($request->boolean('featured')) {
            $q->where('is_featured', true);
        }
        $page = $q->latest('id')->paginate(min(100, $request->integer('per_page', 25)));
        $showCost = $request->user()->hasPermission('analytics.view_profit');
        return response()->json(['data' => $page->getCollection()->map(fn ($p) => $this->present($p, $showCost, false)), 'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]]);
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        $product->load(['variants.optionValues.option', 'variants.levels', 'variants.prices', 'options.values', 'images', 'categories:id,name', 'brand']);
        return response()->json(['data' => $this->present($product, $request->user()->hasPermission('analytics.view_profit'), true)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $product = $this->products->save($data, null, $request->user()->id);
        AuditLog::record('product.created', $product, ['name' => $product->name]);
        $product->load(['variants.optionValues.option', 'variants.levels', 'variants.prices', 'options.values', 'images', 'categories:id,name', 'brand']);
        return response()->json(['data' => $this->present($product, $request->user()->hasPermission('analytics.view_profit'), true)], 201);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $data = $this->validated($request, $product);
        $product = $this->products->save($data, $product, $request->user()->id);
        AuditLog::record('product.updated', $product, ['fields' => array_keys($data)]);
        $product->load(['variants.optionValues.option', 'variants.levels', 'variants.prices', 'options.values', 'images', 'categories:id,name', 'brand']);
        return response()->json(['data' => $this->present($product, $request->user()->hasPermission('analytics.view_profit'), true)]);
    }

    /** Soft delete = archived. Order history keeps its snapshots. */
    public function destroy(Product $product): JsonResponse
    {
        $product->update(['status' => 'archived']);
        $product->delete();
        AuditLog::record('product.deleted', $product);
        return response()->json(['message' => 'Product archived.']);
    }

    public function generateVariants(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sku_prefix' => ['required', 'string', 'max:40'],
            'options' => ['required', 'array', 'min:1', 'max:3'],
            'options.*.name' => ['required', 'string', 'max:50'],
            'options.*.values' => ['required', 'array', 'min:1', 'max:50'],
        ]);
        $combos = $this->products->combinations($data['options'], $data['sku_prefix']);
        abort_if(count($combos) > 250, 422, 'Too many combinations (max 250).');
        return response()->json(['data' => $combos, 'count' => count($combos)]);
    }

    public function bulk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer', 'exists:products,id'],
            'action' => ['required', Rule::in(['publish', 'draft', 'archive', 'feature', 'unfeature', 'add_category', 'adjust_price_percent'])],
            'category_id' => ['required_if:action,add_category', 'exists:categories,id'],
            'percent' => ['required_if:action,adjust_price_percent', 'numeric', 'between:-90,500'],
        ]);
        $products = Product::whereIn('id', $data['ids'])->get();
        foreach ($products as $p) {
            match ($data['action']) {
                'publish' => $p->update(['status' => 'active']),
                'draft' => $p->update(['status' => 'draft']),
                'archive' => $p->update(['status' => 'archived']),
                'feature' => $p->update(['is_featured' => true]),
                'unfeature' => $p->update(['is_featured' => false]),
                'add_category' => $p->categories()->syncWithoutDetaching([$data['category_id']]),
                'adjust_price_percent' => $this->adjustPrice($p, (float) $data['percent']),
            };
        }
        AuditLog::record('product.bulk', null, $data);
        return response()->json(['message' => 'Updated '.$products->count().' products.']);
    }

    private function adjustPrice(Product $p, float $percent): void
    {
        $factor = 1 + $percent / 100;
        $p->update(['base_price' => max(0, (int) round($p->base_price * $factor)), 'sale_price' => null]);
        $p->variants()->whereNotNull('price')->get()->each(fn ($v) => $v->update(['price' => max(0, (int) round($v->price * $factor)), 'sale_price' => null]));
    }

    private function validated(Request $request, ?Product $product = null): array
    {
        $creating = $product === null;
        $req = $creating ? 'required' : 'sometimes';
        $id = $product?->id;

        // Allow option values as plain strings or {value, swatch}.
        $input = $request->all();
        foreach ($input['options'] ?? [] as $i => $opt) {
            foreach ($opt['values'] ?? [] as $j => $val) {
                if (is_string($val) || is_numeric($val)) {
                    $input['options'][$i]['values'][$j] = ['value' => (string) $val];
                }
            }
        }
        $request->merge($input);

        $data = $request->validate([
            'name' => [$req, 'string', 'max:255'], 'slug' => ['sometimes', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($id)],
            'short_description' => ['nullable', 'string', 'max:500'], 'description' => ['nullable', 'string', 'max:100000'],
            'brand_id' => ['nullable', 'exists:brands,id'], 'status' => ['sometimes', 'in:draft,active,archived'],
            'is_featured' => ['sometimes', 'boolean'], 'featured_position' => ['sometimes', 'integer', 'min:0'],
            'currency' => [$req, 'string', 'size:3', fn ($a, $v, $fail) => $this->pricing->isEnabled(strtoupper($v)) ?: $fail('This currency is not enabled.')],
            'base_price' => [$req, 'integer', 'min:0'], 'sale_price' => ['nullable', 'integer', 'min:0'],
            'sale_starts_at' => ['nullable', 'date'], 'sale_ends_at' => ['nullable', 'date', 'after_or_equal:sale_starts_at'],
            'cost_price' => ['nullable', 'integer', 'min:0'],
            'weight_grams' => ['nullable', 'integer', 'min:0'], 'length_mm' => ['nullable', 'integer', 'min:0'], 'width_mm' => ['nullable', 'integer', 'min:0'], 'height_mm' => ['nullable', 'integer', 'min:0'],
            'tax_class' => ['sometimes', 'string', 'max:32'], 'requires_shipping' => ['sometimes', 'boolean'],
            'tags' => ['sometimes', 'array', 'max:30'], 'tags.*' => ['string', 'max:40'],
            'track_stock' => ['sometimes', 'boolean'], 'allow_backorder' => ['sometimes', 'boolean'],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0'], 'min_per_order' => ['sometimes', 'integer', 'min:1'], 'max_per_order' => ['nullable', 'integer', 'min:1'],
            'meta_title' => ['nullable', 'string', 'max:255'], 'meta_description' => ['nullable', 'string', 'max:320'],
            'canonical_url' => ['nullable', 'url', 'max:500'], 'og_image_url' => ['nullable', 'url', 'max:500'],
            'category_ids' => ['sometimes', 'array'], 'category_ids.*' => ['integer', 'exists:categories,id'],
            'options' => ['sometimes', 'array', 'max:3'], 'options.*.name' => ['required', 'string', 'max:50'],
            'options.*.values' => ['required', 'array', 'min:1', 'max:50'], 'options.*.values.*.value' => ['required', 'string', 'max:80'], 'options.*.values.*.swatch' => ['nullable', 'string', 'max:255'],
            'variants' => ['sometimes', 'array', 'max:250'],
            'variants.*.sku' => ['required', 'string', 'max:100'], 'variants.*.option_values' => ['sometimes', 'array'],
            'variants.*.price' => ['nullable', 'integer', 'min:0'], 'variants.*.sale_price' => ['nullable', 'integer', 'min:0'], 'variants.*.cost_price' => ['nullable', 'integer', 'min:0'],
            'variants.*.barcode' => ['nullable', 'string', 'max:64'], 'variants.*.weight_grams' => ['nullable', 'integer', 'min:0'],
            'variants.*.stock' => ['sometimes', 'integer', 'min:0'], 'variants.*.is_active' => ['sometimes', 'boolean'],
            'variants.*.image_ids' => ['sometimes', 'array'], 'variants.*.image_ids.*' => ['integer'],
            'variants.*.prices' => ['sometimes', 'array'], 'variants.*.prices.*.price' => ['required', 'integer', 'min:0'], 'variants.*.prices.*.sale_price' => ['nullable', 'integer', 'min:0'],
            'confirm_option_change' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }
        if (! $request->user()->hasPermission('analytics.view_profit')) {
            // staff who cannot see profit cannot set cost either
            unset($data['cost_price']);
            foreach ($data['variants'] ?? [] as $i => $v) {
                unset($data['variants'][$i]['cost_price']);
            }
        }
        return $data;
    }

    private function present(Product $p, bool $showCost, bool $detail): array
    {
        $out = $p->only(['id', 'name', 'slug', 'sku', 'status', 'is_featured', 'featured_position', 'currency', 'base_price', 'sale_price', 'sale_starts_at', 'sale_ends_at',
            'track_stock', 'allow_backorder', 'low_stock_threshold', 'min_per_order', 'max_per_order', 'sold_count', 'created_at']);
        $out['image'] = $p->images->first()?->url;
        $out['categories'] = $p->categories->map->only(['id', 'name']);
        if (isset($p->variants_count)) {
            $out['variants_count'] = $p->variants_count;
        }
        if ($showCost) {
            $out['cost_price'] = $p->cost_price;
        }
        if ($detail) {
            $out += $p->only(['short_description', 'description', 'brand_id', 'tags', 'weight_grams', 'length_mm', 'width_mm', 'height_mm', 'tax_class', 'requires_shipping',
                'meta_title', 'meta_description', 'canonical_url', 'og_image_url']);
            $out['options'] = $p->options->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'values' => $o->values->map->only(['id', 'value', 'swatch'])]);
            $out['images'] = $p->images->map->only(['id', 'url', 'alt', 'position', 'product_variant_id']);
            $out['variants'] = $p->variants->map(function ($v) use ($showCost) {
                $row = $v->only(['id', 'sku', 'title', 'price', 'sale_price', 'barcode', 'weight_grams', 'is_active', 'is_default']);
                $row['option_values'] = $v->optionValues->mapWithKeys(fn ($ov) => [$ov->option->name => $ov->value]);
                $row['on_hand'] = $v->levels->sum('on_hand');
                $row['reserved'] = $v->levels->sum('reserved');
                $row['available'] = $row['on_hand'] - $row['reserved'];
                $row['prices'] = $v->prices->map->only(['currency', 'price', 'sale_price']);
                if ($showCost) {
                    $row['cost_price'] = $v->cost_price;
                }
                return $row;
            });
        }
        return $out;
    }
}
