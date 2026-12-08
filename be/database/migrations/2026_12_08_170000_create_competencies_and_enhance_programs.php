<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('competencies')) {
            Schema::create('competencies', function (Blueprint $table) {
                $table->id();
                $table->string('code', 50)->unique();
                $table->string('name', 180);
                $table->unsignedTinyInteger('level')->default(1);
                $table->string('level_label', 80)->default('Level 1 - Dasar');
                $table->string('cluster', 120)->nullable();
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->softDeletes();
            });

            $now = now();
            DB::table('competencies')->insert([
                [
                    'code' => 'KMP-IT-001',
                    'name' => 'Keamanan Siber & Perlindungan Data Perbankan',
                    'level' => 2,
                    'level_label' => 'Level 2 - Menengah',
                    'cluster' => 'Teknologi Informasi',
                    'description' => 'Pemahaman pengendalian akses, pencegahan phishing, dan keamanan transaksi core banking.',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'KMP-IT-002',
                    'name' => 'Arsitektur Cloud & Modernisasi Infrastruktur TI',
                    'level' => 3,
                    'level_label' => 'Level 3 - Lanjutan',
                    'cluster' => 'Teknologi Informasi',
                    'description' => 'Perancangan kontainerisasi, high availability, dan disaster recovery perbankan.',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'KMP-RSK-001',
                    'name' => 'Manajemen Risiko Perbankan & Kepatuhan',
                    'level' => 3,
                    'level_label' => 'Level 3 - Lanjutan',
                    'cluster' => 'Risiko & Kepatuhan',
                    'description' => 'Identifikasi, pengukuran, pemantauan, dan pengendalian risiko operasional serta kredit.',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'KMP-OPS-001',
                    'name' => 'Layanan Prima & Operasional Cabang (Frontliner)',
                    'level' => 1,
                    'level_label' => 'Level 1 - Dasar',
                    'cluster' => 'Operasional & Layanan',
                    'description' => 'Standar pelayanan nasabah, verifikasi transaksi kas, dan sistem pembayaran.',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'KMP-CRD-001',
                    'name' => 'Analisa Kredit Komersial & Mitigasi NPL',
                    'level' => 3,
                    'level_label' => 'Level 3 - Lanjutan',
                    'cluster' => 'Kredit & Pembiayaan',
                    'description' => 'Evaluasi kelayakan usaha, struktur pembiayaan, dan pemantauan kolektibilitas kredit.',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'KMP-LDR-001',
                    'name' => 'Kepemimpinan Strategis & Pengambilan Keputusan Eksekutif',
                    'level' => 4,
                    'level_label' => 'Level 4 - Ahli',
                    'cluster' => 'Kepemimpinan',
                    'description' => 'Pengelolaan kinerja unit, coaching tim, dan eksekusi strategi bisnis cabang/divisi.',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }

        Schema::table('training_programs', function (Blueprint $table) {
            if (! Schema::hasColumn('training_programs', 'target_positions')) {
                $table->json('target_positions')->nullable()->after('target_audience');
            }
            if (! Schema::hasColumn('training_programs', 'competencies')) {
                $table->json('competencies')->nullable()->after('materials');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('training_programs', function (Blueprint $table) {
            if (Schema::hasColumn('training_programs', 'competencies')) {
                $table->dropColumn('competencies');
            }
            if (Schema::hasColumn('training_programs', 'target_positions')) {
                $table->dropColumn('target_positions');
            }
        });

        Schema::dropIfExists('competencies');
    }
};
