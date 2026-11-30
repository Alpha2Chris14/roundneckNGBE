<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Models\Post;
use App\Models\Product;
use App\Services\Catalog\PricingService;
use App\Services\Catalog\ProductPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContentController extends Controller
{
    public function posts(Request $request): JsonResponse
    {
        $q = Post::published()->with('author:id,name');
        if ($c = $request->query('category')) {
            $q->where('category', $c);
        }
        if ($t = $request->query('tag')) {
            $q->whereRaw(\App\Support\Sql::text('tags').' LIKE ?', ['%'.addcslashes('"'.$t.'"', '%_\\').'%']);
        }
        $page = $q->orderByDesc('published_at')->paginate(12, ['id', 'author_id', 'title', 'slug', 'excerpt', 'cover_url', 'category', 'tags', 'published_at']);
        return response()->json(['data' => $page->getCollection(), 'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]]);
    }

    public function post(Request $request, string $slug, ProductPresenter $presenter, PricingService $pricing): JsonResponse
    {
        $q = Post::where('slug', $slug)->with('author:id,name');
        // draft preview with the secret token
        $post = $request->filled('preview') ? $q->where('preview_token', $request->query('preview'))->first() : (clone $q)->published()->first();
        abort_unless($post, 404, 'Post not found.');

        $cur = $pricing->isEnabled(strtoupper((string) $request->header('X-Currency'))) ? strtoupper($request->header('X-Currency')) : config('shop.base_currency');
        $related = $post->related_product_ids
            ? Product::active()->whereIn('id', $post->related_product_ids)->with(['images', 'variants' => fn ($v) => $v->where('is_active', true), 'variants.prices', 'variants.levels'])->get()->map(fn ($p) => $presenter->card($p, $cur))
            : [];
        return response()->json(['data' => $post->makeHidden('preview_token'), 'related_products' => $related,
            'seo' => ['title' => $post->meta_title ?: $post->title, 'description' => $post->meta_description ?: $post->excerpt, 'canonical_url' => $post->canonical_url, 'og_image' => $post->og_image_url ?: $post->cover_url]]);
    }

    public function page(string $slug): JsonResponse
    {
        $p = Page::where('slug', $slug)->where('status', 'published')->firstOrFail();
        return response()->json(['data' => $p, 'seo' => ['title' => $p->meta_title ?: $p->title, 'description' => $p->meta_description]]);
    }

    /** Sitemap data for the storefront's sitemap.xml generator. */
    public function sitemap(): JsonResponse
    {
        return response()->json(['data' => [
            'products' => Product::active()->get(['slug', 'updated_at']),
            'posts' => Post::published()->get(['slug', 'updated_at']),
            'pages' => Page::where('status', 'published')->get(['slug', 'updated_at']),
        ]]);
    }

    public function rss(): JsonResponse
    {
        return response()->json(['data' => Post::published()->orderByDesc('published_at')->limit(30)->get(['title', 'slug', 'excerpt', 'published_at'])]);
    }
}
