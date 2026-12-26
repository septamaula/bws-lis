# Laporan Pengujian & Audit Keamanan — BWS LIS

**Dokumen:** Audit Keamanan Aplikasi (Defensive Security Assessment)  
**Tanggal Uji:** 26 Desember 2026  
**Metode Uji:** Audit Kode Statis (SAST) + Review Konfigurasi & Header + Audit Dependensi (`composer audit` & `npm audit`) + Automated Security Probe (PHPUnit di database SQLite scratch terisolasi, tanpa browser UI)  
**Cakupan:** Backend Laravel 13.17 / PHP 8.3 (`be/` — 184 route API) & Frontend Vue 3.5 + Vite 8 (`fe/` — 228 pemanggilan `apiClient.*`)  
**Standar Acuan:** OWASP API Security Top 10 (2023), OWASP Web Top 10, & referensi regulasi perbankan internal (POJK No. 11/POJK.03/2022)  
**Dokumen Terkait:** [E2E_TEST_REPORT.md](file:///c:/laragon/www/bws-lis/_dokumentasi/E2E_TEST_REPORT.md)  
**Catatan Keamanan Data:** Seluruh pengujian otomatis dijalankan pada database SQLite terisolasi (*scratch*) dengan `Storage::fake('public')` tanpa memodifikasi kode aplikasi produksi, file unggahan asli, maupun database lokal (`be/database/database.sqlite` / PostgreSQL `bws_lis_db`). Seluruh skrip uji sementara telah dibersihkan setelah eksekusi.

---

## 1. Ringkasan Eksekutif & Status Kesiapan Keamanan

> [!CAUTION]
> **STATUS KESIAPAN PRODUKSI: BELUM LAYAK RILIS (*NOT READY FOR PRODUCTION*)**  
> Ditemukan **7 celah keamanan CRITICAL** dan **5 celah keamanan HIGH** yang memungkinkan pengambilalihan penuh sistem, unggah berkas berbahaya tanpa penyaringan, akses dokumen dan data transaksi milik karyawan lain tanpa izin, serta penguncian massal (*mass lockout*) akun pegawai. Seluruh temuan **CRITICAL** wajib ditutup dan diuji ulang sebelum aplikasi dioperasikan di lingkungan produksi.

| Metrik Audit Keamanan | Hasil |
| :--- | :--- |
| **Total Temuan Keamanan Terkonsolidasi** | **18 Temuan** (8 temuan baru + 10 konsolidasi dari audit E2E & Import) |
| **Rincian Berdasarkan Severity** | **Critical: 7** · **High: 5** · **Medium: 5** · **Low: 1** |
| **Automated Security Probe Baru (`SecurityAuditProbeTest`)** | **11 Skenario**: 10 mengonfirmasi celah/gap konfigurasi · 1 PASS (tahan SQL Injection) |
| **Audit Dependensi Backend (`composer audit`)** | **71 Advisory** di **13 paket** (High: 10 · Medium: 49 · Low: 12) |
| **Audit Dependensi Frontend (`npm audit --omit=dev`)** | **2 Advisory** (`xlsx`: **High** tanpa patch · `axios`: **Moderate**) |
| **Pemeriksaan SQL Injection (`whereRaw`/`selectRaw`/`DB::raw`)** | **AMAN** — seluruh input pengguna menggunakan *parameter binding* |
| **Pemeriksaan XSS DOM Frontend (`v-html`/`innerHTML`/`eval`)** | **AMAN** — 0 temuan sink berbahaya di `fe/src/` |
| **Sisa Skrip Debug di `be/public` & `be/storage/app`** | **AMAN** — hanya `be/public/index.php` yang ditemukan |

---

## 2. Penjelasan Non-Teknis untuk Manajemen & Pemilik Bisnis

Bagian ini merangkum seluruh temuan keamanan dalam bahasa bisnis yang lugas tanpa istilah teknis rumit agar mudah dipahami oleh manajemen, pemilik proses bisnis, tim kepatuhan/risiko, dan pemangku kepentingan terkait.

### A. Risiko Sangat Kritis (Bloker Rilis — Harus Ditutup Segera)

| Kode | Ringkasan Masalah | Penjelasan Non-Teknis | Dampak bagi Bisnis |
| :--- | :--- | :--- | :--- |
| **SEC-01**<br>`CRITICAL`<br>*(BARU)* | Fitur unggah lampiran kelas menerima semua jenis file berbahaya | Pada fitur unggah lampiran/materi kelas, sistem hanya membatasi ukuran file tetapi belum memeriksa jenis file yang diunggah. Pengguna bisa mengunggah file program atau halaman web berbahaya (misalnya `.php` atau `.html`) ke area penyimpanan publik server. | Server berisiko disusupi program berbahaya, dipakai menipu pengguna lain, atau melumpuhkan layanan sistem. |
| **SEC-02**<br>`CRITICAL`<br>*(Ref: BUG-01)* | Karyawan biasa dapat menaikkan hak akses menjadi Super Admin | Fitur perpindahan peran (*switch role*) masih aktif tanpa pembatasan lingkungan pengujian maupun pengecekan wewenang admin, sehingga akun karyawan biasa dapat langsung mengubah perannya menjadi Super Admin penuh. | Pengambilalihan penuh seluruh sistem, data karyawan, persetujuan, dan pengaturan keuangan. |
| **SEC-03**<br>`CRITICAL`<br>*(Ref: BUG-02, IMP-BUG-02)* | Menu dan fitur unggah massal khusus admin belum dikunci di server | Hampir seluruh fitur admin (daftar pengguna, pengaturan akses, laporan keuangan, log audit, serta 5 tombol import Excel/CSV) belum memeriksa izin pengguna di sisi server. Karyawan biasa dapat memanggil fitur tersebut secara langsung. | Kebocoran data sensitif perusahaan dan manipulasi anggaran, kelas, peserta, maupun pembayaran tanpa izin pejabat berwenang. |
| **SEC-04**<br>`CRITICAL`<br>*(Ref: IMP-BUG-01)* | Import data karyawan dapat membuat Super Admin & mengunci akun lain | Fitur unggah massal Master Karyawan belum dibatasi hak aksesnya dan secara bawaan langsung menonaktifkan semua karyawan yang tidak tercantum di dalam file unggahan. Satu file berisi 1 baris saja dapat membuat akun admin baru sekaligus menonaktifkan hampir seluruh akun pegawai aktif. | Lumpuhnya operasional pegawai (*lockout* massal) sekaligus pengambilalihan penuh kendali sistem. |
| **SEC-05**<br>`CRITICAL`<br>*(Ref: BUG-03)* | Dokumen internal (TNA, Program, Memo) dapat diunduh tanpa login | Tautan unduhan untuk lampiran TNA, dokumen program kerja, dan memo belum mewajibkan pengguna untuk masuk (login). Siapa pun yang mengetahui atau menebak nomor urut dokumen dapat mengunduhnya langsung. | Risiko tinggi kebocoran dokumen internal dan rahasia perusahaan ke pihak luar yang tidak berwenang. |
| **SEC-06**<br>`CRITICAL`<br>*(Ref: BUG-04)* | Proses kontrol ganda (*Maker-Checker*) dapat dilewati | Pada beberapa fitur (TNA, Program, Tahun Anggaran, dan Persetujuan Kelas), sistem hanya memastikan penyetuju bukan pembuat data, namun belum memverifikasi apakah penyetuju memiliki jabatan atau izin resmi. | Kontrol internal perbankan tidak berjalan efektif; data penting dapat dihapus atau disetujui oleh pihak yang tidak berhak. |
| **SEC-07**<br>`CRITICAL`<br>*(Ref: BUG-05)* | Transaksi keuangan dapat disetujui saat alur persetujuan kosong | Ketika tahapan persetujuan belum dikonfigurasi, sistem tidak menolak permintaan melainkan mengizinkan pengguna biasa (selain pembuat) langsung menyetujui transaksi menjadi *APPROVED*. | Risiko terjadinya persetujuan dan pencairan dana di luar prosedur resmi perusahaan. |

### B. Risiko Tingkat Tinggi (Kebocoran Data, Sesi & Rantai Pasok)

| Kode | Ringkasan Masalah | Penjelasan Non-Teknis | Dampak bagi Bisnis |
| :--- | :--- | :--- | :--- |
| **SEC-08**<br>`HIGH`<br>*(BARU)* | Karyawan dapat melihat dan mengunduh transaksi, kwitansi, tugas, & lampiran milik orang lain | Sistem belum memeriksa kepemilikan data saat pengguna membuka rincian transaksi keuangan, mengunduh bukti kwitansi, mengunduh file tugas peserta, atau mengunduh lampiran kelas tertentu. Selama pengguna mengetahui nomor atau jalur file, data milik rekan kerja lain dapat diakses. | Pelanggaran privasi data karyawan dan kebocoran bukti keuangan/dokumen internal lintas pengguna. |
| **SEC-09**<br>`HIGH`<br>*(BARU)* | Seluruh dokumen sensitif disimpan di folder penyimpanan publik | Bukti kwitansi, lampiran TNA, dokumen program, memo, surat izin, dan tugas peserta seluruhnya disimpan di area penyimpanan publik server (`public` disk), bukan di brankas penyimpanan privat yang wajib melalui pemeriksaan izin aplikasi. | Jika tautan publik server aktif di produksi, dokumen sensitif dapat diakses langsung tanpa melewati proses login maupun pencatatan audit. |
| **SEC-10**<br>`HIGH`<br>*(BARU)* | Sesi login pengguna tidak pernah kedaluwarsa otomatis | Kunci akses (*token*) yang diberikan saat login tidak memiliki batas waktu berlaku (aktif selamanya sampai pengguna menekan tombol keluar) dan disimpan di penyimpanan permanen browser saat opsi "Ingat Saya" aktif. | Jika perangkat atau komputer bersama tertinggal tanpa keluar, akun tetap dapat dipakai tanpa batas waktu oleh orang lain. |
| **SEC-11**<br>`HIGH`<br>*(BARU)* | Komponen perangkat lunak pihak ketiga memiliki celah keamanan dikenal | Pemeriksaan otomatis terhadap pustaka pendukung aplikasi menemukan 71 catatan kerentanan pada sisi server (10 berisiko tinggi) dan 2 pada sisi tampilan, termasuk pustaka pembaca file Excel (`xlsx`) yang memiliki celah berisiko tinggi tanpa pembaruan perbaikan resmi. | Membuka peluang gangguan layanan (aplikasi melambat/macet) atau pemanfaatan celah yang sudah diketahui luas oleh penyerang. |
| **SEC-12**<br>`HIGH`<br>*(Ref: BUG-06)* | Daftar akun pengguna terbuka bebas di halaman publik | Halaman login memiliki fitur daftar akun demo yang menampilkan NIK, nama, email, jabatan, cabang, dan peran seluruh pengguna tanpa perlu login terlebih dahulu. | Memudahkan pihak tidak bertanggung jawab memetakan target akun untuk percobaan penyusupan. |

### C. Risiko Tingkat Menengah & Rendah (Penguatan Sistem & Kepatuhan)

| Kode | Ringkasan Masalah | Penjelasan Non-Teknis | Dampak bagi Bisnis |
| :--- | :--- | :--- | :--- |
| **SEC-13**<br>`MEDIUM`<br>*(BARU)* | Syarat kata sandi terlalu lemah & memakai kata sandi bawaan mudah ditebak | Sistem mengizinkan kata sandi hanya 6 karakter sederhana (contoh: `123456`) tanpa syarat kombinasi huruf/angka/simbol. Selain itu, akun baru yang dibuat dari data karyawan tanpa kata sandi otomatis memakai sandi bawaan `password123`. | Akun pegawai sangat mudah ditebak atau dibobol dengan percobaan sederhana. |
| **SEC-14**<br>`MEDIUM`<br>*(BARU)* | Perlindungan browser belum lengkap (*Content-Security-Policy* belum aktif) | Sistem sudah memasang sebagian pelindung dasar browser, namun belum memiliki aturan pembatas sumber skrip/konten (*Content-Security-Policy*) serta masih mengirim satu penanda keamanan lama yang sudah tidak direkomendasikan. | Mengurangi lapisan pertahanan tambahan apabila di kemudian hari terjadi celah sisipan kode di sisi tampilan. |
| **SEC-15**<br>`MEDIUM`<br>*(BARU)* | File ekspor laporan Audit Trail rentan terhadap rumus berbahaya di Excel | Saat mengekspor log audit ke format CSV/Excel, teks yang diawali tanda rumus (seperti `=`, `+`, `-`, `@`) tidak dinetralkan terlebih dahulu. Saat file dibuka oleh tim audit atau manajemen di Microsoft Excel, teks tersebut dapat dijalankan sebagai rumus. | Potensi manipulasi tampilan laporan audit atau risiko keamanan pada komputer pemeriksa/auditor. |
| **SEC-16**<br>`MEDIUM`<br>*(BARU)* | Pembatasan percobaan berulang hanya diterapkan di halaman login berdasarkan alamat jaringan | Perlindungan anti-tebakan berulang (*rate limiting*) belum dipasang pada ratusan fitur lain. Di halaman login, pembatasan juga hanya menghitung alamat jaringan (IP), sehingga jika beberapa pegawai satu kantor salah mengetik sandi, seluruh kantor berisiko terkunci sementara selama 3 menit. | Potensi gangguan operasional di jaringan kantor bersama dan penyalahgunaan fitur publik/API secara massal. |
| **SEC-17**<br>`MEDIUM`<br>*(Ref: BUG-14, BUG-15)* | Pengecekan menu di tampilan bersifat permisif & kredensial uji tertulis di konfigurasi | Jika data daftar izin pengguna tidak terbaca di browser, tampilan bawaan menganggap pengguna memiliki akses. Selain itu, file konfigurasi pengujian otomatis menyimpan nama database dan kata sandi secara tertulis langsung (*hardcoded*). | Menu admin berpotensi tetap terlihat pada tampilan pengguna, serta meningkatkan risiko kebocoran kredensial lokal jika kode dibagikan. |
| **SEC-18**<br>`LOW`<br>*(Ref: BUG-20)* | Aturan akses lintas domain (CORS) belum dipisahkan antara pengujian dan produksi | Konfigurasi komunikasi antar domain masih mengizinkan domain lokal pengembangan serta pola subdomain tertentu dengan izin semua metode dan header tanpa membedakan lingkungan produksi. | Perlu diperketat saat tayang di produksi agar hanya alamat resmi perusahaan yang boleh berkomunikasi dengan server. |

---

## 3. Detail Teknis Seluruh Temuan Keamanan (Critical → Low)

### 3.1 Temuan CRITICAL (7 Temuan)

#### SEC-01 · Unrestricted File Upload ke Disk Publik *(BARU)*
- **Letak Modul:** BE: `ClassApiController::uploadAttachment` (`be/routes/api.php`) · FE: Menu Kelas (`ClassCreatePage.vue`, `ClassDetailPage.vue`)
- **Kategori OWASP:** OWASP Web Top 10 A04/A05 (Insecure Design / Security Misconfiguration) · CWE-434 (Unrestricted Upload of File with Dangerous Type)
- **Penjelasan Non-Teknis:** Fitur unggah lampiran kelas tidak menyaring jenis file, sehingga file program berbahaya (`.php`, `.html`, `.svg`) dapat disimpan ke folder publik server.
- **Temuan & Dampak Teknis:** Validasi hanya memeriksa `'file' => 'required|file|max:20480'` tanpa aturan `mimes`/`extensions` atau pemeriksaan *magic bytes*. Ekstensi asli diambil langsung dari `$file->getClientOriginalExtension()` dan disimpan ke `Storage::disk('public')` pada path `attachments/classes/docs` atau `attachments/classes/photos`. Berpotensi menyebabkan *Stored XSS* (via `.html`/`.svg`) hingga *Remote Code Execution (RCE)* apabila web server mengeksekusi PHP di bawah `public/storage`.
- **Cara Uji / Hasil Aktual (`SEC-UPL-01`):** Sebagai `Employee / Participant`, kirim `POST /api/classes/upload-attachment` dengan `probe.php` dan `probe.html` (pada `Storage::fake('public')`).  
  → Aktual: `probe.php` **HTTP 200** (`attachments/classes/docs/20261226105230_dzr52m_probe.php`), `probe.html` **HTTP 200** (`attachments/classes/docs/20261226105230_eefg5p_probe.html`).
- **File & Baris:** [ClassApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/ClassApiController.php#L653-L672)
- **Rekomendasi Perbaikan:**
  1. Tambahkan whitelist ketat sesuai kebutuhan bisnis (mis. `mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png,webp` dan larang `php`, `phtml`, `html`, `htm`, `svg`, `js`, `exe`).
  2. Pindahkan penyimpanan ke disk privat (`local`), bukan `public`.
  3. Tambahkan pemeriksaan RBAC sebelum mengizinkan unggah lampiran kelas.

#### SEC-02 · Privilege Escalation via `switch-role` *(Ref: BUG-01)*
- **Letak Modul:** BE: `AuthApiController::switchRole` (`be/routes/api.php`) · FE: Header Switch Role (`DashboardView.vue`), `fe/src/stores/auth.js`
- **Kategori OWASP:** OWASP API1/API5 (Broken Function Level Authorization)
- **Penjelasan Non-Teknis:** Akun karyawan biasa dapat mengubah perannya menjadi Super Admin tanpa hambatan apa pun.
- **Temuan & Dampak Teknis:** Endpoint `POST /api/auth/switch-role` aktif tanpa guard `app()->isLocal()` dan tanpa otorisasi admin.
- **Cara Uji / Hasil Aktual (Ref: `SEC-02` di E2E):** Sebagai `Employee / Participant`, kirim `POST /api/auth/switch-role` (`{"role_name":"Super Admin"}`) → **HTTP 200**, mengembalikan token Sanctum valid dengan `user.role_name = "Super Admin"`.
- **File & Baris:** `be/app/Http/Controllers/Api/AuthApiController.php#L176-L199`, [api.php](file:///c:/laragon/www/bws-lis/be/routes/api.php#L47)
- **Rekomendasi Perbaikan:** Hapus atau batasi ketat hanya untuk `app()->environment('local', 'testing')` + flag config eksplisit, atau wajibkan izin khusus Super Admin yang sudah terverifikasi.

#### SEC-03 · Broken Access Control (RBAC) Menyeluruh pada Endpoint Admin & 5 Endpoint Import *(Ref: BUG-02 & IMP-BUG-02)*
- **Letak Modul:** BE: `UserRbacApiController`, `DashboardApiController`, `ApprovalSettingApiController`, `ProgramApiController`, `ClassApiController`, `PaymentFlowApiController` · FE: Dashboard, Reporting/Audit Trail, User & RBAC, Settings Multi-Approval, Program Kerja, Kelas, Transaksi
- **Kategori OWASP:** OWASP API5:2023 (Broken Function Level Authorization)
- **Penjelasan Non-Teknis:** Karyawan biasa dapat membuka laporan admin, audit log, membuat akun admin baru, dan menjalankan seluruh fitur import data perusahaan.
- **Temuan & Dampak Teknis:** Mayoritas route di dalam `Route::middleware('auth:sanctum')` tidak memiliki middleware/policy pengecekan `can_access_superapp`, `is_admin`, maupun `access_keys`.
- **Cara Uji / Hasil Aktual (Ref E2E & Import):** Employee biasa memperoleh `200`/`201` pada `GET /api/users`, `POST /api/users`, `GET /api/dashboard`, `GET /api/audit-logs`, `GET /api/audit/export`, `GET /api/approvals/settings`, `POST /api/rbac/levels`, `import-classes`, `import-budgets`, `import-participants`, `payment-details/import`, dan `POST /api/classes`.
- **File & Baris:** [api.php](file:///c:/laragon/www/bws-lis/be/routes/api.php#L45-L276)
- **Rekomendasi Perbaikan:** Terapkan middleware RBAC terpusat per grup/route (memeriksa `can_access_superapp`, `is_admin`, dan permission key spesifik seperti `users/manage`, `rbac/manage`, `reporting/audit_trail`, `program/edit`, `class/create`, `participants/enroll`, `transaction/claim`).

#### SEC-04 · Privilege Escalation + Mass Lockout (DoS) pada Import Master Karyawan *(Ref: IMP-BUG-01)*
- **Letak Modul:** BE: `UserRbacApiController::importKaryawan` · FE: Menu User & RBAC → Master Karyawan (`UserRbacModule.vue`)
- **Kategori OWASP:** OWASP API5 (BFLA) & API4 (Unrestricted Resource Consumption / DoS)
- **Penjelasan Non-Teknis:** Satu file import karyawan dari akun biasa bisa membuat Super Admin baru sekaligus menonaktifkan hampir seluruh pegawai aktif.
- **Temuan & Dampak Teknis:** Tidak ada cek RBAC dan parameter `disable_missing` default bernilai `true`.
- **Cara Uji / Hasil Aktual (Ref: `IMP-KAR-N03`):** Employee biasa mengirim `POST /api/karyawan/import` (`mode: commit`, 1 baris `role_name: Super Admin`) → **HTTP 200**; user rogue menjadi Super Admin dan user non-admin aktif turun dari **9 → 1**.
- **File & Baris:** `be/app/Http/Controllers/Api/UserRbacApiController.php#L935-L950`, `#L1288-L1315`
- **Rekomendasi Perbaikan:** Wajibkan izin `karyawan/manage` + `users/manage`, ubah default `disable_missing` menjadi `false` (*opt-in*), larang penetapan role admin dari import kecuali oleh Super Admin, dan pasang ambang konfirmasi saat penonaktifan massal.

#### SEC-05 · Unauthenticated Document Download (TNA, Program, Memo) *(Ref: BUG-03)*
- **Letak Modul:** BE: `TnaApiController`, `ProgramApiController`, `MemoApiController` · FE: TNA (`TnaDetailPage.vue`), Program Kerja (`ProgramDetailPage.vue`), Memo (`MemoModule.vue`)
- **Kategori OWASP:** OWASP API2:2023 (Broken Authentication)
- **Penjelasan Non-Teknis:** Siapa pun tanpa login dapat mengunduh dokumen TNA, program, dan memo dengan menebak nomor ID.
- **Temuan & Dampak Teknis:** Ketiga route unduhan diletakkan di luar middleware `auth:sanctum`.
- **Cara Uji / Hasil Aktual (Ref: `SEC-03`..`SEC-05` di E2E):** Tanpa header `Authorization`, `GET /api/tna/{id}/attachment`, `/programs/{id}/document`, dan `/memos/{id}/document` ketiganya mengembalikan **HTTP 200** (isi PDF).
- **File & Baris:** [api.php](file:///c:/laragon/www/bws-lis/be/routes/api.php#L39-L42)
- **Rekomendasi Perbaikan:** Pindahkan ketiga route ke dalam `auth:sanctum` dan verifikasi izin akses, atau gunakan *Laravel Signed URL* berjangka pendek (mis. 5–15 menit).

#### SEC-06 · Dual-Control Maker-Checker Bypass *(Ref: BUG-04)*
- **Letak Modul:** BE: `TnaApiController`, `ProgramApiController`, `FiscalYearApiController`, `ClassApiController` · FE: TNA, Tahun Anggaran, Program Kerja, Kelas
- **Kategori OWASP:** OWASP API5:2023 (Broken Function Level Authorization)
- **Penjelasan Non-Teknis:** Karyawan biasa dapat menghapus TNA/program, membuat tahun anggaran, dan menyetujui kelas buatan Maker.
- **Temuan & Dampak Teknis:** Pengecekan hanya menolak jika `maker_id === user->id`, tanpa memeriksa apakah pengguna adalah Checker berwenang.
- **Cara Uji / Hasil Aktual (Ref: E2E):** Sebagai Employee, `POST /api/tna/{id}/status`, `DELETE /api/tna/{id}`, `DELETE /api/programs/{id}`, `POST /api/fiscal-years`, dan `POST /api/classes/{id}/approve` seluruhnya menghasilkan **HTTP 200/201**.
- **File & Baris:** `be/app/Http/Controllers/Api/ClassApiController.php#L708-L735`, [api.php](file:///c:/laragon/www/bws-lis/be/routes/api.php#L84-L137)
- **Rekomendasi Perbaikan:** Wajibkan verifikasi permission Checker/Admin eksplisit (`class/checker_approve`, `tna/approve`, `program/delete`, dsb.) di setiap mutasi.

#### SEC-07 · Fail-Open Financial Transaction Approval *(Ref: BUG-05)*
- **Letak Modul:** BE: `OperationApiController::processTransactionApproval` · FE: Menu Transaksi / Reimbursement (`TransactionModule.vue`, `TransactionDetailPage.vue`)
- **Kategori OWASP:** OWASP API5 / CWE-636 (Not Failing Securely / Failing Open)
- **Penjelasan Non-Teknis:** Ketika alur persetujuan belum terisi, karyawan biasa dapat langsung menyetujui transaksi keuangan menjadi *APPROVED*.
- **Temuan & Dampak Teknis:** Pada kondisi `$currentStep === null` (mis. setelah `db:seed` default), ekspresi `if (! $isSuperAdmin && $currentStep && $currentStep->role_name !== $userRole)` bernilai `false`, sehingga approval lolos.
- **Cara Uji / Hasil Aktual (Ref: `TRX-N04` di E2E):** Saat `approval_flow_steps` kosong, Employee mengirim `workflow-action` (`APPROVE`) → **HTTP 200**, status menjadi `APPROVED`.
- **File & Baris:** [OperationApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/OperationApiController.php#L1185-L1195)
- **Rekomendasi Perbaikan:** Ubah menjadi *fail-closed*: jika `! $currentStep` (atau `$flowSteps->isEmpty()`), tolak dengan `HTTP 422`/`403` dan catat di audit log.

---

### 3.2 Temuan HIGH (5 Temuan)

#### SEC-08 · Broken Object Level Authorization / Cross-User IDOR *(BARU)*
- **Letak Modul:** BE: `OperationApiController` (`showTransaction`, `downloadReceipt`, `downloadTaskFile`), `ClassApiController` (`downloadAttachment`) · FE: Transaksi (`TransactionDetailPage.vue`), Tugas Peserta, Detail Kelas (`ClassDetailPage.vue`)
- **Kategori OWASP:** OWASP API1:2023 (Broken Object Level Authorization / IDOR)
- **Penjelasan Non-Teknis:** Karyawan B dapat melihat rincian klaim keuangan, mengunduh kwitansi, mengunduh berkas tugas milik Karyawan A, serta mengunduh lampiran kelas yang tidak ia ikuti.
- **Temuan & Dampak Teknis:** Keempat endpoint tersebut hanya berada di balik `auth:sanctum` tanpa verifikasi kepemilikan objek (`maker_id`, `user_id`, enrollment kelas, atau hak akses admin/approver).
- **Cara Uji / Hasil Aktual:**
  - `SEC-IDOR-01` — `GET /api/transactions/{id}` (milik `empA` diakses `empB`) → **HTTP 200**, membocorkan `description: "Private employee A claim"` & `amount: "750000.00"`.
  - `SEC-IDOR-02` — `GET /api/transactions/{id}/receipt` (milik `empA` diakses `empB`) → **HTTP 200** (`attachment; filename=kwitansi_alpha.pdf`).
  - `SEC-IDOR-03` — `GET /api/tasks/{id}/file` (milik `empA` diakses `empB`) → **HTTP 200** (`attachment; filename=tugas_alpha.pdf`).
  - `SEC-IDOR-04` — `GET /api/classes/attachment/download?path=attachments/classes/docs/secret_doc.pdf` (`empB` bukan peserta) → **HTTP 200** (`attachment; filename=secret_doc.pdf`).
- **File & Baris:** [OperationApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/OperationApiController.php#L420-L460), [OperationApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/OperationApiController.php#L1412-L1427), [ClassApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/ClassApiController.php#L677-L703)
- **Rekomendasi Perbaikan:** Buat Laravel Policy untuk `FinancialTransaction`, `TrainingTask`, dan `TrainingClass` agar hanya pemilik data, peserta terdaftar (untuk materi kelas), approver/fasilitator terkait, atau admin berizin yang boleh membaca/mengunduh file (selain itu kembalikan `403`).

#### SEC-09 · Penyimpanan Seluruh Dokumen Sensitif di Disk `public` *(BARU)*
- **Letak Modul:** BE: `ClassApiController`, `DashboardApiController`, `MemoApiController`, `OperationApiController`, `ProgramApiController`, `TnaApiController`, `TnaBudgetTransferApiController` · Config: `be/config/filesystems.php`
- **Kategori OWASP:** OWASP A05:2021 (Security Misconfiguration) / CWE-552
- **Penjelasan Non-Teknis:** Dokumen rahasia (kwitansi, memo, TNA, tugas, surat izin, program) seluruhnya diletakkan di area penyimpanan publik server, bukan brankas privat.
- **Temuan & Dampak Teknis:** Lebih dari 20 titik `->store(..., 'public')` dan `->storeAs(..., 'public')` menyimpan dokumen ke `storage/app/public`, yang dikonfigurasikan oleh `be/config/filesystems.php` untuk di-symlink ke `public/storage`. (Pada folder Windows dev ini `be/public/storage` terdeteksi bukan symlink aktif, namun saat `php artisan storage:link` dijalankan di server produksi, seluruh file sensitif dapat diunduh langsung lewat URL statis tanpa autentikasi dan tanpa audit log).
- **File & Baris:** [filesystems.php](file:///c:/laragon/www/bws-lis/be/config/filesystems.php#L40-L79), serta pemanggilan `Storage::disk('public')` di 7 controller API.
- **Rekomendasi Perbaikan:** Ubah seluruh penyimpanan dokumen internal ke disk privat (`local` / `storage/app/private`) atau S3/Object Storage privat, dan layani seluruh unduhan hanya melalui controller terotorisasi yang mencatat `AuditLog`.

#### SEC-10 · Token Sanctum Tanpa Kedaluwarsa & Disimpan di `localStorage` *(BARU)*
- **Letak Modul:** BE: `be/config/sanctum.php` · FE: `fe/src/stores/auth.js`, `fe/src/api/client.js`
- **Kategori OWASP:** OWASP API2:2023 (Broken Authentication) / CWE-613 (Insufficient Session Expiration)
- **Penjelasan Non-Teknis:** Sesi login pengguna tidak pernah habis secara otomatis dan disimpan di penyimpanan permanen browser bila opsi *Remember Me* aktif.
- **Temuan & Dampak Teknis:** `config('sanctum.expiration')` bernilai `null`, sehingga `personal_access_tokens.expires_at` selalu `null` setelah login. Token bearer juga disimpan pada `localStorage` (`bws_fe_token`), yang dapat dibaca oleh skrip apa pun jika kelak terjadi XSS atau akses fisik ke browser.
- **Cara Uji / Hasil Aktual (`SEC-TOK-01`):** Login via `POST /api/auth/login` → **HTTP 200**, `config_expiration = null`, `token_expires_at = null`.
- **File & Baris:** [sanctum.php](file:///c:/laragon/www/bws-lis/be/config/sanctum.php#L51), [auth.js](file:///c:/laragon/www/bws-lis/fe/src/stores/auth.js#L50-L52)
- **Rekomendasi Perbaikan:** Tetapkan `'expiration'` sesuai standar perbankan (mis. `60`–`480` menit) dan tambahkan mekanisme *idle timeout* di frontend. Pertimbangkan migrasi ke Sanctum SPA *cookie-based* (`HttpOnly`, `Secure`, `SameSite=Lax/Strict`) agar token tidak dapat diakses JavaScript.

#### SEC-11 · Kerentanan Dependensi Pihak Ketiga (Supply Chain) *(BARU)*
- **Letak Modul:** BE: `be/composer.lock` · FE: `fe/package.json` (`xlsx`, `axios`)
- **Kategori OWASP:** OWASP A06:2021 (Vulnerable and Outdated Components)
- **Penjelasan Non-Teknis:** Sejumlah pustaka pendukung aplikasi di sisi server maupun browser memiliki catatan celah keamanan publik yang perlu diperbarui.
- **Temuan & Dampak Teknis:** `composer audit` menemukan **71 advisory** di **13 paket** (10 High, 49 Medium, 12 Low), dan `npm audit --omit=dev` menemukan **2 advisory** termasuk **`xlsx` (High)** dengan status *No fix available* di npm registry publik. Detail lengkap tercantum pada **Bagian 4**.
- **File & Baris:** [package.json](file:///c:/laragon/www/bws-lis/fe/package.json#L12-L19), `be/composer.lock`
- **Rekomendasi Perbaikan:** Jalankan `composer update` terjadwal ke versi patch yang aman (di lingkungan staging + jalankan ulang seluruh test suite), jalankan `npm audit fix` untuk `axios`, dan rencanakan penggantian paket npm `xlsx@0.18.5` ke `exceljs` atau tarball resmi SheetJS terbaru (`>=0.20.x`).

#### SEC-12 · Kebocoran Data Karyawan (PII) Publik via `GET /api/demo-users` *(Ref: BUG-06)*
- **Letak Modul:** BE: `AuthApiController::demoUsers` (`be/routes/api.php`) · FE: Halaman Login (`fe/src/views/LoginView.vue`)
- **Kategori OWASP:** OWASP API3:2023 (Broken Object Property Level Authorization / Info Disclosure)
- **Penjelasan Non-Teknis:** Daftar akun lengkap (NIK, nama, email, peran, cabang) terbuka bebas di endpoint publik tanpa login.
- **Temuan & Dampak Teknis:** Route `GET /api/demo-users` berada di luar `auth:sanctum` dan tidak dibatasi environment lokal.
- **Cara Uji / Hasil Aktual:** Diakses tanpa token → **HTTP 200** (Ref: `SEC-01` E2E & `SEC-RATE-01` 10× berturut-turut **HTTP 200**).
- **File & Baris:** [api.php](file:///c:/laragon/www/bws-lis/be/routes/api.php#L36)
- **Rekomendasi Perbaikan:** Nonaktifkan di production (`abort_unless(app()->environment('local', 'testing'), 404)`).

---

### 3.3 Temuan MEDIUM (5 Temuan)

#### SEC-13 · Kebijakan Password Lemah & Default Password Terprediksi *(BARU)*
- **Letak Modul:** BE: `UserRbacApiController` (`storeUser`, `updateUser`, `storeKaryawan`, `updateKaryawan`, `syncLinkedUserFromKaryawan`) · FE: Menu User & RBAC (`UserRbacModule.vue`)
- **Kategori OWASP:** OWASP API2:2023 / CWE-521 (Weak Password Requirements)
- **Penjelasan Non-Teknis:** Sistem menerima kata sandi sangat lemah seperti `123456` dan otomatis menggunakan `password123` untuk akun baru hasil sinkronisasi karyawan.
- **Temuan & Dampak Teknis:** Validasi memakai `'password' => 'required|string|min:6'` (atau `nullable|string|min:6`) tanpa kompleksitas (`Password::min(12)->mixedCase()->numbers()->symbols()`), dan fallback hardcoded `Hash::make($validated['password'] ?? 'password123')`.
- **Cara Uji / Hasil Aktual (`SEC-PWD-01`):** Admin mengirim `POST /api/users` dengan `password: "123456"` → **HTTP 201** (diterima).
- **File & Baris:** [UserRbacApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/UserRbacApiController.php#L211), [UserRbacApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/UserRbacApiController.php#L720), [UserRbacApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/UserRbacApiController.php#L793), [UserRbacApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/UserRbacApiController.php#L881)
- **Rekomendasi Perbaikan:** Terapkan `Illuminate\Validation\Rules\Password` (minimal 10–12 karakter dengan kombinasi huruf besar/kecil, angka, simbol, dan `uncompromised()` bila memungkinkan). Ganti default `password123` dengan kata sandi acak kuat (`Str::random(24)`) + alur *first-login reset*.

#### SEC-14 · Tidak Ada Header `Content-Security-Policy` (CSP) & Header Usang *(BARU)*
- **Letak Modul:** BE: `SecurityHeadersMiddleware`
- **Kategori OWASP:** OWASP A05:2021 (Security Misconfiguration)
- **Penjelasan Non-Teknis:** Aplikasi sudah memasang beberapa pelindung browser dasar, namun belum menambahkan kebijakan pembatasan sumber skrip (*CSP*) dan masih memakai header lama yang sudah ditinggalkan browser modern.
- **Temuan & Dampak Teknis:** Respons API terautentikasi mengembalikan `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Permissions-Policy`, `Cache-Control: no-store`, dan `X-XSS-Protection: 1; mode=block` (deprecated), namun **`Content-Security-Policy` bernilai `null`**.
- **Cara Uji / Hasil Aktual (`SEC-HDR-01`):** `GET /api/auth/me` terautentikasi → `content_security_policy: null`, `x_xss_protection: "1; mode=block"`. (`hsts: null` di environment HTTP lokal/testing adalah wajar sesuai kondisi `isSecure() || production`).
- **File & Baris:** [SecurityHeadersMiddleware.php](file:///c:/laragon/www/bws-lis/be/app/Http/Middleware/SecurityHeadersMiddleware.php#L15-L46)
- **Rekomendasi Perbaikan:** Tambahkan header `Content-Security-Policy` (mulai dari mode `Content-Security-Policy-Report-Only` untuk pengujian FE, lalu terapkan *enforce*) dan ganti/hapus `X-XSS-Protection` menjadi `0` atau dihilangkan sesuai rekomendasi OWASP modern.

#### SEC-15 · Potensi CSV Formula Injection pada Export Audit Trail *(BARU)*
- **Letak Modul:** BE: `DashboardApiController::exportAuditLogs` · FE: Menu Reporting / Audit Trail (`AuditTrailPanel.vue`)
- **Kategori OWASP:** CWE-1236 (Improper Neutralization of Formula Elements in a CSV File)
- **Penjelasan Non-Teknis:** Teks berisi rumus Excel pada nama pengguna atau data log audit tidak dinetralkan saat diekspor ke CSV, sehingga berpotensi dijalankan otomatis saat dibuka di Microsoft Excel.
- **Temuan & Dampak Teknis:** `fputcsv()` menulis `$log->user?->name`, `$log->action`, dll. secara langsung tanpa *prefix escaping* karakter awalan berbahaya (`=`, `+`, `-`, `@`, `\t`, `\r`).
- **Cara Uji / Hasil Aktual (`SEC-CSV-01`):** User dengan `name = '=SUM(1,1)'` menghasilkan entri audit log, lalu `GET /api/audit/export` → **HTTP 200**, `contains_unescaped_formula: true`, `contains_escaped_formula: false`.
- **File & Baris:** [DashboardApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/DashboardApiController.php#L1166-L1208)
- **Rekomendasi Perbaikan:** Buat helper sanitasi sel CSV yang menambahkan awalan petik tunggal (`'`) pada nilai string yang diawali `=`, `+`, `-`, `@`, tab (`\t`), atau carriage return (`\r`) sebelum dikirim ke `fputcsv()`.

#### SEC-16 · Rate Limiting Tidak Merata & Key Login Berbasis IP Saja *(BARU)*
- **Letak Modul:** BE: `AuthApiController::login` & `be/routes/api.php`
- **Kategori OWASP:** OWASP API4:2023 (Unrestricted Resource Consumption)
- **Penjelasan Non-Teknis:** Perlindungan terhadap permintaan berulang hanya ada di halaman login dan hanya menghitung alamat IP jaringan; ratusan endpoint lain tidak memiliki batas kecepatan permintaan.
- **Temuan & Dampak Teknis:** Key throttle login adalah `'api-login-attempt:'.$request->ip()` (5× gagal / 180 detik). Pendekatan IP-saja rentan terhadap *shared NAT lockout* (satu kantor ikut terkunci) dan dapat dilewati dari botnet multi-IP. Selain itu, tidak ditemukan middleware `throttle:` di `be/routes/api.php`.
- **Cara Uji / Hasil Aktual (`SEC-RATE-01`):** 10× panggilan `GET /api/demo-users` berturut-turut → seluruhnya **HTTP 200**, `any_429: false`.
- **File & Baris:** [AuthApiController.php](file:///c:/laragon/www/bws-lis/be/app/Http/Controllers/Api/AuthApiController.php#L61-L82), [api.php](file:///c:/laragon/www/bws-lis/be/routes/api.php)
- **Rekomendasi Perbaikan:** Ubah key throttle login menjadi kombinasi `strtolower($loginInput).'|'.$request->ip()` (ditambah batas global IP yang lebih longgar). Pasang `RateLimiter` / middleware `throttle:api` secara merata pada seluruh route API dan lebih ketat pada endpoint ekspor/import/upload.

#### SEC-17 · Client-Side RBAC Fail-Open & Kredensial DB Hardcoded di `phpunit.xml` *(Ref: BUG-14 & BUG-15)*
- **Letak Modul:** FE: `fe/src/stores/auth.js` · BE / Infra: `be/phpunit.xml`
- **Kategori OWASP:** CWE-636 (Fail-Open) & CWE-798 (Hardcoded Credentials)
- **Penjelasan Non-Teknis:** Jika format izin pengguna tidak valid, tampilan antarmuka menganggap pengguna punya izin; selain itu file pengaturan pengujian menyimpan kredensial database secara tertulis.
- **Temuan & Dampak Teknis:** `hasPermission()` di `fe/src/stores/auth.js` mengembalikan `true` saat `user.value.access_keys` bukan array. Di `be/phpunit.xml#L24-L30`, koneksi PostgreSQL `bws_lis_db` dan password tertulis statis.
- **File & Baris:** [auth.js](file:///c:/laragon/www/bws-lis/fe/src/stores/auth.js#L29-L38), `be/phpunit.xml#L24-L30`
- **Rekomendasi Perbaikan:** Ubah fallback `hasPermission()` menjadi `return false;` dan pindahkan konfigurasi database testing ke `.env.testing` atau environment variable CI.

---

### 3.4 Temuan LOW (1 Temuan)

#### SEC-18 · Konfigurasi CORS Wildcard Tanpa Pemisahan Environment *(Ref: BUG-20)*
- **Letak Modul:** BE / Config: `be/config/cors.php`
- **Kategori OWASP:** OWASP A05:2021 (Security Misconfiguration)
- **Penjelasan Non-Teknis:** Aturan domain yang diizinkan berkomunikasi dengan API belum dipisahkan antara mode pengujian dan produksi.
- **Temuan & Dampak Teknis:** `allowed_methods: ['*']`, `allowed_headers: ['*']`, `supports_credentials: true`, serta `allowed_origins_patterns` mengizinkan `localhost`, `*.test`, dan `*.dr-apps.id` tanpa pengecekan `APP_ENV`.
- **File & Baris:** [cors.php](file:///c:/laragon/www/bws-lis/be/config/cors.php#L20-L45)
- **Rekomendasi Perbaikan:** Ambil `allowed_origins` dari `.env`, batasi metode HTTP & header secara eksplisit, dan nonaktifkan regex `localhost`/`.test` pada `APP_ENV=production`.

---

## 4. Ringkasan Audit Dependensi (Composer & npm)

### 4.1 Backend — `composer audit` (71 Advisory · 13 Paket)

| Paket | Jumlah Advisory | Severity Tertinggi | Catatan Utama |
| :--- | :---: | :---: | :--- |
| `laravel/framework` | 25 | **High** | `CVE-2026-142610` (Validasi numerik berpotensi menghabiskan resource / DoS) |
| `symfony/http-foundation` | 8 | **High** | `CVE-2026-149628`, `CVE-2026-151726` (TLS PdoSessionHandler), `CVE-2026-149603` (Multipart FileBag) |
| `symfony/http-kernel` | 7 | **High** | `CVE-2026-149617` (HttpCache ESI), `CVE-2026-133743` (Forwarded headers) |
| `guzzlehttp/guzzle` | 6 | **High** | Proxy request header digunakan sebagai HTTP proxy pada CLI server |
| `symfony/mime` | 5 | **High** | `CVE-2026-149606`, `CVE-2026-149604`, `CVE-2026-149605` (ReDoS/exhaustion pada header email) |
| `symfony/routing` | 5 | Medium | Termasuk `CVE-2026-133754` (Host placeholder UrlGenerator) |
| `league/commonmark` | 4 | Medium | — |
| `symfony/mailer` | 4 | Medium | — |
| `nesbot/carbon` | 2 | Medium/Low | — |
| `vlucas/phpdotenv` | 2 | Low | CPU exhaustion pada multiline / nested reference |
| `symfony/error-handler` | 1 | Medium/Low | — |
| `laravel/mcp` | 1 | Medium/Low | — |
| `laravel/pint` | 1 | Low | Dev dependency |

**Total per Severity:** **High: 10** · **Medium: 49** · **Low: 12**.  
*(Catatan tambahan: `composer` lokal juga mengeluarkan peringatan versi Composer sudah usang — disarankan menjalankan `composer self-update` di workstation/CI sebelum update paket).*

### 4.2 Frontend — `npm audit --omit=dev` (2 Advisory)

| Paket | Severity | Advisory | Status Fix |
| :--- | :---: | :--- | :--- |
| `xlsx` (`^0.18.5`) | **High** | Prototype Pollution (`GHSA-4r6h-8v6p-xvw6`) & ReDoS (`GHSA-5pgg-2g8v-p4x9`) | **Tidak ada fix di npm publik** — migrasi ke `exceljs` atau tarball resmi SheetJS `>=0.20.x` |
| `axios` (`^1.21.1`) | Moderate | `allowAbsoluteUrls` bypass (`GHSA-26pv-57r2-4g6r`) | Tersedia via `npm audit fix` |

---

## 5. Hasil Uji Keamanan Otomatis & Kontrol yang Terkonfirmasi Aman

### 5.1 Tabel Hasil Automated Security Probe Baru (`SecurityAuditProbeTest` — Scratch SQLite)

| Test ID | Kategori | Skenario Uji | Ekspektasi | Aktual | Status |
| :--- | :--- | :--- | :---: | :--- | :---: |
| `SEC-UPL-01` | File Upload | Employee upload `probe.php` & `probe.html` ke `/api/classes/upload-attachment` | `422` / `403` | `200` (keduanya tersimpan) | **FAIL (SEC-01)** |
| `SEC-IDOR-01` | IDOR | `empB` baca `GET /api/transactions/{id}` milik `empA` | `403` | `200` (nominal & deskripsi bocor) | **FAIL (SEC-08)** |
| `SEC-IDOR-02` | IDOR | `empB` unduh `GET /api/transactions/{id}/receipt` milik `empA` | `403` | `200` (`kwitansi_alpha.pdf`) | **FAIL (SEC-08)** |
| `SEC-IDOR-03` | IDOR | `empB` unduh `GET /api/tasks/{id}/file` milik `empA` | `403` | `200` (`tugas_alpha.pdf`) | **FAIL (SEC-08)** |
| `SEC-IDOR-04` | IDOR | `empB` (bukan peserta) unduh `/api/classes/attachment/download` | `403` | `200` (`secret_doc.pdf`) | **FAIL (SEC-08)** |
| `SEC-TOK-01` | Session/Token | Cek `config('sanctum.expiration')` & `expires_at` token login | `> 0` / terisi | `null` / `null` (abadi) | **FAIL (SEC-10)** |
| `SEC-PWD-01` | Auth Policy | `POST /api/users` dengan password `'123456'` | `422` | `201` (diterima) | **FAIL (SEC-13)** |
| `SEC-HDR-01` | Headers | Cek header `GET /api/auth/me` (CSP, X-Frame, nosniff, Cache-Control) | Ada CSP | `Content-Security-Policy: null`, `X-XSS-Protection: 1; mode=block` | **WARN (SEC-14)** |
| `SEC-CSV-01` | Injection | User bernama `=SUM(1,1)` lalu `GET /api/audit/export` | Diescape `'` | `=SUM(1,1)` tidak diescape | **FAIL (SEC-15)** |
| `SEC-RATE-01` | Rate Limit | 10× panggilan `GET /api/demo-users` berturut-turut | `429` | 10× `200` (`any_429: false`) | **FAIL (SEC-16)** |
| `SEC-SQL-01` | SQL Injection | Payload `' OR '1'='1` di `?search=` users & `class_code` join | Aman (`200`/`404`) | `200` & `404` (tanpa SQL error) | **PASS** |

### 5.2 Kontrol Keamanan yang Sudah Baik (Terkonfirmasi AMAN)
- **SQL Injection Resilience:** Seluruh 39 pemakaian `whereRaw`/`selectRaw`/`DB::raw` di `be/app/` yang diaudit menggunakan *parameter binding* atau nama kolom internal yang dikendalikan server (tidak ada interpolasi input pengguna langsung). Uji payload `' OR '1'='1` pada `SEC-SQL-01` ditangani aman.
- **Zero DOM XSS Sinks di Frontend:** Pemindaian seluruh `fe/src/**/*.{vue,js,ts}` menemukan **0** penggunaan `v-html`, `innerHTML`, `outerHTML`, `document.write`, maupun `eval()`.
- **Proteksi Path Traversal (Ref E2E):** `?path=../../.env` dan `?path=attachments/classes/../../.env` pada `downloadAttachment` keduanya ditolak (`422`).
- **Proteksi Upload Tugas Learner (Ref E2E):** Upload `shell.php` pada `POST /api/enrollments/{id}/submit-task` ditolak (`422`).
- **Proteksi IDOR Learner Portal (Ref E2E):** `empB` ditolak (`403`) saat mengakses endpoint aksi `submit-task`, `leave-confirmation`, `evaluation`, `commitment`, serta `update`/`delete` reimbursement milik `empA`.
- **Login & Token Revocation (Ref E2E):** Brute-force login percobaan ke-6 diblokir (`429`), akun non-aktif ditolak (`403`), pembatasan `target_app` bekerja (`403`), dan token Sanctum langsung tidak valid setelah logout (`401`).
- **Core Security Headers:** `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, dan `Cache-Control: no-store` untuk pengguna terautentikasi sudah aktif di `SecurityHeadersMiddleware`.
- **Kebersihan Webroot:** Tidak ditemukan skrip PHP sisa/debug di `be/public` selain `index.php`, maupun di `be/storage/app`.

---

## 6. Peta Jalan Perbaikan (Remediation Roadmap)

| Fase | Prioritas | Tindakan Utama | Target Temuan |
| :--- | :--- | :--- | :--- |
| **Fase 1** | **Bloker Rilis (Segera)** | 1. Whitelist MIME/ekstensi pada `uploadAttachment` & blokir ekstensi eksekutabel/HTML/SVG.<br>2. Nonaktifkan/guard `switch-role` dan `demo-users` di luar local/testing.<br>3. Terapkan middleware/policy RBAC ketat di seluruh route admin, mutasi, dan 5 endpoint import.<br>4. Ubah default `disable_missing` di `importKaryawan` menjadi `false`.<br>5. Pindahkan 3 route download publik ke dalam `auth:sanctum` (+ Signed URL bila perlu).<br>6. Ubah `processTransactionApproval` menjadi *fail-closed* saat `approval_flow_steps` kosong. | `SEC-01` s/d `SEC-07`, `SEC-12` |
| **Fase 2** | **Tinggi (Sebelum Go-Live)** | 1. Tambahkan Policy kepemilikan data (IDOR protection) pada transaksi, kwitansi, tugas, dan lampiran kelas.<br>2. Pindahkan seluruh upload dokumen sensitif dari disk `public` ke disk privat (`local`/S3 privat).<br>3. Set `sanctum.expiration` + *idle timeout* dan evaluasi migrasi ke `HttpOnly` cookie.<br>4. Update dependensi `composer update` & `npm audit fix`, serta rencanakan migrasi dari `xlsx@0.18.5`. | `SEC-08` s/d `SEC-11` |
| **Fase 3** | **Penguatan & Kepatuhan** | 1. Perkuat kebijakan password (`Password::min(12)`) & hilangkan `password123`.<br>2. Terapkan header `Content-Security-Policy` & bersihkan `X-XSS-Protection`.<br>3. Escape formula Excel di `exportAuditLogs`.<br>4. Perbaiki key rate limiter login (`email+ip`) & pasang `throttle:api` merata.<br>5. Ubah fallback `hasPermission()` FE ke `false`, rapikan `phpunit.xml`, dan pisahkan `cors.php` per environment. | `SEC-13` s/d `SEC-18` |
