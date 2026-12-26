<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Karyawan;
use App\Models\User;
use App\Models\UserAccess;
use App\Models\UserLevel;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class UserRbacApiController extends Controller
{
    /**
     * Master definisi seluruh grup modul dan hak akses (RBAC Matrix)
     */
    public static function getPermissionModules(): array
    {
        return [
            [
                'code' => 'dashboard',
                'name' => 'Dashboard & Monitoring',
                'description' => 'Akses dashboard eksekutif dan antrean operasional',
                'permissions' => [
                    ['key' => 'dashboard/view', 'name' => 'Lihat Dashboard', 'desc' => 'Akses ringkasan eksekutif dan KPI operasional'],
                    ['key' => 'dashboard/executive', 'name' => 'Dashboard Eksekutif BoD', 'desc' => 'Monitoring level direksi & serapan pagu anggaran'],
                    ['key' => 'dashboard/checker', 'name' => 'Antrean Dual-Control Checker', 'desc' => 'Notifikasi dan akses review otorisator'],
                ],
            ],
            [
                'code' => 'tna',
                'name' => 'TNA & Perencanaan Anggaran',
                'description' => 'Training Needs Analysis dan pagu anggaran tahunan',
                'permissions' => [
                    ['key' => 'tna/view', 'name' => 'Lihat Daftar TNA', 'desc' => 'Melihat daftar usulan TNA tahunan unit kerja'],
                    ['key' => 'tna/monitoring', 'name' => 'Monitoring TNA (Full Inheritance)', 'desc' => 'Monitoring 1 TNA sampai program, kelas, evaluasi & sertifikat'],
                    ['key' => 'tna/create', 'name' => 'Ajukan Usulan TNA', 'desc' => 'Input kebutuhan diklat dan estimasi biaya unit'],
                    ['key' => 'tna/review', 'name' => 'Review & Validasi HCBP', 'desc' => 'Validasi dan kurasi kebutuhan diklat oleh HCBP'],
                    ['key' => 'tna/approve', 'name' => 'Approval Pagu Anggaran (Checker)', 'desc' => 'Otorisasi akhir alokasi anggaran pelatihan'],
                ],
            ],
            [
                'code' => 'competency',
                'name' => 'Kompetensi & Kamus Jabatan',
                'description' => 'Dashboard gap kompetensi, kamus jabatan, dan histori bobot karyawan',
                'permissions' => [
                    ['key' => 'competency/view', 'name' => 'Lihat Kompetensi & Agregasi', 'desc' => 'Mengakses dashboard & progres kompetensi karyawan'],
                    ['key' => 'competency/manage', 'name' => 'Kelola Kamus & Master Kompetensi', 'desc' => 'Mengatur standar jabatan, master kompetensi & sinkronisasi'],
                ],
            ],
            [
                'code' => 'program',
                'name' => 'Program Kerja Pelatihan',
                'description' => 'Katalog dan silabus pelatihan Bank Woori Saudara',
                'permissions' => [
                    ['key' => 'program/view', 'name' => 'Lihat Program', 'desc' => 'Melihat katalog program dan silabus diklat'],
                    ['key' => 'program/create', 'name' => 'Buat Program Baru', 'desc' => 'Menambahkan modul dan kurikulum pelatihan'],
                    ['key' => 'program/edit', 'name' => 'Edit Program', 'desc' => 'Mengubah silabus dan pagu per program'],
                    ['key' => 'program/delete', 'name' => 'Hapus / Nonaktifkan', 'desc' => 'Menonaktifkan program pelatihan'],
                ],
            ],
            [
                'code' => 'class',
                'name' => 'Jadwal & Batch Kelas (Dual-Control)',
                'description' => 'Pelaksanaan kelas diklat dan otorisasi Maker-Checker',
                'permissions' => [
                    ['key' => 'class/view', 'name' => 'Lihat Jadwal Kelas', 'desc' => 'Melihat kalender dan detail batch kelas'],
                    ['key' => 'class/create', 'name' => 'Buat Batch Kelas (Maker)', 'desc' => 'Membuat jadwal, ruangan, dan undangan peserta'],
                    ['key' => 'class/maker_submit', 'name' => 'Submit Otorisasi Checker', 'desc' => 'Mengirim pengajuan batch ke antrean otorisator'],
                    ['key' => 'class/checker_approve', 'name' => 'Otorisasi Kelas (Checker)', 'desc' => 'Menyetujui atau menolak pelaksanaan batch diklat'],
                ],
            ],
            [
                'code' => 'participants',
                'name' => 'Peserta Diklat & ELAPSE',
                'description' => 'Manajemen kehadiran dan tracking jam belajar pegawai',
                'permissions' => [
                    ['key' => 'participants/view', 'name' => 'Lihat Data Peserta', 'desc' => 'Melihat daftar peserta dan progres pembelajaran'],
                    ['key' => 'participants/enroll', 'name' => 'Daftarkan Peserta', 'desc' => 'Menambahkan karyawan ke dalam batch diklat'],
                    ['key' => 'participants/certificate', 'name' => 'Penerbitan Sertifikat', 'desc' => 'Generate dan verifikasi sertifikat kelulusan'],
                ],
            ],
            [
                'code' => 'eval',
                'name' => 'Evaluasi, Pre/Post Test',
                'description' => 'Pengujian kompetensi, quiz ELAPSE, dan evaluasi pengajar',
                'permissions' => [
                    ['key' => 'eval/view', 'name' => 'Lihat Hasil Evaluasi', 'desc' => 'Melihat skor pre/post test dan feedback'],
                    ['key' => 'eval/input_score', 'name' => 'Input Nilai Ujian', 'desc' => 'Memasukkan nilai ujian akhir atau sertifikasi'],
                    ['key' => 'eval/review', 'name' => 'Review Evaluasi Pengajar', 'desc' => 'Menganalisis penilaian trainer dan kepuasan peserta'],
                    ['key' => 'eval/pre_post_test', 'name' => 'Akses Ujian (Peserta)', 'desc' => 'Mengerjakan soal pre-test dan post-test'],
                ],
            ],
            [
                'code' => 'task',
                'name' => 'Penugasan & Action Learning',
                'description' => 'Tugas mandiri, studi kasus perbankan, dan approval tugas',
                'permissions' => [
                    ['key' => 'task/view', 'name' => 'Lihat Daftar Tugas', 'desc' => 'Melihat penugasan kelas dan status pengumpulan'],
                    ['key' => 'task/create', 'name' => 'Buat Penugasan Baru', 'desc' => 'Memberikan tugas action project kepada peserta'],
                    ['key' => 'task/submit', 'name' => 'Upload Tugas (Peserta)', 'desc' => 'Mengunggah laporan atau tugas akhir diklat'],
                    ['key' => 'task/review', 'name' => 'Review Tugas PIC/Spv', 'desc' => 'Memeriksa berkas tugas yang diunggah'],
                    ['key' => 'task/grade', 'name' => 'Beri Nilai & Approval Akhir', 'desc' => 'Approval tugas oleh Manager / Kadiv'],
                    ['key' => 'memo/view', 'name' => 'Lihat Memo Kedinasan', 'desc' => 'Melihat daftar memo internal & eksternal'],
                    ['key' => 'memo/manage', 'name' => 'Kelola Memo Kedinasan', 'desc' => 'Membuat, mengubah, dan menerbitkan surat memo'],
                ],
            ],
            [
                'code' => 'transaction',
                'name' => 'Transaksi & Reimbursement',
                'description' => 'Klaim biaya pelatihan, pembayaran vendor, dan kwitansi',
                'permissions' => [
                    ['key' => 'transaction/view', 'name' => 'Lihat Transaksi Keuangan', 'desc' => 'Melihat voucher klaim dan status pencairan'],
                    ['key' => 'transaction/claim', 'name' => 'Ajukan Klaim / Reimburse', 'desc' => 'Input kwitansi reimbursement ujian/pelatihan'],
                    ['key' => 'transaction/checker_approve', 'name' => 'Otorisasi Pencairan (Checker)', 'desc' => 'Otorisasi dual-control pembayaran finansial'],
                ],
            ],
            [
                'code' => 'certification',
                'name' => 'Sertifikasi Wajib Perbankan',
                'description' => 'Kepatuhan sertifikasi perbankan (Manajemen Risiko, SKSP, Tresuri)',
                'permissions' => [
                    ['key' => 'certification/view', 'name' => 'Monitoring Target Sertifikasi', 'desc' => 'Melihat persentase kelulusan sertifikasi wajib'],
                    ['key' => 'certification/input_target', 'name' => 'Update Target & Realisasi', 'desc' => 'Menginput kuota kelulusan per divisi'],
                    ['key' => 'certification/verify', 'name' => 'Verifikasi Sertifikat LSPP/BSMR', 'desc' => 'Validasi keabsahan dokumen sertifikat resmi'],
                    ['key' => 'certification/history', 'name' => 'Riwayat Sertifikat Pribadi', 'desc' => 'Melihat sertifikat kepemilikan karyawan'],
                ],
            ],
            [
                'code' => 'reporting',
                'name' => 'Laporan & Audit Trail',
                'description' => 'Laporan realisasi diklat, sign-off berjenjang, dan jejak audit',
                'permissions' => [
                    ['key' => 'reporting/view', 'name' => 'Lihat Laporan Pelatihan', 'desc' => 'Akses All Training Information (Class & Yearly)'],
                    ['key' => 'reporting/export', 'name' => 'Export Excel & PDF', 'desc' => 'Mengunduh laporan rekapitulasi diklat'],
                    ['key' => 'reporting/signoff_mgr', 'name' => 'Sign-Off Approved (1) Mgr', 'desc' => 'Persetujuan laporan tingkat Manager L&D'],
                    ['key' => 'reporting/signoff_kadiv', 'name' => 'Sign-Off Approved (2) Kadiv', 'desc' => 'Pengesahan final tingkat Kepala Divisi HC'],
                    ['key' => 'reporting/audit_trail', 'name' => 'Log Audit Trail Kepatuhan', 'desc' => 'Inspeksi jejak audit waktu & IP operasional'],
                ],
            ],
            [
                'code' => 'approvals',
                'name' => 'Akses Approval & Otorisasi Berjenjang',
                'description' => 'Hak persetujuan multi-approval pada TNA, Anggaran, Kelas, & Pembayaran',
                'permissions' => [
                    ['key' => 'approvals/manage', 'name' => 'Kelola Rules Multi-Approval', 'desc' => 'Mengakses menu & mengatur skema tahapan Multi-Approval'],
                    ['key' => 'approvals/tna_budget_transfer', 'name' => 'Approval Transfer Anggaran TNA', 'desc' => 'Menyetujui atau menolak pemindahan anggaran antar program TNA'],
                    ['key' => 'approvals/payment_l1', 'name' => 'Approval 1 Pembayaran (L&D Ops)', 'desc' => 'Validasi & Approval 1 rincian Detail Pembayaran'],
                    ['key' => 'approvals/payment_final', 'name' => 'Approval Final Pembayaran (Kadiv)', 'desc' => 'Otorisasi final Kadiv & pencairan pada Realization Payment'],
                    ['key' => 'approvals/voucher_claim', 'name' => 'Otorisasi Pengajuan Pembayaran / Klaim', 'desc' => 'Menyetujui / menolak voucher pengajuan pembayaran'],
                ],
            ],
            [
                'code' => 'master_rbac',
                'name' => 'Kelola Pengguna & RBAC',
                'description' => 'Manajemen akun login, peran, hak akses, dan master karyawan',
                'permissions' => [
                    ['key' => 'users/manage', 'name' => 'Kelola Akun Pengguna', 'desc' => 'Tambah, ubah data login, dan reset password'],
                    ['key' => 'rbac/manage', 'name' => 'Kelola Peran & Hak Akses', 'desc' => 'Konfigurasi matriks permission RBAC per peran'],
                    ['key' => 'karyawan/manage', 'name' => 'Kelola Master Karyawan', 'desc' => 'Sinkronisasi data master pegawai Bank Woori'],
                ],
            ],
        ];
    }

    /**
     * GET /api/users
     * Mengambil daftar seluruh user terintegrasi dengan Level dan Karyawan
     */
    public function indexUsers(Request $request): JsonResponse
    {
        $users = User::with(['level.accesses', 'karyawan'])
            ->orderBy('id')
            ->get();

        $levels = UserLevel::withCount(['users', 'accesses'])
            ->orderBy('level_id')
            ->get();

        $karyawans = Karyawan::where('is_active', true)
            ->orderBy('nama')
            ->get(['karyawan_id', 'nik', 'nama', 'email', 'departemen', 'jabatan', 'kantor_cabang']);

        $stats = [
            'total_users' => $users->count(),
            'active_users' => $users->where('is_active', true)->count(),
            'total_levels' => $levels->count(),
            'total_permissions' => collect(self::getPermissionModules())->sum(fn ($m) => count($m['permissions'])),
        ];

        return response()->json([
            'users' => $users,
            'levels' => $levels,
            'karyawans' => $karyawans,
            'permissionModules' => self::getPermissionModules(),
            'stats' => $stats,
        ]);
    }

    /**
     * POST /api/users
     * Membuat akun user baru (tersimpan di users & "user")
     */
    public function storeUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'username' => 'nullable|string|max:100|unique:users,email',
            'email' => 'required|email|max:100|unique:users,email',
            'password' => ['required', 'string', Password::min(10)->mixedCase()->numbers()->symbols()],
            'level_id' => 'nullable|exists:user_level,level_id',
            'karyawan_id' => 'nullable|exists:karyawan,karyawan_id',
            'department' => 'nullable|string|max:100',
            'branch' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:50',
            'can_access_employee_portal' => 'nullable|boolean',
            'can_access_superapp' => 'nullable|boolean',
        ]);

        $canEmployee = array_key_exists('can_access_employee_portal', $validated) ? (bool) $validated['can_access_employee_portal'] : true;
        $canSuperapp = array_key_exists('can_access_superapp', $validated) ? (bool) $validated['can_access_superapp'] : false;

        $level = ! empty($validated['level_id'])
            ? UserLevel::find($validated['level_id'])
            : UserLevel::where('level', 'Employee / Participant')->first();
        $username = $validated['username'] ?? explode('@', $validated['email'])[0];
        $hashedPassword = Hash::make($validated['password']);

        $karyawanId = $validated['karyawan_id'] ?? null;
        if (empty($karyawanId)) {
            $matchedKaryawan = Karyawan::where('email', $validated['email'])
                ->orWhereRaw('LOWER(TRIM(nama)) = LOWER(TRIM(?))', [$validated['name']])
                ->when($request->filled('nik'), fn ($q) => $q->orWhere('nik', $request->nik))
                ->first();
            if ($matchedKaryawan) {
                $karyawanId = $matchedKaryawan->karyawan_id;
            }
        }
        $nik = $request->nik ?? ($karyawanId ? Karyawan::find($karyawanId)?->nik : null) ?? ('BWS-'.rand(1000, 9999));

        // 1. Simpan di tabel users (Laravel standard)
        $user = User::create([
            'nik' => $nik,
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $hashedPassword,
            'role_name' => $level?->level ?? 'Employee / Participant',
            'level_id' => $level?->level_id,
            'karyawan_id' => $karyawanId,
            'department' => $validated['department'] ?? 'Head Office Sudirman',
            'branch' => $validated['branch'] ?? 'Kantor Pusat Sudirman',
            'phone' => $validated['phone'] ?? '+62 811-0000-000',
            'is_active' => true,
            'can_access_employee_portal' => $canEmployee,
            'can_access_superapp' => $canSuperapp,
        ]);

        // 2. Simpan di tabel "user" (LDMS schema compatibility)
        if ($level?->level_id) {
            DB::table('user')->insert([
                'username' => $username,
                'password' => $hashedPassword,
                'nama' => $validated['name'],
                'telpon' => $validated['phone'] ?? null,
                'email' => $validated['email'],
                'level_id' => $level->level_id,
                'karyawan_id' => $validated['karyawan_id'] ?? null,
                'is_active' => true,
                'can_access_employee_portal' => $canEmployee,
                'can_access_superapp' => $canSuperapp,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        AuditLog::record('CREATE_USER', $user, null, [
            'name' => $user->name,
            'email' => $user->email,
            'nik' => $user->nik,
            'level' => $user->role_name,
            'department' => $user->department,
            'can_access_employee_portal' => $canEmployee,
            'can_access_superapp' => $canSuperapp,
        ]);

        return response()->json([
            'message' => "Pengguna {$user->name} ({$user->role_name}) berhasil didaftarkan.",
            'user' => $user->load(['level', 'karyawan']),
        ], 201);
    }

    /**
     * PUT /api/users/{id}
     * Memperbarui data pengguna
     */
    public function updateUser(Request $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $oldUser = $user->only(['name', 'level_id', 'role_name', 'karyawan_id', 'department', 'branch', 'phone', 'is_active', 'can_access_employee_portal', 'can_access_superapp']);

        $rules = [
            'name' => 'required|string|max:150',
            'level_id' => 'nullable|exists:user_level,level_id',
            'karyawan_id' => 'nullable|exists:karyawan,karyawan_id',
            'department' => 'nullable|string|max:100',
            'branch' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:50',
            'is_active' => 'required|boolean',
            'can_access_employee_portal' => 'nullable|boolean',
            'can_access_superapp' => 'nullable|boolean',
        ];

        if ($request->filled('password')) {
            $rules['password'] = ['string', Password::min(10)->mixedCase()->numbers()->symbols()];
        }

        $validated = $request->validate($rules);

        $level = ! empty($validated['level_id'])
            ? UserLevel::find($validated['level_id'])
            : UserLevel::where('level', 'Employee / Participant')->first();

        $karyawanId = $validated['karyawan_id'] ?? $user->karyawan_id;
        if (empty($karyawanId)) {
            $matchedKaryawan = Karyawan::where('email', $user->email)
                ->orWhereRaw('LOWER(TRIM(nama)) = LOWER(TRIM(?))', [$validated['name']])
                ->when(! empty($user->nik), fn ($q) => $q->orWhere('nik', $user->nik))
                ->first();
            if ($matchedKaryawan) {
                $karyawanId = $matchedKaryawan->karyawan_id;
            }
        }

        $user->name = $validated['name'];
        $user->level_id = $level?->level_id;
        $user->role_name = $level?->level ?? $user->role_name;
        $user->karyawan_id = $karyawanId ?: null;
        $user->department = $validated['department'] ?? $user->department;
        $user->branch = $validated['branch'] ?? $user->branch;
        $user->phone = $validated['phone'] ?? $user->phone;
        $user->is_active = $validated['is_active'];
        if (array_key_exists('can_access_employee_portal', $validated)) {
            $user->can_access_employee_portal = (bool) $validated['can_access_employee_portal'];
        }
        if (array_key_exists('can_access_superapp', $validated)) {
            $user->can_access_superapp = (bool) $validated['can_access_superapp'];
        }

        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }
        $user->save();

        // Update di tabel "user" (LDMS schema compatibility)
        $ldmsUserData = [
            'nama' => $user->name,
            'level_id' => $user->level_id ?? $user->getAttribute('level_id'),
            'karyawan_id' => $user->karyawan_id,
            'telpon' => $user->phone,
            'is_active' => $user->is_active,
            'can_access_employee_portal' => (bool) $user->can_access_employee_portal,
            'can_access_superapp' => (bool) $user->can_access_superapp,
            'updated_at' => now(),
        ];
        if ($request->filled('password')) {
            $ldmsUserData['password'] = $user->password;
        }

        if (! empty($ldmsUserData['level_id'])) {
            DB::table('user')->where('email', $user->email)->update($ldmsUserData);
        }

        AuditLog::record('UPDATE_USER', $user, $oldUser, $user->only(['name', 'level_id', 'role_name', 'karyawan_id', 'department', 'branch', 'phone', 'is_active', 'can_access_employee_portal', 'can_access_superapp']));

        return response()->json([
            'message' => "Data pengguna {$user->name} berhasil diperbarui.",
            'user' => $user->load(['level', 'karyawan']),
        ]);
    }

    /**
     * DELETE /api/users/{id}
     * Menghapus akun pengguna dari sistem LIS dan LDMS
     */
    public function destroyUser(Request $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);

        if ($request->user() && $request->user()->id === $user->id) {
            return response()->json([
                'message' => 'Anda tidak dapat menghapus akun Anda sendiri yang sedang aktif digunakan.',
            ], 422);
        }

        $oldUser = $user->toArray();
        $userName = $user->name;
        $userEmail = $user->email;

        try {
            DB::beginTransaction();

            // 1. Revoke all active tokens (logout force)
            $user->tokens()->delete();

            // 2. Tandai nonaktif di tabel user (LDMS compatibility)
            DB::table('user')->where('email', $userEmail)->update([
                'is_active' => false,
                'deleted_at' => now(),
            ]);

            // 3. Set non-aktif dan soft-delete user (mempertahankan integritas FK audit & proposal perbankan)
            $user->is_active = false;
            $user->save();
            $user->delete();

            // 4. Audit Log
            AuditLog::record('DELETE_USER', $user, $oldUser, null);

            DB::commit();

            return response()->json([
                'message' => "Pengguna {$userName} ({$userEmail}) berhasil dihapus dari sistem.",
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal menghapus pengguna: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/rbac/levels
     * Mengambil seluruh daftar role/level beserta hak aksesnya
     */
    public function indexLevels(): JsonResponse
    {
        $levels = UserLevel::with(['accesses'])
            ->withCount(['users', 'accesses'])
            ->orderBy('level_id')
            ->get();

        return response()->json([
            'levels' => $levels,
            'permissionModules' => self::getPermissionModules(),
        ]);
    }

    /**
     * GET /api/rbac/levels/{id}/access
     * Mengambil daftar hak akses spesifik per level
     */
    public function getLevelAccess(int $id): JsonResponse
    {
        $level = UserLevel::with('accesses')->findOrFail($id);

        return response()->json([
            'level' => $level,
            'activeKeys' => $level->accesses->pluck('controller_key')->toArray(),
            'permissionModules' => self::getPermissionModules(),
        ]);
    }

    /**
     * POST /api/rbac/levels/{id}/access
     * Menyimpan/sinkronisasi matriks hak akses untuk role tertentu
     */
    public function updateLevelAccess(Request $request, int $id): JsonResponse
    {
        $level = UserLevel::findOrFail($id);

        $validated = $request->validate([
            'controller_keys' => 'required|array',
            'controller_keys.*' => 'string',
        ]);

        $keys = array_unique($validated['controller_keys']);

        $oldKeys = UserAccess::where('level_id', $level->level_id)->pluck('controller_key')->values()->all();

        // Hapus akses lama untuk level ini dan masukkan yang baru
        DB::transaction(function () use ($level, $keys) {
            UserAccess::where('level_id', $level->level_id)->delete();

            $insertData = [];
            foreach ($keys as $k) {
                $insertData[] = [
                    'level_id' => $level->level_id,
                    'controller_key' => $k,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            if (! empty($insertData)) {
                UserAccess::insert($insertData);
            }
        });

        AuditLog::record('UPDATE_RBAC_PERMISSIONS', $level, [
            'role' => $level->level,
            'controller_keys' => $oldKeys,
        ], [
            'role' => $level->level,
            'controller_keys' => array_values($keys),
            'keys_count' => count($keys),
        ]);

        return response()->json([
            'message' => "Matriks Hak Akses untuk peran '{$level->level}' berhasil diperbarui (".count($keys).' permissions aktif).',
            'activeKeys' => $keys,
            'keysCount' => count($keys),
        ]);
    }

    /**
     * POST /api/rbac/levels
     * Membuat Role / Rules baru beserta daftar permission yang dicentang
     */
    public function storeLevel(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'level' => 'required|string|max:100|unique:user_level,level',
            'role' => 'nullable|string|max:30',
            'keterangan' => 'nullable|string|max:255',
            'is_admin' => 'nullable|boolean',
            'controller_keys' => 'nullable|array',
            'controller_keys.*' => 'string',
        ]);

        $levelName = trim($validated['level']);
        $roleCode = strtoupper(trim((string) ($validated['role'] ?? ''))) ?: strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $levelName), 0, 5) ?: 'ROLE');
        $isAdmin = (bool) ($validated['is_admin'] ?? false);
        $keys = array_values(array_unique($validated['controller_keys'] ?? []));

        $created = DB::transaction(function () use ($levelName, $roleCode, $validated, $isAdmin, $keys) {
            $lvl = UserLevel::create([
                'level' => $levelName,
                'role' => $roleCode,
                'keterangan' => $validated['keterangan'] ?? null,
                'is_admin' => $isAdmin,
                'is_active' => true,
            ]);

            if (! $isAdmin && ! empty($keys)) {
                $now = now();
                $rows = array_map(fn ($k) => [
                    'level_id' => $lvl->level_id,
                    'controller_key' => $k,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $keys);
                UserAccess::insert($rows);
            }

            return $lvl;
        });

        AuditLog::record('CREATE_RBAC_ROLE', $created, null, [
            'level' => $created->level,
            'role' => $created->role,
            'is_admin' => $isAdmin,
            'keys_count' => count($keys),
        ]);

        return response()->json([
            'message' => "Role & Rules '{$created->level}' berhasil dibuat.",
            'level' => $created->load('accesses')->loadCount(['users', 'accesses']),
        ], 201);
    }

    /**
     * PUT /api/rbac/levels/{id}
     * Memperbarui nama/kode/keterangan Role RBAC
     */
    public function updateLevel(Request $request, int $id): JsonResponse
    {
        $level = UserLevel::findOrFail($id);
        $oldName = $level->level;

        $validated = $request->validate([
            'level' => "required|string|max:100|unique:user_level,level,{$id},level_id",
            'role' => 'nullable|string|max:30',
            'keterangan' => 'nullable|string|max:255',
            'is_admin' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $oldData = $level->toArray();
        $level->level = trim($validated['level']);
        if (! empty($validated['role'])) {
            $level->role = strtoupper(trim($validated['role']));
        }
        if (array_key_exists('keterangan', $validated)) {
            $level->keterangan = $validated['keterangan'];
        }
        if (array_key_exists('is_admin', $validated)) {
            $level->is_admin = (bool) $validated['is_admin'];
        }
        if (array_key_exists('is_active', $validated)) {
            $level->is_active = (bool) $validated['is_active'];
        }
        $level->save();

        if ($oldName !== $level->level) {
            User::where('level_id', $level->level_id)->update(['role_name' => $level->level]);
        }

        AuditLog::record('UPDATE_RBAC_ROLE', $level, $oldData, $level->toArray());

        return response()->json([
            'message' => "Role '{$level->level}' berhasil diperbarui.",
            'level' => $level->loadCount(['users', 'accesses']),
        ]);
    }

    /**
     * DELETE /api/rbac/levels/{id}
     */
    public function destroyLevel(int $id): JsonResponse
    {
        $level = UserLevel::withCount('users')->findOrFail($id);
        if ($level->is_admin && $level->level === 'Super Admin') {
            return response()->json(['message' => 'Role Super Admin utama tidak dapat dihapus.'], 422);
        }
        if ($level->users_count > 0) {
            return response()->json([
                'message' => "Role '{$level->level}' masih dipakai oleh {$level->users_count} pengguna. Pindahkan pengguna terlebih dahulu.",
            ], 422);
        }

        $old = $level->toArray();
        UserAccess::where('level_id', $level->level_id)->delete();
        $level->delete();

        AuditLog::record('DELETE_RBAC_ROLE', null, $old, null);

        return response()->json([
            'message' => "Role '{$old['level']}' berhasil dihapus.",
        ]);
    }

    /**
     * GET /api/karyawan
     * Mengambil daftar master data karyawan Bank Woori Saudara
     */
    public function indexKaryawan(Request $request): JsonResponse
    {
        $query = Karyawan::with(['user.level']);

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('nama', 'like', "%{$s}%")
                    ->orWhere('nik', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%")
                    ->orWhere('departemen', 'like', "%{$s}%")
                    ->orWhere('direktorat', 'like', "%{$s}%")
                    ->orWhere('unit', 'like', "%{$s}%")
                    ->orWhere('jabatan', 'like', "%{$s}%")
                    ->orWhere('kantor_cabang', 'like', "%{$s}%");
            });
        }

        if ($request->filled('st_kerja') && $request->st_kerja !== 'ALL') {
            $query->where('st_kerja', $request->st_kerja);
        }

        if ($request->filled('departemen') && $request->departemen !== 'ALL') {
            $query->where('departemen', $request->departemen);
        }

        $karyawans = $query->orderBy('karyawan_id')->get();

        $stats = [
            'total_karyawan' => Karyawan::count(),
            'aktif_karyawan' => Karyawan::where('st_kerja', 'AKTIF')->count(),
            'total_cabang' => Karyawan::distinct('kantor_cabang')->count('kantor_cabang'),
            'target_jam_avg' => round(Karyawan::avg('target_jam_pelatihan') ?? 20),
        ];

        return response()->json([
            'karyawans' => $karyawans,
            'stats' => $stats,
        ]);
    }

    /**
     * POST /api/karyawan
     * Menambahkan data karyawan baru
     */
    public function storeKaryawan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nik' => 'required|string|max:50|unique:karyawan,nik',
            'nama' => 'required|string|max:150',
            'nama_panggilan' => 'nullable|string|max:50',
            'jk' => 'nullable|string|in:L,P',
            'email' => 'required|email|max:100|unique:karyawan,email',
            'hp' => 'nullable|string|max:30',
            'bank_name' => 'nullable|string|max:80',
            'account_number' => 'nullable|string|max:60',
            'account_name' => 'nullable|string|max:150',
            'departemen' => 'required|string|max:100',
            'direktorat' => 'nullable|string|max:120',
            'unit' => 'nullable|string|max:120',
            'jabatan' => 'required|string|max:100',
            'kantor_cabang' => 'nullable|string|max:100',
            'golongan' => 'nullable|string|max:50',
            'st_kerja' => 'required|string|max:30',
            'tgl_masuk' => 'nullable|date',
            'target_jam_pelatihan' => 'nullable|integer|min:1',
            'can_access_employee_portal' => 'nullable|boolean',
            'can_access_superapp' => 'nullable|boolean',
            'level_id' => 'nullable|exists:user_level,level_id',
            'password' => ['nullable', 'string', Password::min(10)->mixedCase()->numbers()->symbols()],
        ]);

        $unitOrBranch = trim((string) ($validated['unit'] ?? $validated['kantor_cabang'] ?? '')) ?: 'Kantor Pusat Sudirman';
        $branchOrUnit = trim((string) ($validated['kantor_cabang'] ?? '')) ?: $unitOrBranch;
        $stKerja = strtoupper(trim((string) ($validated['st_kerja'] ?? 'AKTIF')));
        if (in_array($stKerja, ['TETAP', 'ACTIVE'], true)) {
            $stKerja = 'AKTIF';
        }

        $karyawan = Karyawan::create([
            'nik' => trim($validated['nik']),
            'nama' => $validated['nama'],
            'nama_panggilan' => $validated['nama_panggilan'] ?? explode(' ', $validated['nama'])[0],
            'jk' => $validated['jk'] ?? 'L',
            'email' => $validated['email'],
            'hp' => $validated['hp'] ?? '+62 811-',
            'bank_name' => $validated['bank_name'] ?? null,
            'account_number' => $validated['account_number'] ?? null,
            'account_name' => $validated['account_name'] ?? $validated['nama'],
            'departemen' => $validated['departemen'],
            'direktorat' => $validated['direktorat'] ?? null,
            'unit' => $unitOrBranch,
            'jabatan' => $validated['jabatan'],
            'kantor_cabang' => $branchOrUnit,
            'golongan' => $validated['golongan'] ?? 'Officer',
            'st_kerja' => $stKerja,
            'tgl_masuk' => $validated['tgl_masuk'] ?? now()->toDateString(),
            'target_jam_pelatihan' => $validated['target_jam_pelatihan'] ?? 20,
            'is_active' => ! in_array($stKerja, ['RESIGN', 'NONAKTIF', 'DISABLED'], true),
        ]);

        $this->syncLinkedUserFromKaryawan($karyawan, $validated);

        AuditLog::record('CREATE_KARYAWAN', $karyawan, null, $karyawan->toArray());

        return response()->json([
            'message' => "Data karyawan {$karyawan->nama} ({$karyawan->nik}) berhasil ditambahkan.",
            'karyawan' => $karyawan->load('user.level'),
        ], 201);
    }

    /**
     * PUT /api/karyawan/{id}
     * Memperbarui data karyawan
     */
    public function updateKaryawan(Request $request, int $id): JsonResponse
    {
        $karyawan = Karyawan::findOrFail($id);
        $oldKaryawan = $karyawan->toArray();

        $validated = $request->validate([
            'nik' => "required|string|max:50|unique:karyawan,nik,{$id},karyawan_id",
            'nama' => 'required|string|max:150',
            'nama_panggilan' => 'nullable|string|max:50',
            'jk' => 'nullable|string|in:L,P',
            'email' => "required|email|max:100|unique:karyawan,email,{$id},karyawan_id",
            'hp' => 'nullable|string|max:30',
            'bank_name' => 'nullable|string|max:80',
            'account_number' => 'nullable|string|max:60',
            'account_name' => 'nullable|string|max:150',
            'departemen' => 'required|string|max:100',
            'direktorat' => 'nullable|string|max:120',
            'unit' => 'nullable|string|max:120',
            'jabatan' => 'required|string|max:100',
            'kantor_cabang' => 'nullable|string|max:100',
            'golongan' => 'nullable|string|max:50',
            'st_kerja' => 'required|string|max:30',
            'tgl_masuk' => 'nullable|date',
            'target_jam_pelatihan' => 'nullable|integer|min:1',
            'can_access_employee_portal' => 'nullable|boolean',
            'can_access_superapp' => 'nullable|boolean',
            'level_id' => 'nullable|exists:user_level,level_id',
            'password' => ['nullable', 'string', Password::min(10)->mixedCase()->numbers()->symbols()],
        ]);

        $unitOrBranch = trim((string) ($validated['unit'] ?? $validated['kantor_cabang'] ?? '')) ?: ($karyawan->unit ?: $karyawan->kantor_cabang ?: 'Kantor Pusat Sudirman');
        $branchOrUnit = trim((string) ($validated['kantor_cabang'] ?? '')) ?: $unitOrBranch;
        $stKerja = strtoupper(trim((string) $validated['st_kerja']));
        if (in_array($stKerja, ['TETAP', 'ACTIVE'], true)) {
            $stKerja = 'AKTIF';
        }

        $karyawan->update([
            'nik' => trim($validated['nik']),
            'nama' => $validated['nama'],
            'nama_panggilan' => $validated['nama_panggilan'] ?? $karyawan->nama_panggilan,
            'jk' => $validated['jk'] ?? $karyawan->jk,
            'email' => $validated['email'],
            'hp' => $validated['hp'] ?? $karyawan->hp,
            'bank_name' => array_key_exists('bank_name', $validated) ? $validated['bank_name'] : $karyawan->bank_name,
            'account_number' => array_key_exists('account_number', $validated) ? $validated['account_number'] : $karyawan->account_number,
            'account_name' => array_key_exists('account_name', $validated) ? $validated['account_name'] : $karyawan->account_name,
            'departemen' => $validated['departemen'],
            'direktorat' => array_key_exists('direktorat', $validated) ? $validated['direktorat'] : $karyawan->direktorat,
            'unit' => $unitOrBranch,
            'jabatan' => $validated['jabatan'],
            'kantor_cabang' => $branchOrUnit,
            'golongan' => $validated['golongan'] ?? $karyawan->golongan,
            'st_kerja' => $stKerja,
            'tgl_masuk' => $validated['tgl_masuk'] ?? $karyawan->tgl_masuk,
            'target_jam_pelatihan' => $validated['target_jam_pelatihan'] ?? $karyawan->target_jam_pelatihan,
            'is_active' => ! in_array($stKerja, ['RESIGN', 'NONAKTIF', 'DISABLED'], true),
        ]);

        $this->syncLinkedUserFromKaryawan($karyawan, $validated);

        AuditLog::record('UPDATE_KARYAWAN', $karyawan, $oldKaryawan, $karyawan->fresh()->toArray());

        return response()->json([
            'message' => "Data karyawan {$karyawan->nama} ({$karyawan->nik}) berhasil diperbarui.",
            'karyawan' => $karyawan->fresh(['user.level']),
        ]);
    }

    /**
     * Synchronize or provision unified User account for a Karyawan with portal flags & RBAC Role.
     *
     * @param  array<string, mixed>  $validated
     */
    private function syncLinkedUserFromKaryawan(Karyawan $karyawan, array $validated): void
    {
        $existingUser = User::where('karyawan_id', $karyawan->karyawan_id)
            ->orWhere('nik', $karyawan->nik)
            ->orWhere('email', $karyawan->email)
            ->orWhereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [$karyawan->nama])
            ->first();

        $canEmployee = array_key_exists('can_access_employee_portal', $validated)
            ? (bool) $validated['can_access_employee_portal']
            : ($existingUser ? (bool) $existingUser->can_access_employee_portal : true);

        $canSuperapp = array_key_exists('can_access_superapp', $validated)
            ? (bool) $validated['can_access_superapp']
            : ($existingUser ? (bool) $existingUser->can_access_superapp : false);

        $levelId = $validated['level_id'] ?? $existingUser?->level_id;
        $level = $levelId ? UserLevel::find($levelId) : UserLevel::where('level', 'Employee / Participant')->first();
        $resolvedPassword = null;

        if ($existingUser) {
            $existingUser->nik = $karyawan->nik;
            $existingUser->name = $karyawan->nama;
            $existingUser->email = $karyawan->email;
            $existingUser->karyawan_id = $karyawan->karyawan_id;
            $existingUser->department = $karyawan->departemen;
            $existingUser->branch = $karyawan->kantor_cabang;
            $existingUser->phone = $karyawan->hp;
            $existingUser->is_active = (bool) $karyawan->is_active;
            $existingUser->can_access_employee_portal = $canEmployee;
            $existingUser->can_access_superapp = $canSuperapp;
            if ($level) {
                $existingUser->level_id = $level->level_id;
                $existingUser->role_name = $level->level;
            }
            if (! empty($validated['password'])) {
                $existingUser->password = Hash::make($validated['password']);
            }
            $existingUser->save();
            $resolvedPassword = $existingUser->password;
        } else {
            $resolvedPassword = Hash::make($validated['password'] ?? Str::password(16));
            $existingUser = User::create([
                'nik' => $karyawan->nik,
                'name' => $karyawan->nama,
                'email' => $karyawan->email,
                'password' => $resolvedPassword,
                'role_name' => $level?->level ?? 'Employee / Participant',
                'level_id' => $level?->level_id,
                'karyawan_id' => $karyawan->karyawan_id,
                'department' => $karyawan->departemen,
                'branch' => $karyawan->kantor_cabang,
                'phone' => $karyawan->hp,
                'is_active' => (bool) $karyawan->is_active,
                'can_access_employee_portal' => $canEmployee,
                'can_access_superapp' => $canSuperapp,
            ]);
        }

        // Sync LDMS compatibility "user" table too
        if ($level?->level_id && DB::getSchemaBuilder()->hasTable('user')) {
            $username = explode('@', $karyawan->email)[0];
            $ldmsExists = DB::table('user')->where('karyawan_id', $karyawan->karyawan_id)
                ->orWhere('email', $karyawan->email)
                ->first();
            $ldmsPayload = [
                'username' => $username,
                'nama' => $karyawan->nama,
                'telpon' => $karyawan->hp,
                'email' => $karyawan->email,
                'level_id' => $level->level_id,
                'karyawan_id' => $karyawan->karyawan_id,
                'is_active' => (bool) $karyawan->is_active,
                'can_access_employee_portal' => $canEmployee,
                'can_access_superapp' => $canSuperapp,
                'updated_at' => now(),
            ];
            if ($ldmsExists) {
                if (! empty($validated['password'])) {
                    $ldmsPayload['password'] = $resolvedPassword;
                }
                DB::table('user')->where('user_id', $ldmsExists->user_id)->update($ldmsPayload);
            } else {
                $ldmsPayload['password'] = $resolvedPassword;
                $ldmsPayload['created_at'] = now();
                DB::table('user')->insert($ldmsPayload);
            }
        }
    }

    /**
     * POST /api/karyawan/import
     * Import Excel Master Karyawan (preview & commit) sekaligus menonaktifkan (disable)
     * karyawan dan akun user yang sudah tidak ada dalam data master.
     */
    public function importKaryawan(Request $request): JsonResponse
    {
        @set_time_limit(180);

        $actor = $request->user();
        $isActorSuperAdmin = $actor && ($actor->role_name === 'Super Admin' || ($actor->level && $actor->level->is_admin));

        if (! $isActorSuperAdmin && ! ($actor?->hasAccess('karyawan/manage') && $actor?->hasAccess('users/manage'))) {
            return response()->json([
                'message' => 'Akses ditolak: Import Master Karyawan membutuhkan izin karyawan/manage dan users/manage.',
            ], 403);
        }

        $validated = $request->validate([
            'mode' => 'required|in:preview,commit',
            'disable_missing' => 'nullable|boolean',
            'rows' => 'required|array|min:1',
        ]);

        $mode = $validated['mode'];
        $disableMissing = $request->boolean('disable_missing', false);

        $levelsByName = UserLevel::all()->keyBy(fn ($l) => strtolower(trim((string) $l->level)));
        $defaultEmpLevel = $levelsByName->get('employee / participant');
        $existingAll = Karyawan::withTrashed()->with('user.level')->get();
        $existingByNik = $existingAll->keyBy(fn ($k) => strtolower(trim((string) $k->nik)));

        $parseBool = static function ($val, ?bool $fallback): ?bool {
            if ($val === null || $val === '') {
                return $fallback;
            }
            if (is_bool($val)) {
                return $val;
            }
            $str = strtolower(trim((string) $val));
            if (in_array($str, ['1', 'true', 'yes', 'ya', 'y', 'aktif', 'active'], true)) {
                return true;
            }
            if (in_array($str, ['0', 'false', 'no', 'tidak', 't', 'nonaktif', 'disabled', 'inactive'], true)) {
                return false;
            }

            return $fallback;
        };

        $parseDate = static function ($val): ?string {
            if ($val === null || $val === '') {
                return null;
            }
            if (is_numeric($val)) {
                $serial = (int) floor((float) $val);
                if ($serial > 20000 && $serial < 80000) {
                    return Carbon::create(1899, 12, 30)->addDays($serial)->toDateString();
                }
            }
            $str = trim((string) $val);
            if ($str === '') {
                return null;
            }
            try {
                if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $str)) {
                    return Carbon::createFromFormat('d/m/Y', $str)->toDateString();
                }

                return Carbon::parse($str)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        };

        $seenNiks = [];
        $previewRows = [];
        $createCount = 0;
        $updateCount = 0;
        $restoreCount = 0;
        $invalidCount = 0;
        $importedNikSet = [];
        $importedEmailSet = [];

        foreach ($validated['rows'] as $idx => $raw) {
            $nik = trim((string) ($raw['nik'] ?? ''));
            $nama = trim((string) ($raw['nama'] ?? ''));
            $email = trim((string) ($raw['email'] ?? ''));

            $rowNo = (int) ($raw['row_no'] ?? ($idx + 2));

            if ($nik === '' || $nama === '') {
                $invalidCount++;
                $previewRows[] = [
                    'row_no' => $rowNo,
                    'nik' => $nik,
                    'nama' => $nama,
                    'email' => $email,
                    'departemen' => trim((string) ($raw['departemen'] ?? '')),
                    'jabatan' => trim((string) ($raw['jabatan'] ?? '')),
                    'st_kerja' => strtoupper(trim((string) ($raw['st_kerja'] ?? 'AKTIF'))),
                    'action' => 'INVALID',
                    'note' => 'NIK dan Nama Lengkap wajib diisi.',
                ];

                continue;
            }

            $nikKey = strtolower($nik);
            if (isset($seenNiks[$nikKey])) {
                $invalidCount++;
                $previewRows[] = [
                    'row_no' => $rowNo,
                    'nik' => $nik,
                    'nama' => $nama,
                    'email' => $email,
                    'departemen' => trim((string) ($raw['departemen'] ?? '')),
                    'jabatan' => trim((string) ($raw['jabatan'] ?? '')),
                    'st_kerja' => strtoupper(trim((string) ($raw['st_kerja'] ?? 'AKTIF'))),
                    'action' => 'INVALID',
                    'note' => 'Duplikat NIK dalam file Excel.',
                ];

                continue;
            }
            $seenNiks[$nikKey] = true;

            // Strict NIK-first matching so existing NIKs always UPDATE and never create duplicates
            $existing = $existingByNik->get($nikKey);
            $matchedBy = $existing ? 'NIK' : null;
            if (! $existing && $email !== '') {
                $existing = $existingAll->first(fn ($k) => strtolower(trim((string) $k->email)) === strtolower($email));
                if ($existing) {
                    $matchedBy = 'EMAIL';
                }
            }
            $resolvedEmail = $email !== ''
                ? $email
                : ($existing?->email ?: strtolower(preg_replace('/[^A-Za-z0-9._-]/', '', $nik)).'@bws.co.id');

            $jkRaw = strtoupper(trim((string) ($raw['jk'] ?? ($existing?->jk ?? 'L'))));
            $jk = in_array($jkRaw, ['P', 'F', 'FEMALE', 'PEREMPUAN', 'WANITA'], true) ? 'P' : 'L';

            $stRaw = strtoupper(trim((string) ($raw['st_kerja'] ?? ($existing?->st_kerja ?? 'AKTIF'))));
            if (in_array($stRaw, ['ACTIVE', 'TETAP', 'PERMANENT'], true)) {
                $stRaw = 'AKTIF';
            } elseif (in_array($stRaw, ['CONTRACT'], true)) {
                $stRaw = 'KONTRAK';
            } elseif (in_array($stRaw, ['DISABLED', 'INACTIVE', 'TIDAK AKTIF'], true)) {
                $stRaw = 'NONAKTIF';
            }
            $allowedStatuses = ['AKTIF', 'KONTRAK', 'PROBATION', 'RESIGN', 'NONAKTIF'];
            $stKerja = in_array($stRaw, $allowedStatuses, true) ? $stRaw : 'AKTIF';

            $direktorat = trim((string) ($raw['direktorat'] ?? ($existing?->direktorat ?? '')));
            $unit = trim((string) ($raw['unit'] ?? ($raw['kantor_cabang'] ?? ($existing?->unit ?: ($existing?->kantor_cabang ?: 'Kantor Pusat Sudirman')))));
            $branch = trim((string) ($raw['kantor_cabang'] ?? '')) ?: $unit;
            $joinDate = $parseDate($raw['tgl_masuk'] ?? null) ?? ($existing?->tgl_masuk ? Carbon::parse($existing->tgl_masuk)->toDateString() : now()->toDateString());

            $roleInput = strtolower(trim((string) ($raw['role_name'] ?? '')));
            $matchedLevel = $roleInput !== '' ? $levelsByName->get($roleInput) : null;
            if ($matchedLevel && ($matchedLevel->is_admin || strtolower(trim((string) $matchedLevel->level)) === 'super admin') && ! $isActorSuperAdmin) {
                return response()->json([
                    'message' => "Pelanggaran Keamanan: Hanya Super Admin yang dapat menetapkan role Super Admin pada baris {$rowNo}.",
                ], 403);
            }
            if ($existing?->user && ($existing->user->role_name === 'Super Admin' || $existing->user->level?->is_admin) && ! $isActorSuperAdmin) {
                return response()->json([
                    'message' => "Pelanggaran Keamanan: Non-Super Admin dilarang memodifikasi akun Super Admin pada baris {$rowNo}.",
                ], 403);
            }
            $levelId = $matchedLevel?->level_id ?? $existing?->user?->level_id ?? $defaultEmpLevel?->level_id;
            $levelName = $matchedLevel?->level ?? $existing?->user?->level?->level ?? $existing?->user?->role_name ?? ($defaultEmpLevel?->level ?? 'Employee / Participant');

            $canEmp = $parseBool($raw['can_access_employee_portal'] ?? null, $existing?->user ? (bool) ($existing->user->can_access_employee_portal ?? true) : true);
            $canSuper = $parseBool($raw['can_access_superapp'] ?? null, $existing?->user ? (bool) $existing->user->can_access_superapp : false);

            $action = 'CREATE';
            if ($existing) {
                $action = $existing->trashed() ? 'RESTORE' : 'UPDATE';
            }

            if ($action === 'CREATE') {
                $createCount++;
            } elseif ($action === 'RESTORE') {
                $restoreCount++;
            } else {
                $updateCount++;
            }

            $importedNikSet[$nikKey] = true;
            $importedEmailSet[strtolower($resolvedEmail)] = true;

            $previewRows[] = [
                'row_no' => $rowNo,
                'nik' => $nik,
                'nama' => $nama,
                'nama_panggilan' => trim((string) ($raw['nama_panggilan'] ?? ($existing?->nama_panggilan ?: explode(' ', $nama)[0]))),
                'jk' => $jk,
                'email' => $resolvedEmail,
                'hp' => trim((string) ($raw['hp'] ?? ($existing?->hp ?: '+62 811-'))),
                'departemen' => trim((string) ($raw['departemen'] ?? ($existing?->departemen ?: 'Human Capital'))),
                'direktorat' => $direktorat,
                'unit' => $unit,
                'jabatan' => trim((string) ($raw['jabatan'] ?? ($existing?->jabatan ?: 'Staff'))),
                'kantor_cabang' => $branch,
                'golongan' => trim((string) ($raw['golongan'] ?? ($existing?->golongan ?: 'Officer'))),
                'st_kerja' => $stKerja,
                'tgl_masuk' => $joinDate,
                'target_jam_pelatihan' => max(1, (int) ($raw['target_jam_pelatihan'] ?? ($existing?->target_jam_pelatihan ?? 20))),
                'bank_name' => trim((string) ($raw['bank_name'] ?? ($existing?->bank_name ?? ''))),
                'account_number' => trim((string) ($raw['account_number'] ?? ($existing?->account_number ?? ''))),
                'account_name' => trim((string) ($raw['account_name'] ?? ($existing?->account_name ?: $nama))),
                'can_access_employee_portal' => (bool) $canEmp,
                'can_access_superapp' => (bool) $canSuper,
                'level_id' => $levelId,
                'role_name' => $levelName,
                'action' => $action,
                'note' => $action === 'CREATE'
                    ? 'Karyawan & akun user baru akan dibuat otomatis'
                    : ($action === 'RESTORE'
                        ? 'NIK eksisting terhapus akan dipulihkan & diperbarui (tanpa duplikasi)'
                        : ($matchedBy === 'EMAIL'
                            ? 'Email sudah terdaftar -> Data karyawan & NIK akan diperbarui'
                            : 'NIK sudah terdaftar -> Data karyawan & akun user akan diperbarui (tanpa duplikasi)')),
            ];
        }

        // Detect missing active employees and orphan active users (where Karyawan no longer exists)
        $missingEmployees = [];
        $orphanUsers = [];

        if ($disableMissing && count($importedNikSet) > 0) {
            $activeKaryawans = Karyawan::with('user')->where(function ($q) {
                $q->where('is_active', true)->orWhereNotIn('st_kerja', ['NONAKTIF', 'RESIGN']);
            })->get();

            foreach ($activeKaryawans as $k) {
                $kNik = strtolower(trim((string) $k->nik));
                $kEmail = strtolower(trim((string) $k->email));
                if (isset($importedNikSet[$kNik]) || isset($importedEmailSet[$kEmail])) {
                    continue;
                }
                if ($actor && $actor->karyawan_id && (int) $actor->karyawan_id === (int) $k->karyawan_id) {
                    continue;
                }
                if ($k->user && ($k->user->role_name === 'Super Admin' || $k->user->level?->is_admin)) {
                    continue;
                }
                $missingEmployees[] = [
                    'karyawan_id' => $k->karyawan_id,
                    'nik' => $k->nik,
                    'nama' => $k->nama,
                    'email' => $k->email,
                    'jabatan' => $k->jabatan,
                    'user_id' => $k->user?->id,
                    'user_email' => $k->user?->email,
                ];
            }

            $activeUsers = User::with(['level', 'karyawan'])->where('is_active', true)->get();
            foreach ($activeUsers as $u) {
                if ($actor && (int) $u->id === (int) $actor->id) {
                    continue;
                }
                if ($u->role_name === 'Super Admin' || $u->level?->is_admin) {
                    continue;
                }
                $uNik = strtolower(trim((string) $u->nik));
                $uEmail = strtolower(trim((string) $u->email));
                if (isset($importedNikSet[$uNik]) || isset($importedEmailSet[$uEmail])) {
                    continue;
                }
                $hasValidActiveKaryawan = $u->karyawan && $u->karyawan->is_active && ! in_array($u->karyawan->st_kerja, ['NONAKTIF', 'RESIGN'], true);
                if (! $u->karyawan_id || ! $hasValidActiveKaryawan) {
                    $orphanUsers[] = [
                        'id' => $u->id,
                        'name' => $u->name,
                        'email' => $u->email,
                        'nik' => $u->nik,
                        'role_name' => $u->role_name,
                    ];
                }
            }
        }

        if ($mode === 'preview') {
            return response()->json([
                'mode' => 'preview',
                'summary' => [
                    'total_rows' => count($previewRows),
                    'create_count' => $createCount,
                    'update_count' => $updateCount,
                    'restore_count' => $restoreCount,
                    'invalid_count' => $invalidCount,
                    'to_disable_karyawan_count' => count($missingEmployees),
                    'to_disable_user_count' => count($missingEmployees) + count($orphanUsers),
                ],
                'rows_preview' => $previewRows,
                'missing_employees' => $missingEmployees,
                'orphan_users' => $orphanUsers,
            ]);
        }

        $disabledKaryawanCount = 0;
        $disabledUserCount = 0;

        DB::transaction(function () use ($previewRows, $disableMissing, $missingEmployees, $orphanUsers, &$disabledKaryawanCount, &$disabledUserCount) {
            foreach ($previewRows as $r) {
                if ($r['action'] === 'INVALID') {
                    continue;
                }

                $isActiveEmp = ! in_array($r['st_kerja'], ['NONAKTIF', 'RESIGN'], true);
                $nikNormalized = strtolower(trim((string) $r['nik']));
                $emailNormalized = strtolower(trim((string) $r['email']));

                // Match strictly by normalized NIK first, fallback to email only if NIK is new
                $karyawan = Karyawan::withTrashed()
                    ->whereRaw('LOWER(TRIM(nik)) = ?', [$nikNormalized])
                    ->first();

                if (! $karyawan && $emailNormalized !== '') {
                    $karyawan = Karyawan::withTrashed()
                        ->whereRaw('LOWER(TRIM(email)) = ?', [$emailNormalized])
                        ->first();
                }

                // Prevent email collision if another NIK record holds the same email
                if ($karyawan && $emailNormalized !== '') {
                    $emailOwner = Karyawan::withTrashed()
                        ->whereRaw('LOWER(TRIM(email)) = ?', [$emailNormalized])
                        ->where('karyawan_id', '!=', $karyawan->karyawan_id)
                        ->first();
                    if ($emailOwner) {
                        $emailOwner->email = $emailOwner->nik.'+'.time().'@disabled.local';
                        $emailOwner->save();
                    }
                }

                $payload = [
                    'nik' => $r['nik'],
                    'nama' => $r['nama'],
                    'nama_panggilan' => $r['nama_panggilan'],
                    'jk' => $r['jk'],
                    'email' => $r['email'],
                    'hp' => $r['hp'],
                    'departemen' => $r['departemen'],
                    'direktorat' => $r['direktorat'] ?: null,
                    'unit' => $r['unit'] ?: $r['kantor_cabang'],
                    'jabatan' => $r['jabatan'],
                    'kantor_cabang' => $r['kantor_cabang'],
                    'golongan' => $r['golongan'],
                    'st_kerja' => $r['st_kerja'],
                    'tgl_masuk' => $r['tgl_masuk'] ?? now()->toDateString(),
                    'target_jam_pelatihan' => $r['target_jam_pelatihan'],
                    'bank_name' => $r['bank_name'] ?: null,
                    'account_number' => $r['account_number'] ?: null,
                    'account_name' => $r['account_name'] ?: $r['nama'],
                    'is_active' => $isActiveEmp,
                ];

                if ($karyawan) {
                    if ($karyawan->trashed()) {
                        $karyawan->restore();
                    }
                    $karyawan->update($payload);
                } else {
                    $karyawan = Karyawan::create($payload);
                }

                $this->syncLinkedUserFromKaryawan($karyawan, [
                    'can_access_employee_portal' => $r['can_access_employee_portal'],
                    'can_access_superapp' => $r['can_access_superapp'],
                    'level_id' => $r['level_id'],
                ]);
            }

            if ($disableMissing) {
                $missingIds = array_column($missingEmployees, 'karyawan_id');
                if (! empty($missingIds)) {
                    $toDisableKaryawans = Karyawan::whereIn('karyawan_id', $missingIds)->get();
                    foreach ($toDisableKaryawans as $dk) {
                        $dk->update([
                            'is_active' => false,
                            'st_kerja' => 'NONAKTIF',
                        ]);
                        $disabledKaryawanCount++;

                        $linkedUsers = User::where('karyawan_id', $dk->karyawan_id)
                            ->orWhere('nik', $dk->nik)
                            ->orWhere('email', $dk->email)
                            ->get();
                        foreach ($linkedUsers as $lu) {
                            if ($this->markUserDisabled($lu)) {
                                $disabledUserCount++;
                            }
                        }
                    }
                }

                $orphanIds = array_column($orphanUsers, 'id');
                if (! empty($orphanIds)) {
                    $orphans = User::whereIn('id', $orphanIds)->get();
                    foreach ($orphans as $ou) {
                        if ($this->markUserDisabled($ou)) {
                            $disabledUserCount++;
                        }
                    }
                }
            }
        });

        AuditLog::record('IMPORT_KARYAWAN_EXCEL', null, null, [
            'created' => $createCount,
            'updated' => $updateCount,
            'restored' => $restoreCount,
            'disabled_karyawan' => $disabledKaryawanCount,
            'disabled_users' => $disabledUserCount,
        ]);

        return response()->json([
            'mode' => 'commit',
            'message' => sprintf(
                'Import Excel Master Karyawan selesai: %d baru, %d diperbarui, %d dipulihkan, %d karyawan dinonaktifkan & %d akun user di-disable.',
                $createCount,
                $updateCount,
                $restoreCount,
                $disabledKaryawanCount,
                $disabledUserCount
            ),
            'created_count' => $createCount,
            'updated_count' => $updateCount,
            'restored_count' => $restoreCount,
            'disabled_karyawan_count' => $disabledKaryawanCount,
            'disabled_user_count' => $disabledUserCount,
        ]);
    }

    /**
     * Mark a User account disabled in both `users` and legacy `"user"` table and revoke active tokens.
     */
    private function markUserDisabled(User $user): bool
    {
        if ($user->role_name === 'Super Admin' || $user->level?->is_admin) {
            return false;
        }

        $changed = (bool) $user->is_active;
        $user->tokens()->delete();
        $user->is_active = false;
        $user->save();

        if (DB::getSchemaBuilder()->hasTable('user') && ! empty($user->email)) {
            DB::table('user')->where('email', $user->email)->update([
                'is_active' => false,
                'updated_at' => now(),
            ]);
        }

        return $changed;
    }

    /**
     * DELETE /api/karyawan/{id}
     * Menghapus data karyawan & menonaktifkan (disable) akun user terhubung
     */
    public function destroyKaryawan(Request $request, int $id): JsonResponse
    {
        $karyawan = Karyawan::findOrFail($id);
        $oldKaryawan = $karyawan->toArray();
        $nama = $karyawan->nama;
        $nik = $karyawan->nik;
        $email = $karyawan->email;

        try {
            DB::beginTransaction();

            // Disable user terhubung karena data karyawan sudah tidak ada
            $linkedUsers = User::where('karyawan_id', $id)
                ->orWhere('nik', $nik)
                ->orWhere('email', $email)
                ->get();

            foreach ($linkedUsers as $lu) {
                if ($request->user() && (int) $request->user()->id === (int) $lu->id) {
                    continue;
                }
                $this->markUserDisabled($lu);
                $lu->karyawan_id = null;
                $lu->save();
            }

            if (DB::getSchemaBuilder()->hasTable('user')) {
                DB::table('user')
                    ->where('karyawan_id', $id)
                    ->orWhere('email', $email)
                    ->update([
                        'karyawan_id' => null,
                        'is_active' => false,
                        'updated_at' => now(),
                    ]);
            }

            // Nonaktifkan dan soft-delete karyawan
            $karyawan->is_active = false;
            $karyawan->st_kerja = 'NONAKTIF';
            $karyawan->save();
            $karyawan->delete();

            AuditLog::record('DELETE_KARYAWAN', $karyawan, $oldKaryawan, null);

            DB::commit();

            return response()->json([
                'message' => "Data karyawan {$nama} ({$nik}) berhasil dihapus dan akun user terkait otomatis di-disable.",
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal menghapus data karyawan: '.$e->getMessage(),
            ], 500);
        }
    }
}
