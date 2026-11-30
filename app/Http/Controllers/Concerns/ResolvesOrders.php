<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Order;
use Illuminate\Http\Request;

trait ResolvesOrders
{
    /**
     * Owner (logged in) OR holder of the secret order token (from the confirmation email) may act on an order.
     * Anything else gets a plain 404, so order numbers cannot be probed (no IDOR).
     */
    protected function resolveOrder(Request $request, string $number): Order
    {
        $order = Order::where('number', $number)->first();
        abort_unless($order, 404, 'Order not found.');

        $user = $request->user('sanctum');
        if ($user && $order->user_id === $user->id) {
            return $order;
        }
        $token = (string) ($request->input('token') ?? $request->query('token', ''));
        if ($token !== '' && hash_equals((string) $order->getRawOriginal('public_token'), $token)) {
            return $order;
        }
        abort(404, 'Order not found.');
    }
}
