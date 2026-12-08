<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('position_competencies')) {
            Schema::create('position_competencies', function (Blueprint $table) {
                $table->id();
                $table->string('jabatan', 120)->index();
                $table->foreignId('competency_id')->constrained('competencies')->cascadeOnDelete();
                $table->unsignedTinyInteger('required_level')->default(1);
                $table->boolean('is_mandatory')->default(true);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(['jabatan', 'competency_id'], 'pos_comp_jabatan_comp_unique');
            });
        }

        if (! Schema::hasTable('employee_competencies')) {
            Schema::create('employee_competencies', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('karyawan_id');
                $table->foreign('karyawan_id')->references('karyawan_id')->on('karyawan')->cascadeOnDelete();
                $table->foreignId('competency_id')->constrained('competencies')->cascadeOnDelete();
                $table->unsignedTinyInteger('current_level')->default(1);
                $table->string('source', 40)->default('MANUAL');
                $table->unsignedBigInteger('last_training_program_id')->nullable();
                $table->unsignedBigInteger('last_training_class_id')->nullable();
                $table->timestamp('achieved_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(['karyawan_id', 'competency_id'], 'emp_comp_karyawan_comp_unique');
            });
        }

        if (! Schema::hasTable('employee_competency_histories')) {
            Schema::create('employee_competency_histories', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('karyawan_id');
                $table->foreign('karyawan_id')->references('karyawan_id')->on('karyawan')->cascadeOnDelete();
                $table->foreignId('competency_id')->constrained('competencies')->cascadeOnDelete();
                $table->unsignedTinyInteger('previous_level')->nullable();
                $table->unsignedTinyInteger('new_level');
                $table->string('source', 40)->default('TRAINING');
                $table->unsignedBigInteger('training_program_id')->nullable();
                $table->unsignedBigInteger('training_class_id')->nullable();
                $table->unsignedBigInteger('class_enrollment_id')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->timestamp('recorded_at');
                $table->timestamps();

                $table->index(['karyawan_id', 'recorded_at'], 'emp_comp_hist_kar_rec_idx');
            });
        }

        // Seed initial Position Dictionary & sample Employee Competencies if empty
        if (DB::table('position_competencies')->count() === 0) {
            $compByCode = DB::table('competencies')->pluck('id', 'code');
            $now = now();

            $mappings = [
                ['DevOps & Cyber Security Engineer', 'KMP-IT-001', 3, true, 'Standar keamanan siber & anti-phishing core banking'],
                ['DevOps & Cyber Security Engineer', 'KMP-IT-002', 3, true, 'Arsitektur cloud & high availability perbankan'],
                ['DevOps & Cyber Security Engineer', 'KMP-RSK-001', 2, false, 'Kepatuhan risiko operasional teknologi informasi'],
                ['Credit Analyst Specialist', 'KMP-CRD-001', 3, true, 'Analisa kelayakan kredit & mitigasi NPL'],
                ['Credit Analyst Specialist', 'KMP-RSK-001', 3, true, 'Pengendalian risiko kredit dan kepatuhan'],
                ['Account Officer Commercial', 'KMP-CRD-001', 2, true, 'Struktur pembiayaan komersial & SME'],
                ['Account Officer Commercial', 'KMP-OPS-001', 2, true, 'Standar layanan nasabah pembiayaan'],
                ['Market & Liquidity Risk Officer', 'KMP-RSK-001', 3, true, 'Manajemen risiko pasar, likuiditas & regulasi'],
                ['AML & Anti-Fraud Analyst', 'KMP-RSK-001', 3, true, 'Kepatuhan APU-PPT & pengawasan anti-fraud'],
                ['AML & Anti-Fraud Analyst', 'KMP-IT-001', 2, true, 'Deteksi anomali & keamanan sistem perbankan'],
                ['Head of Customer Service', 'KMP-OPS-001', 3, true, 'Supervisi layanan prima cabang'],
                ['Head of Customer Service', 'KMP-LDR-001', 2, true, 'Kepemimpinan unit layanan cabang'],
                ['Senior Teller & Cash Vault', 'KMP-OPS-001', 2, true, 'Operasional transaksi kas & BI-FAST'],
                ['Senior Teller & Cash Vault', 'KMP-RSK-001', 2, true, 'Pengendalian fraud & kepatuhan kas cabang'],
                ['Branch Operations Supervisor', 'KMP-OPS-001', 3, true, 'Pengawasan operasional cabang harian'],
                ['Branch Operations Supervisor', 'KMP-RSK-001', 3, true, 'Kepatuhan risiko operasional cabang'],
                ['Branch Operations Supervisor', 'KMP-LDR-001', 3, false, 'Kepemimpinan supervisor operasional'],
                ['Dept Head', 'KMP-LDR-001', 4, true, 'Kepemimpinan strategis & pengambilan keputusan'],
                ['Dept Head', 'KMP-RSK-001', 3, true, 'Tata kelola risiko divisi'],
            ];

            $rows = [];
            foreach ($mappings as [$jabatan, $code, $reqLevel, $mandatory, $notes]) {
                if (isset($compByCode[$code])) {
                    $rows[] = [
                        'jabatan' => $jabatan,
                        'competency_id' => $compByCode[$code],
                        'required_level' => $reqLevel,
                        'is_mandatory' => $mandatory,
                        'notes' => $notes,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            if (! empty($rows)) {
                DB::table('position_competencies')->insert($rows);
            }
        }

        if (DB::table('employee_competencies')->count() === 0) {
            $compByCode = DB::table('competencies')->pluck('id', 'code');
            $karyawans = DB::table('karyawan')->whereNull('deleted_at')->get(['karyawan_id', 'jabatan']);
            $now = now();

            $empRows = [];
            $histRows = [];
            foreach ($karyawans as $k) {
                if ($k->jabatan === 'DevOps & Cyber Security Engineer' && isset($compByCode['KMP-IT-001'], $compByCode['KMP-IT-002'])) {
                    // Met IT-001 (3 >= 3), below level on IT-002 (2 < 3) -> shows mixed readiness & gap!
                    $empRows[] = [
                        'karyawan_id' => $k->karyawan_id,
                        'competency_id' => $compByCode['KMP-IT-001'],
                        'current_level' => 3,
                        'source' => 'ASSESSMENT',
                        'achieved_at' => $now,
                        'notes' => 'Hasil asesmen kompetensi keamanan siber.',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $empRows[] = [
                        'karyawan_id' => $k->karyawan_id,
                        'competency_id' => $compByCode['KMP-IT-002'],
                        'current_level' => 2,
                        'source' => 'ASSESSMENT',
                        'achieved_at' => $now,
                        'notes' => 'Perlu peningkatan ke Level 3 melalui program Cloud Architecture.',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                } elseif ($k->jabatan === 'Credit Analyst Specialist' && isset($compByCode['KMP-CRD-001'])) {
                    $empRows[] = [
                        'karyawan_id' => $k->karyawan_id,
                        'competency_id' => $compByCode['KMP-CRD-001'],
                        'current_level' => 3,
                        'source' => 'ASSESSMENT',
                        'achieved_at' => $now,
                        'notes' => 'Kompeten analisa kredit komersial.',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                } elseif ($k->jabatan === 'Senior Teller & Cash Vault' && isset($compByCode['KMP-OPS-001'])) {
                    $empRows[] = [
                        'karyawan_id' => $k->karyawan_id,
                        'competency_id' => $compByCode['KMP-OPS-001'],
                        'current_level' => 2,
                        'source' => 'ASSESSMENT',
                        'achieved_at' => $now,
                        'notes' => 'Lulus uji kompetensi frontliner.',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                } elseif ($k->jabatan === 'Dept Head' && isset($compByCode['KMP-LDR-001'], $compByCode['KMP-RSK-001'])) {
                    $empRows[] = [
                        'karyawan_id' => $k->karyawan_id,
                        'competency_id' => $compByCode['KMP-LDR-001'],
                        'current_level' => 4,
                        'source' => 'ASSESSMENT',
                        'achieved_at' => $now,
                        'notes' => 'Memenuhi standar eksekutif divisi.',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $empRows[] = [
                        'karyawan_id' => $k->karyawan_id,
                        'competency_id' => $compByCode['KMP-RSK-001'],
                        'current_level' => 3,
                        'source' => 'ASSESSMENT',
                        'achieved_at' => $now,
                        'notes' => 'Memenuhi sertifikasi tata kelola risiko.',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            if (! empty($empRows)) {
                DB::table('employee_competencies')->insert($empRows);
                foreach ($empRows as $r) {
                    $histRows[] = [
                        'karyawan_id' => $r['karyawan_id'],
                        'competency_id' => $r['competency_id'],
                        'previous_level' => null,
                        'new_level' => $r['current_level'],
                        'source' => $r['source'],
                        'notes' => $r['notes'],
                        'recorded_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                DB::table('employee_competency_histories')->insert($histRows);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_competency_histories');
        Schema::dropIfExists('employee_competencies');
        Schema::dropIfExists('position_competencies');
    }
};
