<?php

namespace App\Http\Controllers\Store;

use App\Events\ConversationStarted;
use App\Events\MessageSent;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Customer-side chat. Guests are identified by the secret conversation token returned when they start one. */
class SupportController extends Controller
{
    private function find(Request $request, string $token): Conversation
    {
        $c = Conversation::where('token', $token)->first();
        abort_unless($c, 404);
        return $c;   // possession of the unguessable token is the credential (guests have no account)
    }

    public function start(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        $d = $request->validate([
            'email' => [$user ? 'nullable' : 'required', 'email'], 'name' => ['nullable', 'string', 'max:120'], 'subject' => ['nullable', 'string', 'max:190'],
            'message' => ['required', 'string', 'max:4000'], 'order_number' => ['nullable', 'string', 'max:40'],
        ]);
        $orderId = null;
        if (! empty($d['order_number'])) {
            $o = Order::where('number', $d['order_number'])->first();
            $mine = $o && (($user && $o->user_id === $user->id) || strtolower($o->email) === strtolower($d['email'] ?? $user?->email ?? ''));
            $orderId = $mine ? $o->id : null;   // never link someone else's order
        }
        $c = Conversation::create([
            'token' => 'cv_'.Str::random(32), 'user_id' => $user?->id, 'email' => strtolower($d['email'] ?? $user->email), 'name' => $d['name'] ?? $user?->name,
            'subject' => $d['subject'] ?? Str::limit($d['message'], 60), 'status' => 'open', 'order_id' => $orderId, 'last_message_at' => now(),
        ]);
        $m = $c->messages()->create(['sender_type' => 'customer', 'sender_id' => $user?->id, 'body' => $d['message']]);
        event(new ConversationStarted($c));
        broadcast(new MessageSent($m))->toOthers();
        return response()->json(['data' => ['token' => $c->token, 'id' => $c->id]], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        return response()->json(['data' => Conversation::where('user_id', $request->user()->id)->latest('last_message_at')->get(['id', 'subject', 'status', 'last_message_at'])->each->makeVisible('token')]);
    }

    public function show(Request $request, string $token): JsonResponse
    {
        $c = $this->find($request, $token);
        return response()->json(['data' => ['id' => $c->id, 'subject' => $c->subject, 'status' => $c->status,
            'messages' => $c->messages()->whereIn('sender_type', ['customer', 'staff'])->get(['id', 'sender_type', 'body', 'created_at'])]]);
    }

    public function send(Request $request, string $token): JsonResponse
    {
        $c = $this->find($request, $token);
        $d = $request->validate(['message' => ['required', 'string', 'max:4000']]);
        $m = $c->messages()->create(['sender_type' => 'customer', 'sender_id' => $request->user('sanctum')?->id, 'body' => $d['message']]);
        $c->update(['status' => 'open', 'last_message_at' => now(), 'resolved_at' => null]);
        broadcast(new MessageSent($m))->toOthers();
        return response()->json(['data' => $m->only(['id', 'sender_type', 'body', 'created_at'])], 201);
    }
}
