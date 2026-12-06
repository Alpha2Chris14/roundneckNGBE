<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Access\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class PermissionTest extends TestCase
{
    use BuildsShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    public function test_anonymous_and_customer_cannot_reach_admin(): void
    {
        $this->getJson('/api/v1/admin/orders')->assertStatus(401);
        $this->actingAsUser($this->customer())->getJson('/api/v1/admin/orders')->assertStatus(403);
        $this->getJson('/api/v1/admin/roles')->assertStatus(403);
    }

    /** Authorisation matrix: every admin route is denied to a staff user with NO permissions. */
    public function test_every_admin_route_denies_staff_without_permissions(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $nobody = $this->staff([]);
        $this->actingAsUser($nobody);
        $skip = ['admin/notifications', 'admin/notifications/read-all', 'admin/notifications/{id}/read'];
        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/v1/admin/') || in_array(substr($uri, 7), $skip, true)) {
                continue;
            }
            $path = preg_replace('/\{[^}]+\}/', '1', $uri);
            $method = collect($route->methods())->first(fn ($m) => ! in_array($m, ['HEAD', 'OPTIONS']));
            $res = $this->json($method, '/'.$path, []);
            $this->assertSame(403, $res->getStatusCode(), "$method /$path should be 403 for a user without permissions, got {$res->getStatusCode()}");
        }
    }

    public function test_runtime_role_grants_exactly_the_chosen_permissions(): void
    {
        $owner = $this->owner();
        $this->actingAsUser($owner);
        $role = $this->postJson('/api/v1/admin/roles', ['name' => 'Packer', 'permissions' => ['orders.view', 'inventory.view']])->assertCreated()->json('data');

        $packer = $this->staff([], 'packer@example.com');
        $packer->roles()->sync([$role['id']]);
        app(PermissionService::class)->flush();

        $this->actingAsUser($packer);
        $this->getJson('/api/v1/admin/orders')->assertOk();
        $this->getJson('/api/v1/admin/inventory')->assertOk();
        $this->getJson('/api/v1/admin/payments')->assertStatus(403);
        $this->postJson('/api/v1/admin/products', [])->assertStatus(403);
    }

    public function test_permission_changes_take_effect_immediately(): void
    {
        $u = $this->staff(['orders.view']);
        $this->actingAsUser($u)->getJson('/api/v1/admin/orders')->assertOk();
        $role = $u->roles()->first();
        $role->permissions()->detach();
        app(PermissionService::class)->flush();
        $this->getJson('/api/v1/admin/orders')->assertStatus(403);
    }

    public function test_owner_role_is_protected_and_last_owner_cannot_be_removed(): void
    {
        $owner = $this->owner();
        $ownerRole = Role::where('slug', 'owner')->first();
        $this->actingAsUser($owner);
        $this->putJson("/api/v1/admin/roles/{$ownerRole->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->deleteJson("/api/v1/admin/roles/{$ownerRole->id}")->assertStatus(403);

        $other = $this->staff([], 'o2@example.com');
        $owner->roles()->sync([Role::where('slug', 'owner')->value('id')]);
        app(PermissionService::class)->flush();
        $this->putJson("/api/v1/admin/staff/{$owner->id}", ['role_ids' => [$other->roles()->first()->id]])->assertStatus(422);
    }

    public function test_staff_manager_cannot_grant_owner_role(): void
    {
        $manager = $this->staff(['staff.manage', 'staff.view']);
        $target = $this->staff([], 'target@example.com');
        $ownerRoleId = Role::where('slug', 'owner')->value('id');
        $this->actingAsUser($manager)->putJson("/api/v1/admin/staff/{$target->id}", ['role_ids' => [$ownerRoleId]])->assertStatus(403);
    }

    public function test_role_with_members_cannot_be_deleted(): void
    {
        $owner = $this->owner();
        $u = $this->staff(['orders.view']);
        $roleId = $u->roles()->first()->id;
        $this->actingAsUser($owner)->deleteJson("/api/v1/admin/roles/$roleId")->assertStatus(422);
    }

    public function test_role_list_includes_staff_and_permission_counts(): void
    {
        $owner = $this->owner();
        $role = Role::where('slug', 'owner')->firstOrFail();
        $usersCount = $role->users()->count();
        $permissionsCount = $role->permissions()->count();

        $rows = $this->actingAsUser($owner)->getJson('/api/v1/admin/roles')->assertOk()->json('data');
        $row = collect($rows)->firstWhere('id', $role->id);

        $this->assertSame($usersCount, $row['users_count']);
        $this->assertSame($permissionsCount, $row['permissions_count']);
    }

    public function test_permissions_are_grouped_as_readable_names(): void
    {
        $owner = $this->owner();
        $permission = Permission::firstOrFail();

        $data = $this->actingAsUser($owner)->getJson('/api/v1/admin/permissions')->assertOk()->json('data');

        $this->assertContains($permission->name, $data[$permission->module]);
    }

    public function test_audit_log_exposes_display_fields_and_preserves_raw_data(): void
    {
        $owner = $this->owner();
        $this->actingAsUser($owner)->postJson('/api/v1/admin/roles', [
            'name' => 'Merchandiser',
            'permissions' => ['products.view'],
        ])->assertCreated();
        $log = AuditLog::latest('id')->firstOrFail();

        $this->getJson('/api/v1/admin/audit-logs')->assertOk()
            ->assertJsonPath('data.data.0.action', 'role.created')
            ->assertJsonPath('data.data.0.event', 'Role Created')
            ->assertJsonPath('data.data.0.actor', $owner->name)
            ->assertJsonPath('data.data.0.subject', 'Role #'.$log->subject_id);
    }
}
