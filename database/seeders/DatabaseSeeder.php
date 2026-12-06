<?php

namespace Database\Seeders;

use App\Models\Currency;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\Access\PermissionService;
use App\Services\Catalog\PricingService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(PermissionService $perms): void
    {
        // 1) permissions from the code registry + protected Owner role
        $perms->syncRegistry();

        // 2) starter roles (the owner can edit/delete/add roles freely in the dashboard)
        $all = Permission::pluck('name')->all();
        $starter = [
            'Admin' => array_values(array_diff($all, ['roles.manage', 'staff.manage', 'staff.invite', 'settings.manage', 'orders.override_transitions'])),
            'Fulfilment' => ['orders.view', 'orders.update_status', 'orders.note', 'shipping.view', 'shipping.fulfill', 'inventory.view', 'products.view'],
            'Support' => ['support.view', 'support.reply', 'support.assign', 'orders.view', 'orders.note', 'customers.view'],
            'Marketing' => ['content.view', 'content.manage', 'content.publish', 'discounts.view', 'discounts.manage', 'reviews.moderate', 'products.view', 'categories.view', 'analytics.view'],
            'Accountant' => ['orders.view', 'payments.view', 'payments.verify_transfer', 'analytics.view', 'analytics.view_profit', 'analytics.export', 'customers.view'],
        ];
        foreach ($starter as $name => $permNames) {
            $role = Role::firstOrCreate(['slug' => Str::slug($name)], ['name' => $name, 'description' => "Starter role: $name"]);
            if ($role->wasRecentlyCreated) {
                $role->permissions()->sync(Permission::whereIn('name', $permNames)->pluck('id'));
            }
        }
        $perms->flush();

        // 3) the Owner account
        $email = env('OWNER_EMAIL');
        $password = env('OWNER_PASSWORD');
        if (app()->isProduction() && (! $email || ! $password)) {
            $this->command?->warn('OWNER_EMAIL / OWNER_PASSWORD not set: no owner created. Set them and re-run the seeder.');
        } else {
            $email = strtolower($email ?: 'owner@example.com');
            if (! User::where('email', $email)->exists()) {
                $owner = new User(['name' => 'Store Owner', 'email' => $email, 'password' => $password ?: 'ChangeMe-12345']);
                $owner->forceFill(['type' => 'staff', 'email_verified_at' => now(), 'must_change_password' => ! $password])->save();
                $owner->roles()->sync([Role::where('slug', 'owner')->value('id')]);
            }
        }

        // 4) currencies (base + a few common ones; enable and set rates in the dashboard or run shop:update-rates)
        $base = config('shop.base_currency');
        $defs = ['NGN' => ['Nigerian Naira', '₦', 2], 'USD' => ['US Dollar', '$', 2], 'EUR' => ['Euro', '€', 2], 'GBP' => ['British Pound', '£', 2],
            'GHS' => ['Ghanaian Cedi', 'GH₵', 2], 'KES' => ['Kenyan Shilling', 'KSh', 2], 'ZAR' => ['South African Rand', 'R', 2], 'JPY' => ['Japanese Yen', '¥', 0]];
        foreach ($defs as $code => [$name, $symbol, $dec]) {
            Currency::firstOrCreate(['code' => $code], ['name' => $name, 'symbol' => $symbol, 'decimals' => $dec, 'rate' => 1, 'is_enabled' => $code === $base]);
        }
        Currency::where('code', $base)->update(['rate' => 1, 'is_enabled' => true]);
        app(PricingService::class)->flush();

        // 5) default location, payment methods, shipping zones
        Location::default();
        PaymentMethod::firstOrCreate(['code' => 'paystack'], ['name' => 'Paystack', 'display_name' => 'Card / Bank / USSD (Paystack)', 'is_active' => true, 'position' => 1,
            'currencies' => ['NGN', 'GHS', 'ZAR', 'KES', 'USD']]);
        PaymentMethod::firstOrCreate(['code' => 'bank_transfer'], ['name' => 'Bank transfer', 'display_name' => 'Bank transfer', 'is_active' => true, 'position' => 2,
            'instructions' => 'Transfer the exact amount to the account shown, using your order reference as narration.']);
        PaymentMethod::firstOrCreate(['code' => 'manual'], ['name' => 'Manual (staff)', 'display_name' => 'Manual', 'is_active' => false, 'position' => 9]);

        if (! ShippingZone::exists()) {
            $home = strtoupper(config('shop.shipping.origin.country', 'NG'));
            $domestic = ShippingZone::create(['name' => 'Domestic', 'countries' => [$home], 'priority' => 10]);
            $domestic->methods()->create(['name' => 'Standard delivery', 'type' => 'flat', 'config' => ['amount' => 150000], 'currency' => $base, 'eta_min_days' => 2, 'eta_max_days' => 5]);
            $world = ShippingZone::create(['name' => 'Rest of world', 'countries' => ['*'], 'priority' => 0]);
            $world->methods()->create(['name' => 'International standard', 'type' => 'weight', 'config' => ['brackets' => [['up_to_grams' => 1000, 'amount' => 1500000], ['up_to_grams' => 5000, 'amount' => 3500000]]], 'currency' => $base, 'eta_min_days' => 7, 'eta_max_days' => 14]);
        }

        $this->call(RunwayLookSeeder::class);
    }
}
