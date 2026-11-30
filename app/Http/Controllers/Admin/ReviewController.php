<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = Review::query()->with(['user:id,name', 'product:id,name']);
        $q->where('status', $request->query('status', 'pending'));
        return response()->json(['data' => $q->latest('id')->paginate(30)]);
    }

    public function moderate(Request $request, Review $review): JsonResponse
    {
        $d = $request->validate(['status' => ['required', 'in:approved,rejected']]);
        $review->update($d);
        $stats = Review::where('product_id', $review->product_id)->where('status', 'approved')->selectRaw('COUNT(*) c, AVG(rating) a')->first();
        Product::where('id', $review->product_id)->update(['rating_count' => (int) $stats->c, 'rating_avg' => round((float) $stats->a, 2)]);
        return response()->json(['data' => $review->fresh()]);
    }
}
