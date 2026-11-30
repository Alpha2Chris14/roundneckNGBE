<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InventoryMovement;
use App\Models\ProductVariant;
use App\Services\Catalog\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    public function __construct(private InventoryService $inventory) {}

    public function index(Request $request): JsonResponse
    {
        $q = ProductVariant::query()->with(['product:id,name,low_stock_threshold,track_stock', 'levels']);
        if ($s = $request->query('q')) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->where('sku', 'like', $like)->orWhereHas('product', fn ($p) => $p->where('name', 'like', $like)));
        }
        $page = $q->orderBy('id')->paginate(min(100, $request->integer('per_page', 50)));
        $rows = $page->getCollection()->map(function ($v) {
            $onHand = $v->levels->sum('on_hand');
            $reserved = $v->levels->sum('reserved');
            return ['variant_id' => $v->id, 'sku' => $v->sku, 'title' => $v->title, 'product' => $v->product->name, 'product_id' => $v->product_id,
                'on_hand' => $onHand, 'reserved' => $reserved, 'available' => $onHand - $reserved,
                'low' => $v->product->track_stock && ($onHand - $reserved) <= $v->product->low_stock_threshold];
        });
        if ($request->boolean('low_only')) {
            $rows = $rows->where('low', true)->values();
        }
        return response()->json(['data' => $rows, 'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]]);
    }

    public function adjust(Request $request, ProductVariant $variant): JsonResponse
    {
        $data = $request->validate(['on_hand' => ['required', 'integer', 'min:0'], 'reason' => ['required', 'string', 'max:255'], 'type' => ['sometimes', 'in:adjustment,restock,correction']]);
        $variant->load('product');
        $this->inventory->setOnHand($variant, $data['on_hand'], $data['reason'], $request->user()->id, $data['type'] ?? 'adjustment');
        return response()->json(['on_hand' => $this->inventory->onHand($variant), 'available' => $this->inventory->available($variant)]);
    }

    public function movements(ProductVariant $variant): JsonResponse
    {
        return response()->json(['data' => InventoryMovement::where('product_variant_id', $variant->id)->latest('id')->paginate(50)]);
    }
}
