<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Look;
use App\Models\Setting;
use App\Services\Catalog\PricingService;
use App\Services\Catalog\ProductPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LookController extends Controller
{
    public function index(Request $request, ProductPresenter $products, PricingService $pricing): JsonResponse
    {
        $currency = strtoupper((string) $request->header('X-Currency', config('shop.base_currency')));
        if (! $pricing->isEnabled($currency)) {
            $currency = config('shop.base_currency');
        }

        $looks = Look::query()
            ->where('is_active', true)
            ->whereNotNull('image_url')
            ->with([
                'pins.product.images',
                'pins.product.variants.prices',
                'pins.product.variants.levels',
                'pins.productVariant.images',
                'pins.productVariant.prices',
                'pins.productVariant.levels',
            ])
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(function (Look $look) use ($currency, $products, $pricing): array {
                $pins = [];
                $pieces = [];

                foreach ($look->pins as $pin) {
                    $product = $pin->product;
                    if (! $product || $product->status !== 'active') {
                        continue;
                    }

                    $piece = $products->card($product, $currency);
                    $variant = $pin->productVariant;
                    if ($variant && (int) $variant->product_id === (int) $product->id && $variant->is_active) {
                        $variant->setRelation('product', $product);
                        $price = $pricing->unitPrice($variant, $currency);
                        $available = $variant->levels->sum(fn ($level) => $level->on_hand - $level->reserved);
                        $piece['variant_id'] = $variant->id;
                        $piece['variant_title'] = $variant->title;
                        $piece['price_from'] = $price['price'];
                        $piece['original_price_from'] = $price['original'];
                        $piece['on_sale'] = $price['on_sale'];
                        $piece['in_stock'] = ! $product->track_stock || $product->allow_backorder || $available > 0;
                        $piece['image'] = $variant->images->first()?->url ?? $piece['image'];
                    } else {
                        $piece['variant_id'] = null;
                        $piece['variant_title'] = null;
                    }

                    $pieces[] = $piece;
                    $pins[] = [
                        'id' => $pin->id,
                        'number' => $pin->position,
                        'x' => (float) $pin->x,
                        'y' => (float) $pin->y,
                        'label' => $pin->label ?: $product->name,
                        'product_id' => $product->id,
                        'product_slug' => $product->slug,
                        'variant_id' => $piece['variant_id'],
                    ];
                }

                return [
                    'id' => $look->id,
                    'title' => $look->title,
                    'slug' => $look->slug,
                    'image_url' => $look->image_url,
                    'instagram_handle' => $look->instagram_handle,
                    'pins' => $pins,
                    'pieces' => $pieces,
                ];
            })
            ->values();

        return response()->json(['data' => $looks, 'settings' => Setting::get('runway')]);
    }
}
