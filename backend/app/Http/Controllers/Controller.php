<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;

abstract class Controller
{
    /**
     * Checks whether the authenticated active user holds at least one of the given permissions.
     * SuperAdmin bypasses permission lookup (except Maker-Checker SoD checks which never bypass).
     *
     * @param  array<int, string>  $permissions
     */
    protected function userHasAnyPermission(?User $user, array $permissions): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach ($permissions as $permission) {
            try {
                if ($user->hasPermissionTo($permission, 'sanctum') || $user->hasPermissionTo($permission)) {
                    return true;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return false;
    }

    protected function denyPermission(string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'error' => 'FORBIDDEN',
        ], 403);
    }
}
