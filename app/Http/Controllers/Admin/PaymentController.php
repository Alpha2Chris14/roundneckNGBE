<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentProof;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PaymentController extends Controller
{
    public function __construct(private PaymentService $payments) {}

    public function index(Request $request): JsonResponse
    {
        $q = Payment::query()->with('order:id,number,email');
        foreach (['status', 'method_code'] as $f) {
            if ($v = $request->query($f)) {
                $q->where($f, $v);
            }
        }
        return response()->json(['data' => $q->latest('id')->paginate(30)]);
    }

    /** The queue the shop owner works through every day. Oldest first. */
    public function pendingTransfers(): JsonResponse
    {
        $items = Payment::whereIn('method_code', PaymentService::OFFLINE)->where('status', 'pending_verification')
            ->with(['order:id,number,email,total,currency,placed_at,reserved_until', 'proofs', 'bankAccount:id,bank_name,account_name'])
            ->orderBy('created_at')->paginate(30);
        return response()->json(['data' => $items->getCollection()->map(fn ($p) => [
            'id' => $p->id, 'reference' => $p->reference, 'amount_expected' => $p->amount, 'currency' => $p->currency, 'method' => $p->method_code,
            'age_hours' => (int) $p->created_at->diffInHours(now()), 'order' => $p->order, 'bank_account' => $p->bankAccount,
            'proofs' => $p->proofs->map(fn ($x) => ['id' => $x->id, 'sender_name' => $x->sender_name, 'amount' => $x->amount, 'paid_on' => $x->paid_on, 'note' => $x->note, 'original_name' => $x->original_name]),
        ]), 'meta' => ['total' => $items->total()]]);
    }

    public function approve(Request $request, Payment $payment): JsonResponse
    {
        $d = $request->validate(['received_amount' => ['nullable', 'integer', 'min:1']]);
        $order = $this->payments->approveTransfer($payment, $request->user(), $d['received_amount'] ?? null);
        return response()->json(['data' => $order->only(['id', 'number', 'status', 'payment_status', 'amount_paid', 'total'])]);
    }

    public function reject(Request $request, Payment $payment): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->payments->rejectTransfer($payment, $request->user(), $d['reason']);
        return response()->json(['message' => 'Transfer rejected. The customer was notified.']);
    }

    /** Proofs live on a private disk and are only streamed to authorised staff. */
    public function proof(PaymentProof $proof)
    {
        abort_unless(Storage::disk('local')->exists($proof->path), 404);
        return Storage::disk('local')->response($proof->path, $proof->original_name, ['X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => 'inline']);
    }

    // ---- payment methods

    public function methods(): JsonResponse
    {
        return response()->json(['data' => PaymentMethod::orderBy('position')->get(), 'available_gateways' => array_keys(config('shop.payment_gateways'))]);
    }

    public function updateMethod(Request $request, PaymentMethod $method): JsonResponse
    {
        $d = $request->validate([
            'display_name' => ['sometimes', 'string', 'max:120'], 'instructions' => ['nullable', 'string', 'max:2000'],
            'currencies' => ['nullable', 'array'], 'currencies.*' => ['string', 'size:3'], 'countries' => ['nullable', 'array'], 'countries.*' => ['string', 'size:2'],
            'min_amount' => ['nullable', 'integer', 'min:0'], 'max_amount' => ['nullable', 'integer', 'min:0'],
            'fee_percent_bps' => ['sometimes', 'integer', 'min:0', 'max:10000'], 'fee_fixed' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'], 'position' => ['sometimes', 'integer', 'min:0'],
        ]);
        $method->update($d);
        AuditLog::record('payment_method.updated', $method, $d);
        return response()->json(['data' => $method->fresh()]);
    }

    public function storeMethod(Request $request): JsonResponse
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'max:32', 'unique:payment_methods,code', fn ($a, $v, $fail) => config("shop.payment_gateways.$v") ?: $fail('No gateway adapter is registered for this code.')],
            'name' => ['required', 'string', 'max:120'], 'display_name' => ['required', 'string', 'max:120'],
        ]);
        return response()->json(['data' => PaymentMethod::create($d + ['is_active' => false])], 201);
    }

    // ---- bank accounts (the dedicated account numbers the admin adds)

    public function bankAccounts(): JsonResponse
    {
        return response()->json(['data' => BankAccount::orderByDesc('is_active')->get()]);
    }

    public function storeBankAccount(Request $request): JsonResponse
    {
        $d = $this->bankRules($request);
        $acct = BankAccount::create($d);
        AuditLog::record('bank_account.created', $acct, ['bank' => $acct->bank_name]);
        return response()->json(['data' => $acct], 201);
    }

    public function updateBankAccount(Request $request, BankAccount $account): JsonResponse
    {
        $account->update($this->bankRules($request, true));
        AuditLog::record('bank_account.updated', $account);
        return response()->json(['data' => $account->fresh()]);
    }

    public function destroyBankAccount(BankAccount $account): JsonResponse
    {
        $account->delete();
        AuditLog::record('bank_account.deleted', null, ['bank' => $account->bank_name]);
        return response()->json(['message' => 'Bank account removed.']);
    }

    private function bankRules(Request $request, bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';
        $d = $request->validate([
            'bank_name' => [$r, 'string', 'max:120'], 'account_name' => [$r, 'string', 'max:120'], 'account_number' => [$r, 'string', 'max:64', 'regex:/^[A-Za-z0-9 \-]+$/'],
            'currency' => [$r, 'string', 'size:3'], 'country' => ['nullable', 'string', 'size:2'], 'instructions' => ['nullable', 'string', 'max:1000'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($d['currency'])) {
            $d['currency'] = strtoupper($d['currency']);
        }
        return $d;
    }
}
