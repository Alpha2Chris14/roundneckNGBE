<?php

namespace App\Services\Access;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\Cache;

class PermissionService
{
    public function forUser(User $user): array
    {
        $version = Cache::get('perms_version', 1);

        return Cache::remember("perms:$version:{$user->id}", 600, function () use ($user) {
            $roles = $user->roles()->with('permissions:id,name')->get();
            if ($roles->contains('slug', 'owner')) {
                return ['*'];
            }
            return $roles->flatMap(fn ($r) => $r->permissions->pluck('name'))->unique()->values()->all();
        });
    }

    public function userHas(User $user, string $permission): bool
    {
        $perms = $this->forUser($user);
        return in_array('*', $perms, true) || in_array($permission, $perms, true);
    }

    /** Call after any role/permission/assignment change. */
    public function flush(): void
    {
        Cache::add('perms_version', 1);
        Cache::increment('perms_version');
    }

    /** Sync the code registry into the permissions table and give the Owner role everything. */
    public function syncRegistry(): void
    {
        foreach (Permissions::registry() as $module => $actions) {
            foreach ($actions as $action) {
                Permission::firstOrCreate(['name' => "$module.$action"], ['module' => $module]);
            }
        }
        $owner = Role::firstOrCreate(['slug' => 'owner'], [
            'name' => 'Owner',
            'description' => 'Full access. Cannot be edited or deleted.',
            'is_protected' => true,
        ]);
        $owner->permissions()->sync(Permission::pluck('id'));
        $this->flush();
    }
}
