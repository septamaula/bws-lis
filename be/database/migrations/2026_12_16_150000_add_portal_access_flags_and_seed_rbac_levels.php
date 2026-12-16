<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (! Schema::hasColumn('users', 'can_access_employee_portal')) {
                    $table->boolean('can_access_employee_portal')->default(true)->after('is_active');
                }
                if (! Schema::hasColumn('users', 'can_access_superapp')) {
                    $table->boolean('can_access_superapp')->default(false)->after('can_access_employee_portal');
                }
            });
        }

        if (Schema::hasTable('user')) {
            Schema::table('user', function (Blueprint $table) {
                if (! Schema::hasColumn('user', 'can_access_employee_portal')) {
                    $table->boolean('can_access_employee_portal')->default(true)->after('is_active');
                }
                if (! Schema::hasColumn('user', 'can_access_superapp')) {
                    $table->boolean('can_access_superapp')->default(false)->after('can_access_employee_portal');
                }
            });
        }

        // Seed standard RBAC Role Levels if empty or missing
        if (Schema::hasTable('user_level')) {
            $now = now();
            $defaultLevels = [
                [
                    'level' => 'Super Admin',
                    'role' => 'ADM',
                    'keterangan' => 'Otoritas penuh seluruh modul BWS-LIS, konfigurasi RBAC, dan audit sistem.',
                    'is_admin' => true,
                    'keys' => [],
                ],
                [
                    'level' => 'HC Learning Head (Checker)',
                    'role' => 'CHK',
                    'keterangan' => 'Otorisator Dual-Control kelas, persetujuan pagu TNA, dan validasi pembayaran.',
                    'is_admin' => false,
                    'keys' => [
                        'dashboard/view', 'dashboard/checker', 'tna/view', 'tna/approve',
                        'program/view', 'program/edit', 'class/view', 'class/checker_approve',
                        'participants/view', 'participants/certificate', 'eval/view', 'eval/review',
                        'task/view', 'task/grade', 'transaction/view', 'transaction/checker_approve',
                        'certification/view', 'certification/verify', 'reporting/view', 'reporting/export',
                        'reporting/signoff_mgr', 'reporting/signoff_kadiv',
                    ],
                ],
                [
                    'level' => 'HC Training (Maker)',
                    'role' => 'MKR',
                    'keterangan' => 'Pelaksana operasional diklat: program kerja, jadwal batch kelas, peserta, dan klaim.',
                    'is_admin' => false,
                    'keys' => [
                        'dashboard/view', 'tna/view', 'program/view', 'program/create', 'program/edit',
                        'class/view', 'class/create', 'class/maker_submit', 'participants/view',
                        'participants/enroll', 'participants/certificate', 'eval/view', 'eval/input_score',
                        'task/view', 'task/create', 'task/review', 'transaction/view', 'transaction/claim',
                        'certification/view', 'certification/input_target', 'reporting/view', 'reporting/export',
                    ],
                ],
                [
                    'level' => 'HCBP',
                    'role' => 'HCBP',
                    'keterangan' => 'Mitra strategis Human Capital Business Partner untuk review & kurasi TNA divisi.',
                    'is_admin' => false,
                    'keys' => [
                        'dashboard/view', 'tna/view', 'tna/review', 'program/view', 'class/view',
                        'participants/view', 'eval/view', 'certification/view', 'reporting/view',
                    ],
                ],
                [
                    'level' => 'Dept Head',
                    'role' => 'DHD',
                    'keterangan' => 'Kepala Departemen / Divisi pengusul TNA dan reviewer penugasan unit kerja.',
                    'is_admin' => false,
                    'keys' => [
                        'dashboard/view', 'tna/view', 'tna/create', 'program/view', 'class/view',
                        'participants/view', 'task/view', 'task/review', 'task/grade', 'reporting/view',
                    ],
                ],
                [
                    'level' => 'Facilitator / Trainer',
                    'role' => 'FAC',
                    'keterangan' => 'Pengajar internal/eksternal untuk penilaian ujian, tugas, dan daftar hadir kelas.',
                    'is_admin' => false,
                    'keys' => [
                        'dashboard/view', 'class/view', 'participants/view', 'eval/view',
                        'eval/input_score', 'task/view', 'task/review', 'task/grade',
                    ],
                ],
                [
                    'level' => 'Executive',
                    'role' => 'EXC',
                    'keterangan' => 'Direksi / Eksekutif pemantau serapan anggaran, kompetensi, dan kepatuhan BI.',
                    'is_admin' => false,
                    'keys' => [
                        'dashboard/view', 'dashboard/executive', 'tna/view', 'certification/view',
                        'reporting/view', 'reporting/export',
                    ],
                ],
                [
                    'level' => 'Employee / Participant',
                    'role' => 'EMP',
                    'keterangan' => 'Peserta diklat untuk Portal Employee Mandiri (E-Absen, Ujian, Sertifikat, Reimburse).',
                    'is_admin' => false,
                    'keys' => [
                        'eval/pre_post_test', 'task/submit', 'transaction/claim', 'certification/history',
                    ],
                ],
            ];

            $levelMap = [];
            foreach ($defaultLevels as $def) {
                $existing = DB::table('user_level')->where('level', $def['level'])->first();
                if ($existing) {
                    $levelId = $existing->level_id;
                } else {
                    $levelId = DB::table('user_level')->insertGetId([
                        'level' => $def['level'],
                        'role' => $def['role'],
                        'keterangan' => $def['keterangan'],
                        'is_admin' => $def['is_admin'],
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
                $levelMap[$def['level']] = $levelId;

                if (Schema::hasTable('user_access') && ! $def['is_admin'] && ! empty($def['keys'])) {
                    $hasKeys = DB::table('user_access')->where('level_id', $levelId)->exists();
                    if (! $hasKeys) {
                        $rows = array_map(fn ($k) => [
                            'level_id' => $levelId,
                            'controller_key' => $k,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ], $def['keys']);
                        DB::table('user_access')->insert($rows);
                    }
                }
            }

            // Link existing users to level_id, karyawan_id (by NIK), and portal access flags
            $superappRoles = [
                'Super Admin',
                'Dept Head',
                'HCBP',
                'HC Training (Maker)',
                'HC Learning Head (Checker)',
                'Facilitator / Trainer',
                'Executive',
            ];

            $karyawanByNik = Schema::hasTable('karyawan')
                ? DB::table('karyawan')->pluck('karyawan_id', 'nik')->all()
                : [];

            $users = DB::table('users')->get();
            foreach ($users as $u) {
                $updates = [
                    'can_access_employee_portal' => true,
                    'can_access_superapp' => in_array($u->role_name, $superappRoles, true),
                ];
                if (empty($u->level_id) && isset($levelMap[$u->role_name])) {
                    $updates['level_id'] = $levelMap[$u->role_name];
                }
                if (empty($u->karyawan_id) && ! empty($u->nik) && isset($karyawanByNik[$u->nik])) {
                    $updates['karyawan_id'] = $karyawanByNik[$u->nik];
                }
                DB::table('users')->where('id', $u->id)->update($updates);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                foreach (['can_access_superapp', 'can_access_employee_portal'] as $col) {
                    if (Schema::hasColumn('users', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
        if (Schema::hasTable('user')) {
            Schema::table('user', function (Blueprint $table) {
                foreach (['can_access_superapp', 'can_access_employee_portal'] as $col) {
                    if (Schema::hasColumn('user', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
