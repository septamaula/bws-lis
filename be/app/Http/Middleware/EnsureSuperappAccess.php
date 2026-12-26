<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSuperappAccess
{
    /**
     * Allow access only to Super Admins or users explicitly granted Superapp access.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $isSuperAdmin = $user->role_name === 'Super Admin'
            || ($user->level && $user->level->is_admin);

        if (! $isSuperAdmin && ! $user->can_access_superapp) {
            return response()->json([
                'message' => 'Akses ditolak: Akun Anda tidak memiliki akses ke BWS-LIS Superapp.',
            ], 403);
        }

        return $next($request);
    }
}
