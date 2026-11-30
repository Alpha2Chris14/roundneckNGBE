<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\AnalyticsEvent;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\Review;
use App\Models\SlugRedirect;
use App\Events\ReviewSubmitted;
use App\Models\OrderItem;
use App\Services\Catalog\PricingService;
use App\Services\Catalog\ProductPresenter;
use App\Services\Catalog\SearchEngine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CatalogController extends Controller
{
    public function __construct(private ProductPresenter $presenter, private PricingService $pricing, private SearchEngine $search) {}

    private function currency(Request $r): string
    {
        $c = strtoupper((string) $r->header('X-Currency', $r->query('currency', config('shop.base_currency'))));
        return $this->pricing->isEnabled($c) ? $c : config('shop.base_currency');
    }

    private function with(): array
    {
        return [
            'images',
            'variants' => fn ($q) => $q->where('is_active', true),
            'variants.prices', 'variants.levels', 'categories:id,name,slug', 'brand:id,name,slug',
        ];
    }

    private function effectivePrice(): string
    {
        return 'CASE WHEN products.sale_price IS NOT NULL AND products.sale_price < products.base_price'
            .' AND (products.sale_starts_at IS NULL OR products.sale_starts_at <= ?)'
            .' AND (products.sale_ends_at IS NULL OR products.sale_ends_at >= ?) THEN products.sale_price ELSE products.base_price END';
    }

    private function baseQuery(): Builder
    {
        return Product::query()->active()->whereHas('variants', fn ($q) => $q->where('is_active', true));
    }

    /** Filters shared by the listing and the facet calculation. $skip lets facets ignore their own filter. */
    private function filtered(Request $r, array $skip = []): Builder
    {
        $q = $this->baseQuery();
        $now = now()->toDateTimeString();
        $cur = $this->currency($r);

        if ($term = trim((string) $r->query('q'))) {
            $this->search->apply($q, $term);
        }
        if (! in_array('category', $skip) && $slug = $r->query('category')) {
            $cat = Category::where('slug', $slug)->where('is_active', true)->first();
            $q->whereHas('categories', fn ($c) => $c->whereIn('categories.id', $cat ? $cat->descendantIds() : [0]));
        }
        if ($slug = $r->query('brand')) {
            $q->whereHas('brand', fn ($b) => $b->where('slug', $slug));
        }
        if ($tags = $r->query('tags')) {
            foreach ((array) $tags as $tag) {
                $q->whereRaw(\App\Support\Sql::text('products.tags').' LIKE ?', ['%'.addcslashes('"'.$tag.'"', '%_\\').'%']);
            }
        }
        if (! in_array('price', $skip)) {
            $base = config('shop.base_currency');
            if ($r->filled('min_price')) {
                $q->whereRaw('('.$this->effectivePrice().') >= ?', [$now, $now, $this->pricing->convert((int) $r->query('min_price'), $cur, $base)]);
            }
            if ($r->filled('max_price')) {
                $q->whereRaw('('.$this->effectivePrice().') <= ?', [$now, $now, $this->pricing->convert((int) $r->query('max_price'), $cur, $base)]);
            }
        }
        if (! in_array('options', $skip) && is_array($opts = $r->query('options'))) {
            $q->whereHas('variants', function ($v) use ($opts) {
                $v->where('is_active', true);
                foreach ($opts as $name => $values) {
                    $v->whereHas('optionValues', fn ($ov) => $ov->whereIn('product_option_values.value', (array) $values)
                        ->whereHas('option', fn ($o) => $o->where('name', $name)));
                }
            });
        }
        if ($r->boolean('in_stock')) {
            $q->where(fn ($w) => $w->where('track_stock', false)->orWhere('allow_backorder', true)
                ->orWhereHas('variants.levels', fn ($l) => $l->whereRaw('on_hand - reserved > 0')));
        }
        if ($r->boolean('on_sale')) {
            $q->whereNotNull('sale_price')->whereColumn('sale_price', '<', 'base_price')
                ->where(fn ($w) => $w->whereNull('sale_starts_at')->orWhere('sale_starts_at', '<=', $now))
                ->where(fn ($w) => $w->whereNull('sale_ends_at')->orWhere('sale_ends_at', '>=', $now));
        }
        if ($r->filled('rating')) {
            $q->where('rating_avg', '>=', (float) $r->query('rating'));
        }
        return $q;
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:48'], 'sort' => ['sometimes', 'in:relevance,newest,price_asc,price_desc,best_selling,featured']]);
        $cur = $this->currency($request);
        $q = $this->filtered($request)->with($this->with());
        $now = now()->toDateTimeString();

        match ($request->query('sort', 'relevance')) {
            'newest' => $q->orderByDesc('products.id'),
            'price_asc' => $q->orderByRaw('('.$this->effectivePrice().') asc', [$now, $now]),
            'price_desc' => $q->orderByRaw('('.$this->effectivePrice().') desc', [$now, $now]),
            'best_selling' => $q->orderByDesc('sold_count'),
            'featured' => $q->orderByDesc('is_featured')->orderBy('featured_position'),
            default => $q->orderByDesc('is_featured')->orderByDesc('sold_count'),
        };
        $q->orderBy('products.id');

        $page = $q->paginate($request->integer('per_page', 24))->withQueryString();

        if ($term = trim((string) $request->query('q'))) {
            AnalyticsEvent::create(['session_id' => (string) $request->header('X-Session-Id', 'anon'), 'user_id' => $request->user('sanctum')?->id,
                'type' => 'search', 'meta' => ['q' => mb_substr($term, 0, 120), 'results' => $page->total()], 'created_at' => now()]);
        }

        $payload = [
            'data' => $page->getCollection()->map(fn ($p) => $this->presenter->card($p, $cur))->values(),
            'meta' => ['total' => $page->total(), 'per_page' => $page->perPage(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ];
        if ($request->boolean('facets', true)) {
            $payload['facets'] = $this->facets($request, $cur);
        }
        return response()->json($payload);
    }

    private function facets(Request $request, string $cur): array
    {
        $now = now()->toDateTimeString();
        $idsNoOptions = $this->filtered($request, ['options'])->select('products.id')->limit(5000)->pluck('id');
        $idsNoPrice = $this->filtered($request, ['price'])->select('products.id')->limit(5000)->pluck('id');
        $idsNoCategory = $this->filtered($request, ['category'])->select('products.id')->limit(5000)->pluck('id');

        $options = DB::table('product_option_values as v')
            ->join('product_options as o', 'o.id', '=', 'v.product_option_id')
            ->join('variant_option_value as vo', 'vo.product_option_value_id', '=', 'v.id')
            ->join('product_variants as pv', 'pv.id', '=', 'vo.product_variant_id')
            ->whereIn('o.product_id', $idsNoOptions)->whereNull('pv.deleted_at')->where('pv.is_active', true)
            ->groupBy('o.name', 'v.value')
            ->select('o.name', 'v.value', DB::raw('MAX(v.swatch) as swatch'), DB::raw('COUNT(DISTINCT o.product_id) as count'))->get()
            ->groupBy('name')->map(fn ($rows) => $rows->map(fn ($r) => ['value' => $r->value, 'swatch' => $r->swatch, 'count' => (int) $r->count])->values());

        $categories = DB::table('category_product as cp')->join('categories as c', 'c.id', '=', 'cp.category_id')
            ->whereIn('cp.product_id', $idsNoCategory)->where('c.is_active', true)
            ->groupBy('c.id', 'c.name', 'c.slug')->select('c.id', 'c.name', 'c.slug', DB::raw('COUNT(*) as count'))->get();

        $range = DB::table('products')->whereIn('id', $idsNoPrice)
            ->selectRaw('MIN('.$this->effectivePrice().') as min_price, MAX('.$this->effectivePrice().') as max_price', [$now, $now, $now, $now])->first();
        $base = config('shop.base_currency');

        return [
            'options' => $options,
            'categories' => $categories,
            'price_range' => [
                'currency' => $cur,
                'min' => $range?->min_price === null ? null : $this->pricing->convert((int) $range->min_price, $base, $cur),
                'max' => $range?->max_price === null ? null : $this->pricing->convert((int) $range->max_price, $base, $cur),
            ],
        ];
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $cur = $this->currency($request);
        $product = Product::active()->where('slug', $slug)->with([
            'images', 'options.values', 'variants' => fn ($q) => $q->where('is_active', true),
            'variants.prices', 'variants.levels', 'variants.images', 'variants.optionValues.option',
            'categories:id,name,slug', 'brand:id,name,slug',
        ])->first();

        if (! $product) {   // renamed product? send the client to the new slug
            $redirect = SlugRedirect::where('old_slug', $slug)->with('product:id,slug,status')->first();
            if ($redirect && $redirect->product && $redirect->product->status === 'active') {
                return response()->json(['redirect_to' => $redirect->product->slug], 301);
            }
            abort(404, 'Product not found.');
        }
        return response()->json(['data' => $this->presenter->detail($product, $cur)]);
    }

    public function related(Request $request, string $slug): JsonResponse
    {
        $product = Product::active()->where('slug', $slug)->firstOrFail();
        $catIds = $product->categories()->pluck('categories.id');
        $items = $this->baseQuery()->where('products.id', '!=', $product->id)
            ->whereHas('categories', fn ($c) => $c->whereIn('categories.id', $catIds))
            ->with($this->with())->orderByDesc('sold_count')->limit(8)->get();
        $cur = $this->currency($request);
        return response()->json(['data' => $items->map(fn ($p) => $this->presenter->card($p, $cur))]);
    }

    public function featured(Request $request): JsonResponse
    {
        $cur = $this->currency($request);
        $items = $this->baseQuery()->where('is_featured', true)->with($this->with())->orderBy('featured_position')->limit(12)->get();
        return response()->json(['data' => $items->map(fn ($p) => $this->presenter->card($p, $cur))]);
    }

    public function suggest(Request $request): JsonResponse
    {
        $request->validate(['q' => ['required', 'string', 'min:2', 'max:80']]);
        return response()->json(['data' => $this->search->suggest($request->query('q'))]);
    }

    public function categories(): JsonResponse
    {
        $all = Category::where('is_active', true)->orderBy('position')->get(['id', 'parent_id', 'name', 'slug', 'image_url', 'description', 'meta_title', 'meta_description']);
        $byParent = $all->groupBy('parent_id');
        $build = function ($parentId) use (&$build, $byParent) {
            return ($byParent[$parentId] ?? collect())->map(fn ($c) => $c->toArray() + ['children' => $build($c->id)])->values();
        };
        return response()->json(['data' => $build(null)]);
    }

    public function collections(): JsonResponse
    {
        return response()->json(['data' => ProductCollection::where('is_active', true)->get(['id', 'name', 'slug'])]);
    }

    public function collectionProducts(Request $request, string $slug): JsonResponse
    {
        $c = ProductCollection::where('is_active', true)->where('slug', $slug)->firstOrFail();
        $q = $this->baseQuery()->with($this->with());
        if ($c->type === 'manual') {
            $q->whereIn('products.id', $c->products()->pluck('products.id'));
        } else {
            $rules = $c->rules ?? [];
            foreach ($rules['tags'] ?? [] as $tag) {
                $q->whereRaw(\App\Support\Sql::text('products.tags').' LIKE ?', ['%'.addcslashes('"'.$tag.'"', '%_\\').'%']);
            }
            if (! empty($rules['category_ids'])) {
                $q->whereHas('categories', fn ($x) => $x->whereIn('categories.id', $rules['category_ids']));
            }
            if (isset($rules['max_price'])) {
                $q->where('base_price', '<=', $rules['max_price']);
            }
            if (isset($rules['min_price'])) {
                $q->where('base_price', '>=', $rules['min_price']);
            }
            if (! empty($rules['on_sale'])) {
                $q->whereNotNull('sale_price');
            }
        }
        $cur = $this->currency($request);
        $page = $q->orderByDesc('products.id')->paginate(24);
        return response()->json(['data' => $page->getCollection()->map(fn ($p) => $this->presenter->card($p, $cur)), 'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]]);
    }

    // ---------------------------------------------------------------- reviews

    public function reviews(string $slug): JsonResponse
    {
        $p = Product::active()->where('slug', $slug)->firstOrFail();
        $page = $p->reviews()->where('status', 'approved')->with('user:id,name')->latest()->paginate(10);
        return response()->json([
            'data' => $page->getCollection()->map(fn ($r) => ['id' => $r->id, 'rating' => $r->rating, 'title' => $r->title, 'body' => $r->body, 'author' => $this->firstName($r->user?->name), 'created_at' => $r->created_at]),
            'meta' => ['total' => $page->total(), 'avg' => (float) $p->rating_avg],
        ]);
    }

    /** Verified buyers only: the user must have a paid order containing this product. */
    public function storeReview(Request $request, string $slug): JsonResponse
    {
        $p = Product::active()->where('slug', $slug)->firstOrFail();
        $data = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'title' => ['nullable', 'string', 'max:120'], 'body' => ['nullable', 'string', 'max:3000']]);
        $user = $request->user();

        $orderItem = OrderItem::where('product_id', $p->id)->whereHas('order', fn ($o) => $o->where('user_id', $user->id)->where('payment_status', 'paid')->whereNotIn('status', ['cancelled', 'refunded']))->with('order')->first();
        abort_unless($orderItem, 403, 'Only customers who bought this product can review it.');
        abort_if(Review::where('product_id', $p->id)->where('user_id', $user->id)->exists(), 422, 'You already reviewed this product.');

        $review = Review::create($data + ['product_id' => $p->id, 'user_id' => $user->id, 'order_id' => $orderItem->order_id, 'status' => 'pending']);
        event(new ReviewSubmitted($review));
        return response()->json(['message' => 'Thanks! Your review will appear after moderation.'], 201);
    }

    private function firstName(?string $name): string
    {
        return $name ? explode(' ', trim($name))[0] : 'Customer';
    }
}
