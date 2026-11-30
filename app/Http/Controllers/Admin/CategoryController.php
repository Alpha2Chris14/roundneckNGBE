<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ProductCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Category::withCount('products')->orderBy('position')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->rules($request);
        $data['slug'] = $this->slug($data['slug'] ?? $data['name']);
        $cat = Category::create($data);
        AuditLog::record('category.created', $cat);
        return response()->json(['data' => $cat], 201);
    }

    public function update(Request $request, Category $category): JsonResponse
    {
        $data = $this->rules($request, $category);
        if (isset($data['parent_id'])) {
            abort_if(in_array((int) $data['parent_id'], $category->descendantIds(), true), 422, 'A category cannot be its own parent or child.');
        }
        if (isset($data['slug'])) {
            $data['slug'] = $this->slug($data['slug'], $category->id);
        }
        $category->update($data);
        return response()->json(['data' => $category->fresh()]);
    }

    public function destroy(Category $category): JsonResponse
    {
        abort_if($category->children()->exists(), 422, 'Move or delete the sub-categories first.');
        $category->products()->detach();
        $category->delete();
        AuditLog::record('category.deleted', null, ['name' => $category->name]);
        return response()->json(['message' => 'Category deleted.']);
    }

    private function rules(Request $request, ?Category $c = null): array
    {
        return $request->validate([
            'name' => [$c ? 'sometimes' : 'required', 'string', 'max:120'], 'slug' => ['sometimes', 'string', 'max:160'],
            'parent_id' => ['nullable', 'exists:categories,id'], 'description' => ['nullable', 'string', 'max:5000'],
            'image_url' => ['nullable', 'url', 'max:500'], 'position' => ['sometimes', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean'],
            'meta_title' => ['nullable', 'string', 'max:255'], 'meta_description' => ['nullable', 'string', 'max:320'],
        ]);
    }

    private function slug(string $value, ?int $ignore = null): string
    {
        $base = Str::slug($value) ?: 'category';
        $slug = $base;
        $i = 2;
        while (Category::where('slug', $slug)->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))->exists()) {
            $slug = $base.'-'.$i++;
        }
        return $slug;
    }

    // ---- brands & collections (small enough to live here)

    public function brands(): JsonResponse
    {
        return response()->json(['data' => Brand::orderBy('name')->get()]);
    }

    public function storeBrand(Request $request): JsonResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:120', 'unique:brands,name']]);
        return response()->json(['data' => Brand::create($d + ['slug' => Str::slug($d['name'])])], 201);
    }

    public function collections(): JsonResponse
    {
        return response()->json(['data' => ProductCollection::withCount('products')->get()]);
    }

    public function storeCollection(Request $request): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'type' => ['required', Rule::in(['manual', 'rule'])],
            'rules' => ['nullable', 'array'], 'product_ids' => ['sometimes', 'array'], 'product_ids.*' => ['integer', 'exists:products,id'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        $c = ProductCollection::create(['name' => $d['name'], 'slug' => Str::slug($d['name']).'-'.Str::lower(Str::random(4)), 'type' => $d['type'], 'rules' => $d['rules'] ?? null, 'is_active' => $d['is_active'] ?? true]);
        if (! empty($d['product_ids'])) {
            $c->products()->sync($d['product_ids']);
        }
        return response()->json(['data' => $c], 201);
    }

    public function destroyCollection(ProductCollection $collection): JsonResponse
    {
        $collection->delete();
        return response()->json(['message' => 'Collection deleted.']);
    }
}
