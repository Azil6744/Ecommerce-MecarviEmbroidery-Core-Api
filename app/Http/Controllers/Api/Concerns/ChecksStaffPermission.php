<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User;
use Spatie\Permission\Models\Permission;

/** Lets staff in by permission, so custom roles work. Without permissions set up, only full admins may act. */
trait ChecksStaffPermission
{
    protected function guardStaff(array $view, array $manage, array $readMethods): void
    {
        $this->middleware(function ($request, $next) use ($view, $manage, $readMethods) {
            $needed = in_array($request->route()->getActionMethod(), $readMethods, true) ? array_merge($manage, $view) : $manage;
            if (! self::staffAllowed($request->user(), $needed)) {
                return response()->json(['success' => false, 'message' => 'You do not have permission for this action.'], 403);
            }

            return $next($request);
        });
    }

    protected static function staffAllowed(?User $user, array $permissions): bool
    {
        if (! $user) {
            return false;
        }
        if ($user->isSuperAdmin()) {
            return true;
        }
        $known = Permission::where('guard_name', 'web')->whereIn('name', $permissions)->pluck('name');

        return $known->isEmpty()
            ? $user->hasRole('admin')
            : $known->contains(fn ($name) => $user->hasPermissionTo($name));
    }
}
