<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Services\Access\PermissionService;
use App\Services\Notifications\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StaffController extends Controller
{
    public function __construct(private PermissionService $perms) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => User::where('type', 'staff')->with('roles:id,name,slug')->orderBy('name')->get(['id', 'name', 'email', 'status', 'last_login_at', 'two_factor_confirmed_at'])]);
    }

    public function invite(Request $request, NotificationService $notify): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'], 'name' => ['nullable', 'string', 'max:120'],
            'role_ids' => ['required', 'array', 'min:1'], 'role_ids.*' => ['integer', 'exists:roles,id'],
        ]);
        $email = strtolower($data['email']);
        abort_if(User::where('email', $email)->exists(), 422, 'A user with this email already exists.');
        $this->guardOwnerAssignment($request->user(), $data['role_ids']);

        $token = Str::random(48);
        StaffInvitation::create([
            'email' => $email, 'name' => $data['name'] ?? null, 'token_hash' => hash('sha256', $token),
            'role_ids' => $data['role_ids'], 'invited_by' => $request->user()->id, 'expires_at' => now()->addHours(72),
        ]);
        $notify->sendToCustomer('staff.invite', $email, [
            'name' => $data['name'] ?? 'there', 'inviter' => $request->user()->name,
            'invite_url' => rtrim(config('shop.frontend_url'), '/').'/admin/accept-invite?token='.$token,
        ]);
        AuditLog::record('staff.invited', null, ['email' => $email, 'roles' => $data['role_ids']]);
        return response()->json(['message' => 'Invitation sent.'], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        abort_unless($user->isStaff(), 404);
        $data = $request->validate([
            'role_ids' => ['sometimes', 'array', 'min:1'], 'role_ids.*' => ['integer', 'exists:roles,id'],
            'status' => ['sometimes', 'in:active,suspended'],
        ]);

        if (isset($data['role_ids'])) {
            $this->guardOwnerAssignment($request->user(), $data['role_ids']);
            $ownerId = Role::where('slug', 'owner')->value('id');
            $losingOwner = $user->roles()->where('roles.id', $ownerId)->exists() && ! in_array($ownerId, $data['role_ids']);
            if ($losingOwner) {
                abort_if($this->ownerCount() <= 1, 422, 'You cannot remove the last Owner.');
            }
            $user->roles()->sync($data['role_ids']);
        }
        if (isset($data['status'])) {
            abort_if($user->id === $request->user()->id, 422, 'You cannot suspend yourself.');
            if ($data['status'] === 'suspended') {
                $isOwner = $user->roles()->where('slug', 'owner')->exists();
                abort_if($isOwner && $this->ownerCount() <= 1, 422, 'You cannot suspend the last Owner.');
                $user->tokens()->delete();
            }
            $user->forceFill(['status' => $data['status']])->save();
        }
        $this->perms->flush();
        AuditLog::record('staff.updated', $user, $data);
        return response()->json(['data' => $user->fresh('roles:id,name,slug')]);
    }

    /** Only an Owner may hand out the Owner role (otherwise anyone with staff.manage could escalate). */
    private function guardOwnerAssignment(User $actor, array $roleIds): void
    {
        $ownerId = Role::where('slug', 'owner')->value('id');
        if (in_array($ownerId, $roleIds) && ! $actor->roles()->where('slug', 'owner')->exists()) {
            abort(403, 'Only an Owner can assign the Owner role.');
        }
    }

    private function ownerCount(): int
    {
        return User::where('type', 'staff')->where('status', 'active')->whereHas('roles', fn ($q) => $q->where('slug', 'owner'))->count();
    }
}
