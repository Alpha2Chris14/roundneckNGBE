<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NotificationLog;
use App\Models\NotificationTemplate;
use App\Services\Notifications\DefaultTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /** The bell in the dashboard: per-staff notifications. */
    public function mine(Request $request): JsonResponse
    {
        $u = $request->user();
        return response()->json(['unread' => $u->unreadNotifications()->count(), 'data' => $u->notifications()->latest()->limit(50)->get()->map(fn ($n) => [
            'id' => $n->id, 'kind' => $n->data['kind'] ?? null, 'title' => $n->data['title'] ?? '', 'body' => $n->data['body'] ?? null, 'url' => $n->data['url'] ?? null, 'read' => $n->read_at !== null, 'at' => $n->created_at,
        ])]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $request->user()->notifications()->where('id', $id)->first()?->markAsRead();
        return response()->json(['message' => 'ok']);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications->markAsRead();
        return response()->json(['message' => 'ok']);
    }

    public function templates(): JsonResponse
    {
        $custom = NotificationTemplate::where('channel', 'mail')->get()->keyBy('key');
        $rows = [];
        foreach (DefaultTemplates::all() as $key => [$subject, $body]) {
            $t = $custom[$key] ?? null;
            $rows[] = ['key' => $key, 'channel' => 'mail', 'subject' => $t->subject ?? $subject, 'body' => $t->body ?? $body, 'is_active' => $t->is_active ?? true, 'customised' => $t !== null];
        }
        return response()->json(['data' => $rows, 'variables' => ['name', 'order_number', 'total', 'track_url', 'tracking_number', 'carrier', 'reason', 'payment_instructions', 'refund_amount', 'cart_url', 'store']]);
    }

    public function saveTemplate(Request $request, string $key): JsonResponse
    {
        abort_unless(array_key_exists($key, DefaultTemplates::all()), 404);
        $d = $request->validate(['subject' => ['required', 'string', 'max:255'], 'body' => ['required', 'string', 'max:10000'], 'is_active' => ['sometimes', 'boolean']]);
        $t = NotificationTemplate::updateOrCreate(['key' => $key, 'channel' => 'mail'], $d);
        return response()->json(['data' => $t]);
    }

    public function resetTemplate(string $key): JsonResponse
    {
        NotificationTemplate::where('key', $key)->delete();
        return response()->json(['message' => 'Template reset to default.']);
    }

    public function logs(): JsonResponse
    {
        return response()->json(['data' => NotificationLog::latest('id')->paginate(50)]);
    }
}
