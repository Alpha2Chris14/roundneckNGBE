<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Access\PermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RoleController extends Controller
{
    public function __construct(private PermissionService $perms) {}

    public function permissions(): JsonResponse
    {
        $permissions = Permission::orderBy('module')->orderBy('name')->get(['name', 'module'])
            ->groupBy('module')
            ->map(fn ($group) => $group->pluck('name')->values());

        return response()->json(['data' => $permissions]);
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => Role::withCount(['users', 'permissions'])->with('permissions:id,name')->orderBy('name')->get()]);
    }

    public function show(Role $role): JsonResponse
    {
        return response()->json(['data' => $role->load('permissions:id,name')->loadCount('users')]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'unique:roles,name'], 'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['array'], 'permissions.*' => ['string', 'exists:permissions,name'],
        ]);
        $slug = Str::slug($data['name']);
        abort_if($slug === 'owner' || Role::where('slug', $slug)->exists(), 422, 'That role name is reserved or taken.');

        $role = Role::create(['name' => $data['name'], 'slug' => $slug, 'description' => $data['description'] ?? null]);
        $role->permissions()->sync(Permission::whereIn('name', $data['permissions'] ?? [])->pluck('id'));
        $this->perms->flush();
        AuditLog::record('role.created', $role, ['permissions' => $data['permissions'] ?? []]);

        return response()->json(['data' => $role->load('permissions:id,name')], 201);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        abort_if($role->is_protected, 403, 'The Owner role cannot be edited.');
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80', 'unique:roles,name,'.$role->id], 'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['sometimes', 'array'], 'permissions.*' => ['string', 'exists:permissions,name'],
        ]);
        $before = $role->permissions()->pluck('name')->all();
        $role->update(collect($data)->only(['name', 'description'])->all());
        if (isset($data['permissions'])) {
            $role->permissions()->sync(Permission::whereIn('name', $data['permissions'])->pluck('id'));
        }
        $this->perms->flush();
        AuditLog::record('role.updated', $role, ['before' => $before, 'after' => $data['permissions'] ?? $before]);

        return response()->json(['data' => $role->fresh('permissions:id,name')]);
    }

    public function destroy(Role $role): JsonResponse
    {
        abort_if($role->is_protected, 403, 'The Owner role cannot be deleted.');
        abort_if($role->users()->exists(), 422, 'Reassign the users with this role before deleting it.');
        $role->delete();
        $this->perms->flush();
        AuditLog::record('role.deleted', null, ['role' => $role->name]);

        return response()->json(['message' => 'Role deleted.']);
    }
}
