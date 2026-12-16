<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('karyawan') || ! Schema::hasTable('users')) {
            return;
        }

        $now = now();
        $defaultPassword = Hash::make('password123');
        $empLevel = Schema::hasTable('user_level')
            ? DB::table('user_level')->where('level', 'Employee / Participant')->first()
            : null;
        $defaultLevelId = $empLevel?->level_id;
        $defaultRoleName = $empLevel?->level ?? 'Employee / Participant';

        // 1. Link any unlinked user rows by NIK, Email, or exact Name match
        $karyawans = DB::table('karyawan')->whereNull('deleted_at')->get();
        foreach ($karyawans as $k) {
            $linkedUser = DB::table('users')
                ->whereNull('deleted_at')
                ->where(function ($q) use ($k) {
                    $q->where('karyawan_id', $k->karyawan_id);
                    if (! empty($k->nik)) {
                        $q->orWhere('nik', $k->nik);
                    }
                    if (! empty($k->email)) {
                        $q->orWhere('email', $k->email);
                    }
                    if (! empty($k->nama)) {
                        $q->orWhereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [$k->nama]);
                    }
                })
                ->first();

            if ($linkedUser) {
                DB::table('users')
                    ->where('id', $linkedUser->id)
                    ->update([
                        'karyawan_id' => $k->karyawan_id,
                        'nik' => $linkedUser->nik ?: $k->nik,
                        'updated_at' => $now,
                    ]);

                if (Schema::hasTable('user') && $linkedUser->email) {
                    DB::table('user')
                        ->where('email', $linkedUser->email)
                        ->update([
                            'karyawan_id' => $k->karyawan_id,
                            'updated_at' => $now,
                        ]);
                }

                continue;
            }

            // 2. Auto-provision unified login account for Karyawan rows without a User yet
            $email = trim((string) ($k->email ?: strtolower($k->nik).'@bankwoorisaudara.com'));
            $emailCollision = DB::table('users')->where('email', $email)->first();
            if ($emailCollision) {
                DB::table('users')
                    ->where('id', $emailCollision->id)
                    ->update([
                        'karyawan_id' => $k->karyawan_id,
                        'nik' => $emailCollision->nik ?: $k->nik,
                        'updated_at' => $now,
                    ]);

                continue;
            }

            DB::table('users')->insert([
                'nik' => $k->nik,
                'name' => $k->nama,
                'email' => $email,
                'password' => $defaultPassword,
                'role_name' => $defaultRoleName,
                'level_id' => $defaultLevelId,
                'karyawan_id' => $k->karyawan_id,
                'department' => $k->departemen ?: 'Head Office',
                'branch' => $k->kantor_cabang ?: 'Kantor Pusat Sudirman',
                'phone' => $k->hp ?: '+62 811-0000-000',
                'is_active' => (bool) ($k->is_active ?? true),
                'can_access_employee_portal' => true,
                'can_access_superapp' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (Schema::hasTable('user') && $defaultLevelId) {
                $username = explode('@', $email)[0];
                $existsLdms = DB::table('user')->where('email', $email)->exists();
                if (! $existsLdms) {
                    DB::table('user')->insert([
                        'username' => $username,
                        'password' => $defaultPassword,
                        'nama' => $k->nama,
                        'telpon' => $k->hp,
                        'email' => $email,
                        'level_id' => $defaultLevelId,
                        'karyawan_id' => $k->karyawan_id,
                        'is_active' => (bool) ($k->is_active ?? true),
                        'can_access_employee_portal' => true,
                        'can_access_superapp' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Auto-linked/provisioned records are preserved cleanly
    }
};
