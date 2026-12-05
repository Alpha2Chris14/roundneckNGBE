<?php

namespace Tests\Concerns;

use App\Models\BankAccount;
use App\Models\Permission;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\PermissionService;
use App\Services\Catalog\ProductService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

trait BuildsShop
{
    protected function seedShop(): void
    {
        $this->seed(DatabaseSeeder::class);
    }

    protected function owner(): User
    {
        $u = User::firstOrNew(['email' => 'boss@example.com']);
        $u->fill(['name' => 'Owner', 'password' => 'Secret-password-1']);
        $u->forceFill(['type' => 'staff', 'status' => 'active', 'email_verified_at' => now()])->save();
        $ownerRoleId = Role::where('slug', 'owner')->value('id');
        $u->roles()->sync([$ownerRoleId]);
        User::where('type', 'staff')->whereKeyNot($u->id)->whereHas('roles', fn ($query) => $query->where('slug', 'owner'))->get()
            ->each(fn (User $owner) => $owner->roles()->detach($ownerRoleId));
        app(PermissionService::class)->flush();

        return $u;
    }

    /** Staff user holding exactly these permissions via a fresh role. */
    protected function staff(array $permissions, string $email = 'staff@example.com'): User
    {
        $u = new User(['name' => 'Staff', 'email' => $email, 'password' => 'Secret-password-1']);
        $u->forceFill(['type' => 'staff', 'status' => 'active', 'email_verified_at' => now()])->save();
        $role = Role::create(['name' => 'R-'.uniqid(), 'slug' => 'r-'.uniqid()]);
        $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));
        $u->roles()->sync([$role->id]);
        app(PermissionService::class)->flush();

        return $u;
    }

    protected function customer(string $email = 'cust@example.com'): User
    {
        return User::create(['name' => 'Jane Doe', 'email' => $email, 'password' => 'Secret-password-1']);
    }

    protected function actingAsUser(User $u): static
    {
        Sanctum::actingAs($u, ['*']);

        return $this;
    }

    protected function product(array $over = [], int $stock = 10): ProductVariant
    {
        $p = app(ProductService::class)->save($over + [
            'name' => 'Test Product '.uniqid(), 'status' => 'active', 'currency' => 'NGN', 'base_price' => 100000, 'weight_grams' => 500,
            'variants' => [['sku' => 'SKU-'.strtoupper(uniqid()), 'stock' => $stock]],
        ]);

        return $p->variants->first();
    }

    protected function address(string $country = 'NG'): array
    {
        return ['first_name' => 'Jane', 'last_name' => 'Doe', 'line1' => '1 Test Street', 'city' => 'Lagos', 'region' => 'Lagos', 'postal_code' => '100001', 'country' => $country, 'phone' => '+2348000000000'];
    }

    protected function bankAccount(string $currency = 'NGN'): BankAccount
    {
        return BankAccount::create(['bank_name' => 'Test Bank', 'account_name' => 'Shop Ltd', 'account_number' => '0123456789', 'currency' => $currency, 'is_active' => true]);
    }

    /** Adds to cart as a guest, returns the cart token. */
    protected function guestCart(ProductVariant $v, int $qty = 1): string
    {
        $this->withoutHeader('X-Cart-Token');
        $res = $this->postJson('/api/v1/cart/items', ['variant_id' => $v->id, 'quantity' => $qty])->assertCreated();

        return $res->headers->get('X-Cart-Token');
    }

    protected function checkout(string $token, string $method = 'bank_transfer', array $extra = []): TestResponse
    {
        $rates = $this->withHeaders(['X-Cart-Token' => $token])->postJson('/api/v1/checkout/shipping-rates', ['shipping_address' => $this->address()])->json('data');

        return $this->withHeaders(['X-Cart-Token' => $token])->postJson('/api/v1/checkout', $extra + [
            'email' => 'buyer@example.com', 'shipping_address' => $this->address(), 'shipping_rate_id' => $rates[0]['id'] ?? null, 'payment_method' => $method,
        ]);
    }
}
