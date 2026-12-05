<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('training_materials', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 255);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('training_material_facilitator', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_material_id')->constrained('training_materials')->cascadeOnDelete();
            $table->foreignId('facilitator_id')->constrained('facilitators')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['training_material_id', 'facilitator_id'], 'tm_fac_unique');
        });

        if (! Schema::hasColumn('class_sessions', 'training_material_id')) {
            Schema::table('class_sessions', function (Blueprint $table) {
                $table->foreignId('training_material_id')
                    ->nullable()
                    ->after('training_class_id')
                    ->constrained('training_materials')
                    ->nullOnDelete();
            });
        }

        // Seed initial default materials
        $now = now();
        $defaults = [
            ['code' => 'MAT-001', 'name' => 'Pengenalan Regulasi & Tata Kelola Risiko Perbankan'],
            ['code' => 'MAT-002', 'name' => 'Kerangka Kerja Operasional & Pengendalian Internal'],
            ['code' => 'MAT-003', 'name' => 'Studi Kasus, Simulasi Praktik & Pemecahan Masalah'],
            ['code' => 'MAT-004', 'name' => 'Ujian Evaluasi Kompetensi & Rencana Aksi'],
        ];

        $firstFacilitatorId = DB::table('facilitators')->whereNull('deleted_at')->where('is_active', true)->value('id');

        foreach ($defaults as $item) {
            $id = DB::table('training_materials')->insertGetId([
                'code' => $item['code'],
                'name' => $item['name'],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($firstFacilitatorId) {
                DB::table('training_material_facilitator')->insert([
                    'training_material_id' => $id,
                    'facilitator_id' => $firstFacilitatorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('class_sessions', 'training_material_id')) {
            Schema::table('class_sessions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('training_material_id');
            });
        }

        Schema::dropIfExists('training_material_facilitator');
        Schema::dropIfExists('training_materials');
    }
};
