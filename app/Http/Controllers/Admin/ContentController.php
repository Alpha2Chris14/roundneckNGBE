<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Page;
use App\Models\Post;
use App\Models\PostRevision;
use App\Support\Html;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ContentController extends Controller
{
    public function posts(Request $request): JsonResponse
    {
        $q = Post::query()->with('author:id,name');
        if ($s = $request->query('status')) {
            $q->where('status', $s);
        }
        return response()->json(['data' => $q->latest('id')->paginate(25)->makeVisible('preview_token')]);
    }

    public function showPost(Post $post): JsonResponse
    {
        return response()->json(['data' => $post->makeVisible('preview_token')]);
    }

    public function storePost(Request $request): JsonResponse
    {
        $d = $this->postRules($request);
        $d['body'] = Html::clean($d['body']);
        $d['slug'] = $this->uniqueSlug(Post::class, $d['slug'] ?? $d['title']);
        $d['author_id'] = $request->user()->id;
        $d['preview_token'] = Str::random(32);
        $d = $this->applyPublishRules($request, $d);
        $post = Post::create($d);
        AuditLog::record('post.created', $post);
        return response()->json(['data' => $post->makeVisible('preview_token')], 201);
    }

    public function updatePost(Request $request, Post $post): JsonResponse
    {
        $d = $this->postRules($request, true);
        PostRevision::create(['post_id' => $post->id, 'title' => $post->title, 'body' => $post->body, 'edited_by' => $request->user()->id]);   // revision history
        if (isset($d['body'])) {
            $d['body'] = Html::clean($d['body']);
        }
        if (isset($d['slug'])) {
            $d['slug'] = $this->uniqueSlug(Post::class, $d['slug'], $post->id);
        }
        $d = $this->applyPublishRules($request, $d + ['status' => $post->status]);
        $post->update($d);
        AuditLog::record('post.updated', $post);
        return response()->json(['data' => $post->fresh()->makeVisible('preview_token')]);
    }

    public function revisions(Post $post): JsonResponse
    {
        return response()->json(['data' => PostRevision::where('post_id', $post->id)->latest('id')->limit(50)->get(['id', 'title', 'edited_by', 'created_at'])]);
    }

    public function restoreRevision(Request $request, Post $post, PostRevision $revision): JsonResponse
    {
        abort_unless($revision->post_id === $post->id, 404);
        PostRevision::create(['post_id' => $post->id, 'title' => $post->title, 'body' => $post->body, 'edited_by' => $request->user()->id]);
        $post->update(['title' => $revision->title, 'body' => $revision->body]);
        return response()->json(['data' => $post->fresh()]);
    }

    public function destroyPost(Post $post): JsonResponse
    {
        $post->delete();
        AuditLog::record('post.deleted', null, ['title' => $post->title]);
        return response()->json(['message' => 'Post deleted.']);
    }

    /** Publishing / scheduling needs content.publish, not just content.manage. */
    private function applyPublishRules(Request $request, array $d): array
    {
        $status = $d['status'] ?? 'draft';
        if (in_array($status, ['published', 'scheduled'], true)) {
            abort_unless($request->user()->hasPermission('content.publish'), 403, 'You cannot publish content.');
            if ($status === 'published' && empty($d['published_at'])) {
                $d['published_at'] = now();
            }
            if ($status === 'scheduled') {
                abort_if(empty($d['published_at']), 422, 'Choose a publish date for scheduled posts.');
            }
        }
        return $d;
    }

    private function postRules(Request $request, bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';
        return $request->validate([
            'title' => [$r, 'string', 'max:255'], 'slug' => ['sometimes', 'string', 'max:255'], 'excerpt' => ['nullable', 'string', 'max:500'], 'body' => [$r, 'string', 'max:200000'],
            'cover_url' => ['nullable', 'url', 'max:500'], 'category' => ['nullable', 'string', 'max:80'], 'tags' => ['nullable', 'array', 'max:20'], 'tags.*' => ['string', 'max:40'],
            'related_product_ids' => ['nullable', 'array', 'max:12'], 'related_product_ids.*' => ['integer', 'exists:products,id'],
            'status' => ['sometimes', Rule::in(['draft', 'scheduled', 'published'])], 'published_at' => ['nullable', 'date'],
            'meta_title' => ['nullable', 'string', 'max:255'], 'meta_description' => ['nullable', 'string', 'max:320'], 'canonical_url' => ['nullable', 'url'], 'og_image_url' => ['nullable', 'url'],
        ]);
    }

    // ---- static pages
    public function pages(): JsonResponse
    {
        return response()->json(['data' => Page::orderBy('title')->get()]);
    }

    public function savePage(Request $request, ?Page $page = null): JsonResponse
    {
        $d = $request->validate([
            'title' => ['required', 'string', 'max:255'], 'slug' => ['sometimes', 'string', 'max:255'], 'body' => ['required', 'string', 'max:200000'],
            'status' => ['sometimes', Rule::in(['draft', 'published'])], 'meta_title' => ['nullable', 'string', 'max:255'], 'meta_description' => ['nullable', 'string', 'max:320'],
        ]);
        $d['body'] = Html::clean($d['body']);
        $d['slug'] = $this->uniqueSlug(Page::class, $d['slug'] ?? $d['title'], $page?->id);
        $page = $page?->exists ? tap($page)->update($d) : Page::create($d);
        return response()->json(['data' => $page], 201);
    }

    public function destroyPage(Page $page): JsonResponse
    {
        $page->delete();
        return response()->json(['message' => 'Page deleted.']);
    }

    private function uniqueSlug(string $model, string $value, ?int $ignore = null): string
    {
        $base = Str::slug($value) ?: 'item';
        $slug = $base;
        $i = 2;
        while ($model::query()->when(method_exists($model, 'withTrashed'), fn ($q) => $q->withTrashed())->where('slug', $slug)->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))->exists()) {
            $slug = $base.'-'.$i++;
        }
        return $slug;
    }
}
