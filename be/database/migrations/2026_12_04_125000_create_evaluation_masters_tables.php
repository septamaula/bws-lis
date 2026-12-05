<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('evaluation_categories')) {
            Schema::create('evaluation_categories', function (Blueprint $table) {
                $table->id();
                $table->string('code', 40)->unique();
                $table->string('name_en', 120);
                $table->string('name_id', 120);
                $table->string('color_tone', 30)->default('blue');
                $table->integer('sort_order')->default(1);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('evaluation_questions')) {
            Schema::create('evaluation_questions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('evaluation_category_id')
                    ->constrained('evaluation_categories')
                    ->cascadeOnDelete();
                $table->string('code', 40)->unique();
                $table->text('question_en');
                $table->text('question_id');
                $table->integer('sort_order')->default(1);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (DB::table('evaluation_categories')->count() === 0) {
            $now = now();
            $materiId = DB::table('evaluation_categories')->insertGetId([
                'code' => 'MATERI',
                'name_en' => 'Material',
                'name_id' => 'Materi',
                'color_tone' => 'blue',
                'sort_order' => 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $pengajarId = DB::table('evaluation_categories')->insertGetId([
                'code' => 'PENGAJAR',
                'name_en' => 'Trainer',
                'name_id' => 'Pengajar',
                'color_tone' => 'amber',
                'sort_order' => 2,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $panitiaId = DB::table('evaluation_categories')->insertGetId([
                'code' => 'KEPANITIAAN',
                'name_en' => 'Committee',
                'name_id' => 'Kepanitiaan',
                'color_tone' => 'purple',
                'sort_order' => 3,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('evaluation_questions')->insert([
                [
                    'evaluation_category_id' => $materiId,
                    'code' => 'M1',
                    'question_en' => 'Provides benefits in expanding knowledge and insight',
                    'question_id' => 'Memberikan manfaat dalam meningkatkan wawasan pengetahuan',
                    'sort_order' => 1,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'evaluation_category_id' => $materiId,
                    'code' => 'M2',
                    'question_en' => 'Provides practical value in supporting daily work performance',
                    'question_id' => 'Memberikan manfaat dalam menunjang kinerja pekerjaan',
                    'sort_order' => 2,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'evaluation_category_id' => $materiId,
                    'code' => 'M3',
                    'question_en' => 'Module presentation and layout are clear and easy to understand',
                    'question_id' => 'Tampilan presentasi modul dapat dimengerti dengan jelas',
                    'sort_order' => 3,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'evaluation_category_id' => $pengajarId,
                    'code' => 'P1',
                    'question_en' => 'Ability to explain training material in clear and understandable language',
                    'question_id' => 'Kemampuan menjelaskan materi dengan bahasa yang mudah dipahami',
                    'sort_order' => 4,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'evaluation_category_id' => $pengajarId,
                    'code' => 'P2',
                    'question_en' => 'Mastery of the subject matter delivered during the session',
                    'question_id' => 'Menguasai isi materi yang dibawakan selama sesi pelatihan',
                    'sort_order' => 5,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'evaluation_category_id' => $pengajarId,
                    'code' => 'P3',
                    'question_en' => 'Ability to create an effective learning environment in terms of method and pacing',
                    'question_id' => 'Kemampuan menciptakan suasana belajar yang efektif baik dari sisi metode dan waktu',
                    'sort_order' => 6,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'evaluation_category_id' => $panitiaId,
                    'code' => 'KP1',
                    'question_en' => 'Organizing committee support for smooth training delivery',
                    'question_id' => 'Dukungan panitia terhadap kelancaran proses pelatihan',
                    'sort_order' => 7,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'evaluation_category_id' => $panitiaId,
                    'code' => 'KP2',
                    'question_en' => 'Organizing committee responsiveness in fulfilling participant training needs',
                    'question_id' => 'Dukungan panitia terhadap pemenuhan kebutuhan peserta pelatihan',
                    'sort_order' => 8,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'evaluation_category_id' => $panitiaId,
                    'code' => 'KP3',
                    'question_en' => 'Organizing committee professionalism and etiquette when interacting with participants',
                    'question_id' => 'Etika panitia dalam berinteraksi dengan peserta pelatihan',
                    'sort_order' => 9,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('evaluation_questions');
        Schema::dropIfExists('evaluation_categories');
    }
};
