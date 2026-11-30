<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = User::query()->where('type', 'customer')->withCount(['orders as orders_count' => fn ($o) => $o->whereNotNull('paid_at')]);
        if ($s = trim((string) $request->query('q'))) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like));
        }
        $page = $q->latest('id')->paginate(min(100, $request->integer('per_page', 25)));
        return response()->json(['data' => $page->getCollection()->map(fn ($u) => $u->only(['id', 'name', 'email', 'phone', 'status', 'created_at', 'last_login_at', 'orders_count'])), 'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]]);
    }

    public function show(User $user): JsonResponse
    {
        abort_unless($user->type === 'customer', 404);
        $orders = Order::where(fn ($q) => $q->where('user_id', $user->id)->orWhere('email', $user->email))->latest('id')->limit(50)->get(['id', 'number', 'status', 'payment_status', 'total', 'currency', 'placed_at', 'paid_at']);
        $ltv = Order::where('email', $user->email)->whereNotNull('paid_at')->selectRaw('currency, SUM(total - amount_refunded) as net, COUNT(*) as orders')->groupBy('currency')->get();
        return response()->json(['data' => [
            'user' => $user->only(['id', 'name', 'email', 'phone', 'status', 'created_at', 'last_login_at', 'marketing_opt_in', 'locale']),
            'addresses' => $user->addresses,
            'orders' => $orders,
            'lifetime_value' => $ltv,
        ]]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        abort_unless($user->type === 'customer', 404);
        $d = $request->validate(['status' => ['sometimes', 'in:active,suspended'], 'name' => ['sometimes', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:32']]);
        if (($d['status'] ?? null) === 'suspended') {
            $user->tokens()->delete();
        }
        $user->forceFill($d)->save();
        AuditLog::record('customer.updated', $user, $d);
        return response()->json(['data' => $user->only(['id', 'name', 'email', 'status'])]);
    }

    public function export(): StreamedResponse
    {
        AuditLog::record('customers.exported');
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'name', 'email', 'phone', 'joined', 'marketing_opt_in']);
            User::where('type', 'customer')->orderBy('id')->chunk(500, function ($chunk) use ($out) {
                foreach ($chunk as $u) {
                    $safe = fn ($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : $v;
                    fputcsv($out, [$u->id, $safe($u->name), $u->email, $safe($u->phone), $u->created_at, (int) $u->marketing_opt_in]);
                }
            });
            fclose($out);
        }, 'customers-'.date('Ymd').'.csv', ['Content-Type' => 'text/csv']);
    }
}
