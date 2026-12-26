<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    /**
     * Allow access to Super Admins or users who have at least one of the required RBAC keys.
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $isSuperAdmin = $user->role_name === 'Super Admin'
            || ($user->level && $user->level->is_admin);

        if ($isSuperAdmin) {
            return $next($request);
        }

        $requiredKeys = [];
        foreach ($permissions as $permission) {
            foreach (preg_split('/[|,]/', $permission) ?: [] as $key) {
                $trimmed = trim($key);
                if ($trimmed !== '') {
                    $requiredKeys[] = $trimmed;
                }
            }
        }

        foreach ($requiredKeys as $key) {
            if ($user->hasAccess($key)) {
                return $next($request);
            }
        }

        return response()->json([
            'message' => 'Akses ditolak: Anda tidak memiliki izin RBAC yang diperlukan ('.implode(' | ', $requiredKeys).').',
        ], 403);
    }
}
