<?php

namespace App\Http\Controllers\Admin;

use App\Events\MessageSent;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = Conversation::query()->with('assignee:id,name')->withCount(['messages as unread_count' => fn ($m) => $m->where('sender_type', 'customer')->whereNull('read_at')]);
        if ($s = $request->query('status')) {
            $q->where('status', $s);
        }
        if ($request->boolean('mine')) {
            $q->where('assigned_to', $request->user()->id);
        }
        if ($request->boolean('unassigned')) {
            $q->whereNull('assigned_to');
        }
        $page = $q->orderByDesc('last_message_at')->paginate(30);
        return response()->json(['data' => $page->getCollection(), 'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage()], 'canned_replies' => Setting::get('canned_replies', [])]);
    }

    public function show(Conversation $conversation): JsonResponse
    {
        $conversation->messages()->where('sender_type', 'customer')->whereNull('read_at')->update(['read_at' => now()]);
        $order = $conversation->order_id ? Order::find($conversation->order_id, ['id', 'number', 'status', 'payment_status', 'total', 'currency']) : null;   // order context sidebar
        return response()->json(['data' => $conversation->load('messages', 'assignee:id,name')->makeVisible('token'), 'order' => $order]);
    }

    public function reply(Request $request, Conversation $conversation): JsonResponse
    {
        $d = $request->validate(['message' => ['required', 'string', 'max:4000'], 'internal' => ['sometimes', 'boolean']]);
        $internal = (bool) ($d['internal'] ?? false);
        $m = $conversation->messages()->create(['sender_type' => $internal ? 'note' : 'staff', 'sender_id' => $request->user()->id, 'body' => $d['message']]);
        if (! $internal) {
            $conversation->update(['status' => 'waiting', 'last_message_at' => now(), 'first_response_at' => $conversation->first_response_at ?? now(), 'assigned_to' => $conversation->assigned_to ?? $request->user()->id]);
            broadcast(new MessageSent($m))->toOthers();
        }
        return response()->json(['data' => $m], 201);
    }

    public function update(Request $request, Conversation $conversation): JsonResponse
    {
        $d = $request->validate(['status' => ['sometimes', 'in:open,waiting,resolved'], 'assigned_to' => ['nullable', 'exists:users,id']]);
        if (array_key_exists('assigned_to', $d) && $d['assigned_to']) {
            abort_unless($request->user()->hasPermission('support.assign'), 403, 'You cannot assign conversations.');
            abort_unless(\App\Models\User::whereKey($d['assigned_to'])->where('type', 'staff')->exists(), 422, 'Assignee must be a staff member.');
        }
        if (($d['status'] ?? null) === 'resolved') {
            $d['resolved_at'] = now();
        }
        $conversation->update($d);
        return response()->json(['data' => $conversation->fresh()]);
    }
}
