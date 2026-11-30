<?php

namespace App\Support;

/**
 * Permission registry. Developers add permissions here when adding features;
 * the business owner creates ROLES at runtime and assigns any combination.
 */
class Permissions
{
    public static function registry(): array
    {
        return [
            'products' => ['view', 'create', 'update', 'delete', 'import', 'export'],
            'categories' => ['view', 'manage'],
            'inventory' => ['view', 'adjust'],
            'orders' => ['view', 'create', 'update_status', 'cancel', 'refund', 'note', 'override_transitions'],
            'payments' => ['view', 'verify_transfer', 'manage_methods', 'manage_bank_accounts'],
            'shipping' => ['view', 'manage', 'fulfill'],
            'discounts' => ['view', 'manage'],
            'customers' => ['view', 'update', 'export'],
            'roles' => ['view', 'manage'],
            'staff' => ['view', 'invite', 'manage'],
            'content' => ['view', 'manage', 'publish'],
            'reviews' => ['moderate'],
            'notifications' => ['templates'],
            'support' => ['view', 'reply', 'assign'],
            'analytics' => ['view', 'view_profit', 'export'],
            'settings' => ['view', 'manage'],
            'audit' => ['view'],
        ];
    }

    public static function all(): array
    {
        $out = [];
        foreach (self::registry() as $module => $actions) {
            foreach ($actions as $action) {
                $out[] = "$module.$action";
            }
        }
        return $out;
    }
}
