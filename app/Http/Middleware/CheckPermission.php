<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class CheckPermission
{
    /** Usage: permission:orders.view,orders.update_status  (ALL listed are required) */
    public function handle(Request $request, Closure $next, string ...$permissions)
    {
        $user = $request->user();
        abort_unless($user, 401);
        foreach ($permissions as $permission) {
            abort_unless($user->hasPermission($permission), 403, 'You do not have permission: '.$permission);
        }
        return $next($request);
    }
}
