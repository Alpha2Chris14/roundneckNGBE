<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Look;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LookController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Look::withCount('pins')->orderBy('position')->orderBy('id')->get(),
        ]);
    }

    public function show(Look $look): JsonResponse
    {
        $look->load([
            'pins.product:id,name',
            'pins.product.variants:id,product_id,title,is_active',
            'pins.productVariant:id,product_id,title',
        ]);
        $data = $look->only(['id', 'title', 'slug', 'image_url', 'is_active', 'position', 'instagram_handle']);
        $data['pins'] = $look->pins->map(fn ($pin) => [
            'id' => $pin->id,
            'product_id' => $pin->product_id,
            'variant_id' => $pin->product_variant_id,
            'variant_title' => $pin->productVariant?->title,
            'label' => $pin->label,
            'x' => (float) $pin->x,
            'y' => (float) $pin->y,
            'product' => $pin->product ? [
                'id' => $pin->product->id,
                'name' => $pin->product->name,
                'variants' => $pin->product->variants
                    ->where('is_active', true)
                    ->map(fn ($variant) => ['id' => $variant->id, 'title' => $variant->title])
                    ->values(),
            ] : null,
        ])->values();

        return response()->json(['data' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $look = DB::transaction(function () use ($data): Look {
            $look = Look::create([
                'title' => $data['title'],
                'slug' => $this->uniqueSlug($data['title']),
                'instagram_handle' => $data['instagram_handle'] ?? null,
                'position' => (Look::max('position') ?? 0) + 1,
                'is_active' => $data['is_active'],
            ]);
            $this->syncPins($look, $data['pins']);

            return $look->loadCount('pins');
        });
        AuditLog::record('look.created', $look);

        return response()->json(['data' => $look], 201);
    }

    public function update(Request $request, Look $look): JsonResponse
    {
        $data = $this->validated($request);
        DB::transaction(function () use ($data, $look): void {
            $look->update([
                'title' => $data['title'],
                'slug' => $this->uniqueSlug($data['title'], $look->id),
                'instagram_handle' => $data['instagram_handle'] ?? null,
                'is_active' => $data['is_active'],
            ]);
            $this->syncPins($look, $data['pins']);
        });
        $look->loadCount('pins');
        AuditLog::record('look.updated', $look);

        return response()->json(['data' => $look->fresh()->loadCount('pins')]);
    }

    public function image(Request $request, Look $look): JsonResponse
    {
        $data = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:max_width=8000,max_height=8000'],
        ]);
        $disk = Storage::disk(config('shop.media_disk'));
        $oldPath = $look->image_path;
        $path = $data['image']->store("looks/{$look->id}", config('shop.media_disk'));
        $look->update([
            'image_path' => $path,
            'image_url' => $disk->url($path),
        ]);

        if ($oldPath && $oldPath !== $path) {
            $disk->delete($oldPath);
        }

        AuditLog::record('look.image_uploaded', $look);

        return response()->json(['data' => $look->only(['id', 'image_url'])]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['required', 'integer', 'distinct', 'exists:looks,id'],
        ]);
        $lookCount = Look::count();
        if (count($data['ids']) !== $lookCount) {
            throw ValidationException::withMessages(['ids' => 'Include every look exactly once.']);
        }

        DB::transaction(function () use ($data): void {
            foreach ($data['ids'] as $index => $id) {
                Look::whereKey($id)->update(['position' => $index + 1]);
            }
        });
        AuditLog::record('look.reordered', null, ['ids' => $data['ids']]);

        return response()->json(['message' => 'Looks reordered.']);
    }

    public function destroy(Look $look): JsonResponse
    {
        if ($look->image_path) {
            Storage::disk(config('shop.media_disk'))->delete($look->image_path);
        }
        $look->delete();
        AuditLog::record('look.deleted', null, ['look_id' => $look->id, 'title' => $look->title]);

        return response()->json(['message' => 'Look deleted.']);
    }

    /**
     * @return array{title: string, instagram_handle: ?string, is_active: bool, pins: array<int, array{product_id: int, variant_id: ?int, label: ?string, x: float, y: float}>}
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'instagram_handle' => ['nullable', 'string', 'max:100'],
            'is_active' => ['required', 'boolean'],
            'pins' => ['required', 'array', 'max:12'],
            'pins.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'pins.*.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'pins.*.label' => ['nullable', 'string', 'max:60'],
            'pins.*.x' => ['required', 'numeric', 'between:0,100'],
            'pins.*.y' => ['required', 'numeric', 'between:0,100'],
        ]);
        $pins = $data['pins'];
        $products = Product::whereIn('id', collect($pins)->pluck('product_id')->unique())->get()->keyBy('id');
        $variants = ProductVariant::whereIn('id', collect($pins)->pluck('variant_id')->filter()->unique())->get()->keyBy('id');

        foreach ($pins as $index => $pin) {
            $product = $products->get($pin['product_id']);
            if (! $product || $product->status !== 'active') {
                throw ValidationException::withMessages(["pins.$index.product_id" => 'Choose an active product.']);
            }

            if (isset($pin['variant_id'])) {
                $variant = $variants->get($pin['variant_id']);
                if (! $variant || (int) $variant->product_id !== (int) $product->id || ! $variant->is_active) {
                    throw ValidationException::withMessages(["pins.$index.variant_id" => 'Choose an active variant belonging to this product.']);
                }
            }
        }

        return $data;
    }

    /**
     * @param  array<int, array{product_id: int, variant_id?: ?int, label?: ?string, x: float, y: float}>  $pins
     */
    private function syncPins(Look $look, array $pins): void
    {
        $look->pins()->delete();
        foreach ($pins as $position => $pin) {
            $look->pins()->create([
                'product_id' => $pin['product_id'],
                'product_variant_id' => $pin['variant_id'] ?? null,
                'label' => $pin['label'] ?? null,
                'x' => $pin['x'],
                'y' => $pin['y'],
                'position' => $position + 1,
            ]);
        }
    }

    private function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'look';
        $slug = $base;
        $suffix = 2;

        while (Look::where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
