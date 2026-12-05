<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ProductImageController extends Controller
{
    public function store(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'images' => ['nullable', 'array', 'max:10', 'required_without:image_urls'],
            // mimes checks the real file content type; SVG is intentionally not allowed (script injection risk)
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120', 'dimensions:max_width=8000,max_height=8000'],
            'image_urls' => ['nullable', 'array', 'max:10', 'required_without:images'],
            'image_urls.*' => ['required', 'url:https', 'max:2048'],
            'alt' => ['nullable', 'string', 'max:255'],
            'variant_id' => ['nullable', 'integer'],
        ]);
        $files = $data['images'] ?? [];
        $urls = $data['image_urls'] ?? [];
        abort_if(count($files) + count($urls) > 10, 422, 'Add up to 10 images at a time.');

        $variantId = $request->input('variant_id');
        if ($variantId) {
            abort_unless($product->variants()->whereKey($variantId)->exists(), 422, 'That variant does not belong to this product.');
        }
        $disk = Storage::disk(config('shop.media_disk'));
        $pos = (int) $product->images()->max('position');
        $created = [];
        foreach ($files as $file) {
            $path = $file->storeAs("products/{$product->id}", bin2hex(random_bytes(12)).'.'.$file->guessExtension(), config('shop.media_disk'));
            $created[] = $product->images()->create([
                'path' => $path, 'url' => $disk->url($path), 'alt' => $request->input('alt'),
                'position' => ++$pos, 'product_variant_id' => $variantId,
            ]);
        }
        foreach ($urls as $url) {
            $created[] = $product->images()->create([
                'path' => $url, 'url' => $url, 'alt' => $request->input('alt'),
                'position' => ++$pos, 'product_variant_id' => $variantId,
            ]);
        }

        return response()->json(['data' => $created], 201);
    }

    public function update(Request $request, Product $product, ProductImage $image): JsonResponse
    {
        abort_unless($image->product_id === $product->id, 404);
        $data = $request->validate(['alt' => ['nullable', 'string', 'max:255'], 'variant_id' => ['nullable', 'integer']]);
        if (! empty($data['variant_id'])) {
            abort_unless($product->variants()->whereKey($data['variant_id'])->exists(), 422, 'That variant does not belong to this product.');
        }
        $image->update(['alt' => $data['alt'] ?? $image->alt, 'product_variant_id' => $data['variant_id'] ?? null]);

        return response()->json(['data' => $image]);
    }

    public function reorder(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']]);
        foreach (array_values($data['ids']) as $pos => $id) {
            $product->images()->whereKey($id)->update(['position' => $pos]);
        }

        return response()->json(['message' => 'Reordered.']);
    }

    public function destroy(Product $product, ProductImage $image): JsonResponse
    {
        abort_unless($image->product_id === $product->id, 404);
        if (! filter_var($image->path, FILTER_VALIDATE_URL)) {
            Storage::disk(config('shop.media_disk'))->delete($image->path);
        }
        $image->delete();

        return response()->json(['message' => 'Image removed.']);
    }
}
