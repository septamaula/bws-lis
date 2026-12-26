# Panduan & Kumpulan Prompt Perbaikan Bertahap (Batch Remediation)

Dokumen ini berisi prompt siap salin (*copy-paste*) untuk menyelesaikan seluruh temuan dari [E2E_TEST_REPORT.md](file:///c:/laragon/www/bws-lis/_dokumentasi/E2E_TEST_REPORT.md) dan [SECURITY_AUDIT_REPORT.md](file:///c:/laragon/www/bws-lis/_dokumentasi/SECURITY_AUDIT_REPORT.md) secara **hemat token, terstruktur, dan tanpa pengerjaan ganda**.

## Aturan Pakai (Agar Hemat Token)
1. **1 Batch = 1 Conversation Baru.** Jangan gabungkan beberapa batch dalam 1 conversation.
2. **Jangan suruh AI membaca ulang seluruh laporan `.md`** — setiap prompt sudah menyertakan ID temuan, file, dan baris target secara langsung.
3. **Urutan yang disarankan:** Mulai dari **Batch 0** (rapikan DB/migrasi/PHPUnit) agar semua batch berikutnya bisa langsung diverifikasi otomatis dengan PHPUnit.
4. **Commit git setelah tiap batch lulus test**, lalu centang checklist di bawah.
5. Gunakan `/compact` hanya jika 1 batch terpaksa panjang karena debugging lanjutan.
6. **JANGAN MENGUBAH AKSES ATAU PASSWORD USER DI DB** — database saat ini sedang dalam masa UAT (*User Acceptance Testing*) oleh user. Dilarang mereset/mengubah password, menghapus akun, atau mengubah akses user yang sudah ada di DB live/UAT. Semua verifikasi dan pengujian wajib berjalan di environment testing terisolasi (SQLite `:memory:` melalui PHPUnit).

---

## Checklist Pelacakan Progres

- [x] **Batch 0** — Fondasi DB, Migrasi, Seeder & Config PHPUnit (`BUG-08`, `BUG-12`, `BUG-15`/`SEC-17`, `BUG-17`)
- [x] **Batch 1** — Bloker Keamanan Cepat: Auth, Upload, Download & Fail-Open (`BUG-01`/`SEC-02`, `BUG-06`/`SEC-12`, `BUG-03`/`SEC-05`, `SEC-01`, `BUG-05`/`SEC-07`)
- [x] **Batch 2** — RBAC Menyeluruh, Import Guard & Maker-Checker (`BUG-02`/`IMP-BUG-02`/`SEC-03`, `BUG-04`/`SEC-06`, `IMP-BUG-01`/`SEC-04`, `BUG-16`)
- [x] **Batch 3** — Proteksi IDOR & Migrasi Storage ke Disk Privat (`SEC-08`, `SEC-09`)
- [x] **Batch 4** — Integritas Bisnis, Import Backend & Portal Learner (`BUG-07`, `BUG-09`, `BUG-10`, `BUG-11`, `BUG-13`, `IMP-BUG-03`–`06`)
- [x] **Batch 5** — Hardening Backend: Session, Password, Headers, CSV, Rate Limit & CORS (`SEC-10`, `SEC-13`–`16`, `BUG-20`/`SEC-18`)
- [x] **Batch 6** — Frontend Fix, Cleanup Dead Code & Update Dependensi (`BUG-14`/`SEC-17`, `IMP-BUG-07`, `IMP-BUG-08`, `BUG-19`, `SEC-11`)

---

## Batch 0 — Fondasi DB, Migrasi, Seeder & Config PHPUnit

> **Target:** `BUG-08`, `BUG-12`, `BUG-15`/`SEC-17`, `BUG-17`  
> **Saran Model:** Ringan/Standar

```text
Kerjakan Batch 0 (fondasi testing & DB). Jangan baca file laporan di _dokumentasi/ agar hemat token; fokus langsung ke file target berikut:

1. BUG-08 (Cross-DB Migration):
   - File: be/database/migrations/2026_12_15_120000_upgrade_program_employee_budgets_for_excel_import.php (sekitar baris 34).
   - Ganti raw SQL MySQL (`ALTER TABLE ... MODIFY ...`) menjadi Laravel Schema Builder portabel (`$table->unsignedBigInteger('class_enrollment_id')->nullable()->change();`) atau percabangan aman per driver DB agar sukses di SQLite, PostgreSQL, dan MySQL.

2. BUG-12 (Incomplete DatabaseSeeder):
   - File: be/database/seeders/DatabaseSeeder.php (sekitar baris 451-453).
   - Pastikan seeder master yang dibutuhkan (`CategorySubCategoryAndYearSeeder`, `MultiApprovalAndTnaSeeder`, dan seeder master terkait) dipanggil di `DatabaseSeeder::run()` secara idempoten.

3. BUG-15 / SEC-17 & BUG-17 (Konfigurasi PHPUnit & APP_KEY):
   - File: be/phpunit.xml (baris 24-30) dan cek be/tests/Feature/ExampleTest.php (baris 11).
   - Hapus kredensial PostgreSQL hardcoded (`postgres`/`root`) dari phpunit.xml. Konfigurasikan testing menggunakan SQLite `:memory:` (atau environment testing terisolasi) serta pastikan `APP_KEY` terisi untuk environment test agar `ExampleTest` tidak error `No application encryption key has been specified`.

Verifikasi:
- Jalankan `vendor/bin/pint --dirty --format agent` di folder `be/`.
- Jalankan `php artisan test --compact --filter=ExampleTest`, `TnaTransferAndCategoryMasterTest`, dan `TransactionBudgetClaimFlowTest`.
- Laporkan ringkas hasil perubahan dan test.
```

---

## Batch 1 — Bloker Keamanan Cepat (Auth, Upload, Download & Fail-Open)

> **Target:** `BUG-01`/`SEC-02`, `BUG-06`/`SEC-12`, `BUG-03`/`SEC-05`, `SEC-01`, `BUG-05`/`SEC-07`  
> **Saran Model:** Standar

```text
Kerjakan Batch 1 (bloker keamanan kritis). Jangan baca file laporan di _dokumentasi/; fokus langsung ke file target berikut:

1. BUG-01 / SEC-02 (Privilege Escalation switch-role):
   - File: be/app/Http/Controllers/Api/AuthApiController.php (baris 176-199), be/routes/api.php (baris 47).
   - Batasi endpoint `POST /api/auth/switch-role` hanya aktif saat `app()->environment(['local', 'testing'])` DAN config flag eksplisit (atau tolak dengan 403/404 untuk non-local dan non-Super Admin).

2. BUG-06 / SEC-12 (PII Leak demo-users):
   - File: be/app/Http/Controllers/Api/AuthApiController.php (baris 15-25), be/routes/api.php (baris 36).
   - Batasi `GET /api/demo-users` agar mengembalikan 404 di luar environment `local`/`testing` (atau jika flag demo tidak aktif).

3. BUG-03 / SEC-05 (Unauthenticated Document Download):
   - File: be/routes/api.php (baris 39-42), TnaApiController.php (766-790), ProgramApiController.php (1145-1160), MemoApiController.php (196-207).
   - Pindahkan `GET /api/tna/{id}/attachment`, `GET /api/programs/{id}/document`, dan `GET /api/memos/{id}/document` ke dalam middleware `auth:sanctum`. Cek juga pemanggilannya di FE (`TnaDetailPage.vue`, `ProgramDetailPage.vue`, `MemoModule.vue`) apakah sudah mengirim token atau perlu penyesuaian agar tidak rusak.

4. SEC-01 (Unrestricted File Upload):
   - File: be/app/Http/Controllers/Api/ClassApiController.php (baris 653-672).
   - Pada `uploadAttachment`, tambahkan whitelist ketat `mimes` & `extensions` (mis. pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png,webp), tolak `.php`, `.phtml`, `.html`, `.htm`, `.svg`, `.js`, `.exe`, dan gunakan nama file/ekstensi yang aman.

5. BUG-05 / SEC-07 (Fail-Open Transaction Approval):
   - File: be/app/Http/Controllers/Api/OperationApiController.php (baris 1185-1195).
   - Ubah `processTransactionApproval` menjadi fail-closed: jika `$currentStep` null atau `approval_flow_steps` kosong, tolak dengan HTTP 422/403 (jangan izinkan approval lolos).

Verifikasi:
- Buat 1 feature test baru `be/tests/Feature/SecurityBatch1Test.php` yang menguji semua 5 kasus di atas (positive & negative).
- Jalankan `vendor/bin/pint --dirty --format agent` dan `php artisan test --compact --filter=SecurityBatch1Test`.
```

---

## Batch 2 — RBAC Menyeluruh, Import Guard & Dual-Control Maker-Checker

> **Target:** `BUG-02`/`IMP-BUG-02`/`SEC-03`, `BUG-04`/`SEC-06`, `IMP-BUG-01`/`SEC-04`, `BUG-16` (+ warning `PAY-N01`, `IMP-ATT-N01`, `IMP-TNA-N01`)  
> **Saran Model:** Kuat (karena menyangkut arsitektur middleware RBAC lintas route)

```text
Kerjakan Batch 2 (RBAC menyeluruh & Dual-Control). Jangan baca file laporan di _dokumentasi/; fokus langsung ke file target berikut:

1. BUG-02 / IMP-BUG-02 / SEC-03 (Middleware RBAC Terpusat):
   - File: be/routes/api.php (baris 45-276) dan cek struktur `User` / `UserLevel` (`can_access_superapp`, `is_admin`, `access_keys`).
   - Buat middleware RBAC reusable (mis. `EnsureSuperappAccess` dan `EnsurePermission:<key>`) dan daftarkan di bootstrap/app.php.
   - Terapkan pada seluruh route admin, master data, dashboard, reporting/audit, approval settings, payment forms (`POST /api/payment-forms`), mutasi TNA/Program/Class/Attendance, serta 5 endpoint import:
     * `POST /api/programs/{id}/import-classes`
     * `POST /api/programs/{id}/import-budgets`
     * `POST /api/classes/{id}/import-participants`
     * `POST /api/payment-details/import`
     * `POST /api/karyawan/import`
   - Pastikan portal learner (`/api/portal/*` & endpoint sah learner) tetap bisa diakses oleh Employee.

2. BUG-04 / SEC-06 (Maker-Checker Bypass):
   - File: ClassApiController.php (708-735), TnaApiController.php (796-805), ProgramApiController.php, FiscalYearApiController.php.
   - Wajibkan verifikasi role/permission Checker/Admin (mis. `class/checker_approve`, `tna/approve`, `program/delete`) selain cek `maker_id !== user->id`.

3. IMP-BUG-01 / SEC-04 (Import Karyawan Mass Lockout & Escalation):
   - File: be/app/Http/Controllers/Api/UserRbacApiController.php (baris 935-950, 1288-1315).
   - Wajibkan permission `karyawan/manage` + `users/manage`.
   - Ubah default `disable_missing` menjadi `false` (opt-in eksplisit).
   - Larang import menetapkan role `Super Admin` / `is_admin=true` kecuali pemanggil adalah Super Admin.

4. BUG-16 (Payment Form Final Approval Test Drift):
   - File: PaymentFlowApiController.php (724-731), be/tests/Feature/PaymentDetailsAndFormFlowTest.php (baris 273), dan seeder UserLevel Kadiv.
   - Sinkronkan permission `approvals/payment_final` pada level Kadiv dan pastikan test `PaymentDetailsAndFormFlowTest` lulus.

Verifikasi:
- Buat feature test `be/tests/Feature/RbacAndDualControlTest.php` yang memastikan Employee biasa mendapat 403 di seluruh endpoint admin/import/checker, sedangkan role berwenang tetap 200/201.
- Jalankan `vendor/bin/pint --dirty --format agent`.
- Jalankan `php artisan test --compact --filter="RbacAndDualControlTest|PaymentDetailsAndFormFlowTest|ProgramExcelImportsTest"`.
```

---

## Batch 3 — Proteksi IDOR & Migrasi Storage ke Disk Privat

> **Target:** `SEC-08`, `SEC-09`  
> **Saran Model:** Kuat (menyangkut Policy + perubahan disk penyimpanan & unduhan)

```text
Kerjakan Batch 3 (IDOR protection & private storage). Jangan baca file laporan di _dokumentasi/; fokus langsung ke file target berikut:

1. SEC-08 (Cross-User IDOR):
   - File:
     * be/app/Http/Controllers/Api/OperationApiController.php (baris 420-460 untuk `showTransaction` & `downloadReceipt`, baris 1412-1427 untuk `downloadTaskFile`)
     * be/app/Http/Controllers/Api/ClassApiController.php (baris 677-703 untuk `downloadAttachment`)
   - Buat Laravel Policy (atau helper otorisasi terpusat) untuk `FinancialTransaction`, `TrainingTask`, dan `TrainingClass`:
     * Transaksi & kwitansi: hanya pemilik (`maker_id`/`user_id`), approver terkait, atau admin berizin (`transaction/*`) yang boleh baca/unduh; selain itu 403.
     * File tugas (`downloadTaskFile`): hanya pemilik enrollment, fasilitator kelas, atau admin berizin; selain itu 403.
     * Lampiran kelas (`downloadAttachment`): hanya peserta terdaftar di kelas terkait, fasilitator, atau admin berizin; selain itu 403.

2. SEC-09 (Migrasi Dokumen Sensitif dari Disk `public` ke Disk Privat):
   - File: be/config/filesystems.php (baris 40-79) dan 7 controller API yang memakai `Storage::disk('public')` (`ClassApiController`, `DashboardApiController`, `MemoApiController`, `OperationApiController`, `ProgramApiController`, `TnaApiController`, `TnaBudgetTransferApiController`).
   - Pindahkan penyimpanan dokumen internal/sensitif (kwitansi, lampiran TNA, dokumen program, memo, tugas, surat izin, lampiran kelas) ke disk privat (`local` / disk `private` di `storage/app/private`).
   - Pertahankan fallback baca ke `public` sementara hanya jika diperlukan untuk backward compatibility file lama, dan pastikan unduhan hanya lewat controller terotorisasi.

Verifikasi:
- Buat feature test `be/tests/Feature/IdorAndPrivateStorageTest.php` yang menguji `empB` ditolak (403) mengakses transaksi, kwitansi, tugas, dan lampiran kelas milik `empA`, serta file baru tersimpan di disk privat (bukan `public`).
- Jalankan `vendor/bin/pint --dirty --format agent` dan `php artisan test --compact --filter=IdorAndPrivateStorageTest`.
```

---

## Batch 4 — Integritas Bisnis, Import Backend & Portal Learner

> **Target:** `BUG-07`, `BUG-09`, `BUG-10`, `BUG-11`, `BUG-13`, `IMP-BUG-03`, `IMP-BUG-04`, `IMP-BUG-05`, `IMP-BUG-06`  
> **Saran Model:** Standar

```text
Kerjakan Batch 4 (business logic, import BE & learner portal). Jangan baca file laporan di _dokumentasi/; fokus langsung ke file target berikut:

1. BUG-07 (Syarat Kehadiran Sertifikat >= 80%):
   - File: be/app/Services/ParticipantScoringService.php (baris 16-231).
   - Pada `isEligibleForCertificate()`, ganti cek `attendance_percentage > 0` menjadi `(float) ($enrollment->attendance_percentage ?? 0) >= self::MIN_CERTIFICATE_ATTENDANCE`.

2. BUG-09 (State Guard Approval Kelas):
   - File: be/app/Http/Controllers/Api/ClassApiController.php (baris 708-735).
   - Tolak dengan HTTP 422 jika `dual_control_status` bukan `PENDING_CHECKER` (cegah kelas `APPROVED` ditimpa mundur jadi `REJECTED`).

3. BUG-10 & BUG-11 & BUG-13 (Learner Portal Self-Enroll & Reimbursement):
   - File: be/app/Http/Controllers/Api/DashboardApiController.php (baris 616-650, 690-730, 711) & OperationApiController.php (1118-1128).
   - `POST /api/portal/classes/join`: wajibkan `$class->dual_control_status === 'APPROVED'` (tolak 422 jika REJECTED/PENDING).
   - `POST /api/portal/transactions`: validasi user benar-benar terdaftar (`ClassEnrollment`) di kelas tersebut dan status kelas `APPROVED`.
   - Refactor generator nomor transaksi agar memakai helper/service terpusat dengan proteksi duplikasi/loop `exists()` (bukan `count() + 1` mentah).

4. IMP-BUG-03 & IMP-BUG-04 (Import Peserta Kelas):
   - File: be/app/Http/Controllers/Api/ClassApiController.php (baris 1395-1600).
   - Tolak (422) jika status kelas bukan `APPROVED`/aktif (cegah import ke kelas `REJECTED`).
   - Deduplikasi NIK dalam 1 batch upload (update map `$existingByNik` tiap insert) dan validasi sisa `max_quota` bila `!$class->is_unlimited`.

5. IMP-BUG-05 (Import Payment Details CF):
   - File: be/app/Http/Controllers/Api/PaymentFlowApiController.php (baris 494-595).
   - Saat `mode: commit`: tolak/skip baris duplikat `check_key`, validasi `amount > 0` (tolak nominal negatif, jangan diam-diam diubah ke 0.00), dan tolak baris dengan `cls_code`/`program_code` yang tidak ditemukan di DB (cegah ghost row).

6. IMP-BUG-06 (Import Anggaran Pegawai RAB):
   - File: be/app/Http/Controllers/Api/ProgramApiController.php (baris 1601-1626) & service excelImport terkait.
   - Tambahkan validasi `numeric|min:0` untuk seluruh kolom biaya agar nilai negatif (mis. `-999999`) ditolak dengan 422.

Verifikasi:
- Buat/update feature test `be/tests/Feature/BusinessIntegrityAndImportTest.php` untuk mencakup semua poin di atas.
- Jalankan `vendor/bin/pint --dirty --format agent`.
- Jalankan `php artisan test --compact --filter="AssessmentAndEvaluationFlowTest|BusinessIntegrityAndImportTest|ProgramExcelImportsTest"`.
```

---

## Batch 5 — Hardening Backend (Session, Password, Headers, CSV, Rate Limit & CORS)

> **Target:** `SEC-10`, `SEC-13`, `SEC-14`, `SEC-15`, `SEC-16`, `BUG-20`/`SEC-18`  
> **Saran Model:** Ringan/Standar

```text
Kerjakan Batch 5 (hardening keamanan backend). Jangan baca file laporan di _dokumentasi/; fokus langsung ke file target berikut:

1. SEC-10 (Sanctum Token Expiration):
   - File: be/config/sanctum.php (baris 51).
   - Set `'expiration' => (int) env('SANCTUM_EXPIRATION', 480)` (tidak lagi `null`).

2. SEC-13 (Password Policy & Hapus Default `password123`):
   - File: be/app/Http/Controllers/Api/UserRbacApiController.php (baris 211, 720, 793, 881).
   - Terapkan `Illuminate\Validation\Rules\Password::min(10)->mixedCase()->numbers()->symbols()` (atau minimal sesuai konvensi app tanpa breaking existing test — cek test user dulu).
   - Ganti fallback hardcoded `'password123'` saat sinkronisasi karyawan dengan random strong password (`Str::password(16)` / `Str::random(24)`).

3. SEC-14 (Security Headers & CSP):
   - File: be/app/Http/Middleware/SecurityHeadersMiddleware.php (baris 15-46).
   - Tambahkan header `Content-Security-Policy` (atau `Content-Security-Policy-Report-Only` yang aman untuk API/SPA) dan hapus/ubah `X-XSS-Protection` menjadi `0` sesuai rekomendasi OWASP modern.

4. SEC-15 (CSV Formula Injection):
   - File: be/app/Http/Controllers/Api/DashboardApiController.php (baris 1166-1208).
   - Pada `exportAuditLogs`, buat helper sanitasi sel CSV yang memberi prefix `'` pada string yang diawali `=`, `+`, `-`, `@`, `\t`, atau `\r` sebelum `fputcsv()`.

5. SEC-16 (Rate Limiting):
   - File: be/app/Http/Controllers/Api/AuthApiController.php (baris 61-82), be/routes/api.php, dan AppServiceProvider.php.
   - Ubah throttle key login menjadi kombinasi `strtolower($loginInput).'|'.$request->ip()` (plus batas IP yang lebih longgar agar tidak mengunci 1 kantor/NAT).
   - Pasang middleware `throttle:api` pada route API dan throttle lebih ketat pada endpoint upload/import/export.

6. BUG-20 / SEC-18 (CORS per Environment):
   - File: be/config/cors.php (baris 20-45).
   - Ambil `allowed_origins` dari env, batasi `allowed_methods` dan `allowed_headers` secara eksplisit, dan hanya aktifkan pattern `localhost`/`.test` saat bukan `production`.

Verifikasi:
- Buat feature test `be/tests/Feature/SecurityHardeningTest.php` untuk menguji token expiration, password lemah ditolak, header CSP & tanpa X-XSS-Protection `1; mode=block`, CSV formula escaped, dan rate limit login per email+IP.
- Jalankan `vendor/bin/pint --dirty --format agent` dan `php artisan test --compact --filter=SecurityHardeningTest`.
```

---

## Batch 6 — Perbaikan Frontend, Cleanup Dead Code & Audit Dependensi

> **Target:** `BUG-14`/`SEC-17`, `IMP-BUG-07`, `IMP-BUG-08`, `BUG-19`, `SEC-11` *(opsional: `BUG-18`)*  
> **Saran Model:** Ringan/Standar

```text
Kerjakan Batch 6 (perbaikan FE, dead code & dependensi). Jangan baca file laporan di _dokumentasi/; fokus langsung ke file target berikut:

1. BUG-14 / SEC-17 (Fail-Closed Client RBAC):
   - File: fe/src/stores/auth.js (baris 29-38).
   - Ubah default fallback `hasPermission()` dari `return true;` menjadi `return false;` ketika `user.value.access_keys` bukan array.

2. IMP-BUG-07 (Reset File Input & Dedup Import Peserta Buat Kelas):
   - File: fe/src/components/modules/classes/ClassCreatePage.vue (baris 906-927).
   - Tambahkan `if (e.target) e.target.value = ''` pada blok `finally` di `handleParticipantFileChange`.
   - Tambahkan deduplikasi berdasarkan NIK pada `confirmParticipantImport` mode `replace`.

3. IMP-BUG-08 (Warning Kategori & Dedup Judul pada Import Excel TNA):
   - File: fe/src/components/modules/tna/TnaCreatePage.vue (baris 330-385).
   - Tampilkan indikator/warning jelas di preview jika nama kategori dari Excel tidak cocok dengan Master Kategori aktif (bukan silent `category_id: null`).
   - Cek duplikasi judul program pada mode `append`.

4. BUG-19 (Cleanup Dead Code Backend):
   - File: be/app/Http/Controllers/Api/ProgramApiController.php (baris 1148-1149) — hapus variabel mati `$oldStatus` dan `$oldStep` di `downloadDocument()`.
   - Cek 7 legacy web controller di `be/app/Http/Controllers/*.php` (di luar `Api/`) terhadap `be/routes/web.php`: laporkan daftar file yang aman dihapus, dan hapus hanya yang benar-benar tidak direferensikan di mana pun (termasuk di test).

5. SEC-11 (Audit Dependensi — Hati-hati Breaking Change):
   - Jangan langsung ubah major version tanpa izin.
   - Cek `fe/package.json`: jalankan `npm audit fix` (tanpa `--force`) untuk patch `axios`, dan berikan rekomendasi singkat rencana migrasi `xlsx@0.18.5` ke `exceljs` / SheetJS `>=0.20.x`.
   - Untuk backend (`be/`): tampilkan paket mana yang bisa di-patch aman via `composer update --with-all-dependencies` (patch/minor) tanpa breaking change sebelum dieksekusi, atau jalankan jika aman lalu verifikasi full test suite.

Verifikasi:
- Di `fe/`: jalankan `npm run build` dan pastikan build hijau.
- Di `be/`: jalankan `vendor/bin/pint --dirty --format agent` dan `php artisan test --compact`.
```
