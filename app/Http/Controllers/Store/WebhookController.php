<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class WebhookController extends Controller
{
    public function handle(Request $request, string $provider, PaymentService $payments): JsonResponse
    {
        abort_unless(config("shop.payment_gateways.$provider"), 404);
        try {
            // Raw body is required for signature verification. Respond fast; real work happens on the queue.
            $payments->receiveWebhook($provider, $request->getContent(), $request);
        } catch (InvalidArgumentException $e) {
            Log::warning('Rejected webhook', ['provider' => $provider, 'ip' => $request->ip()]);
            return response()->json(['message' => 'Invalid signature.'], 401);
        }
        return response()->json(['received' => true]);
    }
}
