<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class AuthApiController extends Controller
{
    public function demoUsers(): JsonResponse
    {
        if (! app()->environment(['local', 'testing']) || ! config('app.demo_auth_enabled', false)) {
            abort(404);
        }

        $users = User::query()
            ->select('id', 'nik', 'name', 'email', 'role_name', 'department', 'branch', 'can_access_employee_portal', 'can_access_superapp')
            ->orderBy('id')
            ->get();

        return response()->json([
            'demoUsers' => $users,
        ]);
    }

    /**
     * Format sanitized auth payload including portal flags & RBAC access keys.
     *
     * @return array<string, mixed>
     */
    private function formatAuthUser(User $user): array
    {
        $user->loadMissing('level.accesses');

        return [
            'id' => $user->id,
            'nik' => $user->nik,
            'name' => $user->name,
            'email' => $user->email,
            'role_name' => $user->role_name,
            'department' => $user->department,
            'branch' => $user->branch,
            'level_id' => $user->level_id,
            'karyawan_id' => $user->karyawan_id,
            'can_access_employee_portal' => (bool) ($user->can_access_employee_portal ?? true),
            'can_access_superapp' => (bool) ($user->can_access_superapp ?? false),
            'is_admin' => (bool) ($user->level?->is_admin ?? ($user->role_name === 'Super Admin')),
            'access_keys' => $user->resolveAccessKeys(),
        ];
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string'],
            'password' => ['required', 'string'],
            'target_app' => ['nullable', 'string', 'in:superapp,employee'],
        ]);

        $loginInput = trim($credentials['email']);
        $throttleKey = 'api-login-attempt:'.strtolower($loginInput).'|'.$request->ip();
        $ipThrottleKey = 'api-login-ip:'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5) || RateLimiter::tooManyAttempts($ipThrottleKey, 30)) {
            $seconds = max(
                RateLimiter::availableIn($throttleKey),
                RateLimiter::availableIn($ipThrottleKey)
            );

            return response()->json([
                'message' => "Terlalu banyak percobaan login gagal. Demi keamanan perbankan, silakan tunggu {$seconds} detik.",
                'errors' => [
                    'email' => ["Terlalu banyak percobaan login gagal. Silakan tunggu {$seconds} detik."],
                ],
            ], 429);
        }

        $user = User::with('level.accesses')
            ->where(function ($q) use ($loginInput) {
                $q->where('email', $loginInput)->orWhere('nik', $loginInput);
            })
            ->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            RateLimiter::hit($throttleKey, 180);
            RateLimiter::hit($ipThrottleKey, 180);

            AuditLog::record('API_LOGIN_FAILED', null, null, [
                'attempted_input' => $loginInput,
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'message' => 'Kredensial NIK/Email atau Password yang dimasukkan tidak sesuai.',
                'errors' => [
                    'email' => ['Kredensial NIK/Email atau Password yang dimasukkan tidak sesuai.'],
                ],
            ], 422);
        }

        if (! $user->is_active) {
            return response()->json([
                'code' => 'ACCOUNT_INACTIVE',
                'message' => 'Akun pengguna dinonaktifkan. Silakan hubungi Administrator Human Capital.',
                'errors' => [
                    'email' => ['Akun pengguna sedang dalam status tidak aktif.'],
                ],
            ], 403);
        }

        $canEmployee = (bool) ($user->can_access_employee_portal ?? true);
        $canSuperapp = (bool) ($user->can_access_superapp ?? false);
        $targetApp = $credentials['target_app'] ?? null;

        if (! $canEmployee && ! $canSuperapp) {
            return response()->json([
                'code' => 'NO_APP_ACCESS',
                'message' => 'Akun Anda belum diberikan akses untuk masuk ke Portal Employee maupun Superapps. Silakan hubungi Administrator RBAC.',
                'allowed_apps' => [
                    'employee' => false,
                    'superapp' => false,
                ],
            ], 403);
        }

        if ($targetApp === 'superapp' && ! $canSuperapp) {
            return response()->json([
                'code' => 'NO_SUPERAPP_ACCESS',
                'message' => 'Akun Anda tidak memiliki akses ke aplikasi yang dipilih. Silakan pilih aplikasi lain yang tersedia atau hubungi Administrator.',
                'allowed_apps' => [
                    'employee' => $canEmployee,
                    'superapp' => false,
                ],
            ], 403);
        }

        if ($targetApp === 'employee' && ! $canEmployee) {
            return response()->json([
                'code' => 'NO_EMPLOYEE_PORTAL_ACCESS',
                'message' => 'Akun Anda tidak memiliki akses ke aplikasi yang dipilih. Silakan pilih aplikasi lain yang tersedia atau hubungi Administrator.',
                'allowed_apps' => [
                    'employee' => false,
                    'superapp' => $canSuperapp,
                ],
            ], 403);
        }

        RateLimiter::clear($throttleKey);

        $user->update([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ]);

        $token = $user->createToken('bws-lis-token')->plainTextToken;

        AuditLog::record('API_LOGIN_SUCCESS', $user, null, [
            'email' => $user->email,
            'role' => $user->role_name,
            'branch' => $user->branch,
            'target_app' => $targetApp ?? ($canSuperapp ? 'superapp' : 'employee'),
        ]);

        return response()->json([
            'message' => 'Otentikasi perbankan berhasil.',
            'user' => $this->formatAuthUser($user),
            'token' => $token,
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => $user ? $this->formatAuthUser($user) : null,
        ]);
    }

    public function switchRole(Request $request): JsonResponse
    {
        if (! app()->environment(['local', 'testing']) || ! config('app.demo_auth_enabled', false)) {
            return response()->json([
                'message' => 'Fitur switch role dinonaktifkan di environment ini.',
            ], 404);
        }

        $validated = $request->validate([
            'role_name' => ['required', 'string'],
        ]);

        $targetUser = User::with('level.accesses')->where('role_name', $validated['role_name'])->firstOrFail();

        if ($request->user()?->currentAccessToken()) {
            $request->user()->currentAccessToken()->delete();
        }

        $token = $targetUser->createToken('bws-lis-token')->plainTextToken;

        AuditLog::record('SWITCH_ROLE_DEMO', $targetUser, null, [
            'switched_to' => $targetUser->role_name,
            'nik' => $targetUser->nik,
        ]);

        return response()->json([
            'message' => "Role aktif berhasil beralih ke: {$targetUser->role_name}",
            'user' => $this->formatAuthUser($targetUser),
            'token' => $token,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user) {
            AuditLog::record('API_LOGOUT', $user);
            $user->currentAccessToken()?->delete();
        }

        return response()->json([
            'message' => 'Sesi perbankan berhasil diakhiri dengan aman.',
        ]);
    }
}
