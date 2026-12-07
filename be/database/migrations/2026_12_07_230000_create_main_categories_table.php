<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('main_categories')) {
            Schema::create('main_categories', function (Blueprint $table) {
                $table->id();
                $table->string('code', 50)->unique();
                $table->string('name', 100)->unique();
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (Schema::hasTable('categories') && ! Schema::hasColumn('categories', 'main_category_id')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->foreignId('main_category_id')
                    ->nullable()
                    ->after('code')
                    ->constrained('main_categories')
                    ->nullOnDelete();
            });
        }

        // Seed initial Main Categories & link existing Categories
        $now = now();
        $initialMains = [
            ['code' => 'MAIN-IT', 'name' => 'IT', 'description' => 'Teknologi Informasi, Infrastruktur, Digital Banking & Keamanan Siber', 'sort_order' => 1],
            ['code' => 'MAIN-OPS', 'name' => 'Operasional', 'description' => 'Layanan Frontliner, Sistem Pembayaran & Operasional Perbankan', 'sort_order' => 2],
            ['code' => 'MAIN-CRD', 'name' => 'Kredit', 'description' => 'Analisa Pembiayaan, Kredit Komersial & Mitigasi Risiko Kredit', 'sort_order' => 3],
            ['code' => 'MAIN-RSK', 'name' => 'Risiko & Kepatuhan', 'description' => 'Manajemen Risiko, Audit Internal, APU-PPT & Kepatuhan Regulasi', 'sort_order' => 4],
            ['code' => 'MAIN-LDR', 'name' => 'Kepemimpinan', 'description' => 'Kepemimpinan, Manajerial, Coaching & Budaya Kerja BWS', 'sort_order' => 5],
        ];

        foreach ($initialMains as $item) {
            $exists = DB::table('main_categories')->where('name', $item['name'])->first();
            if (! $exists) {
                DB::table('main_categories')->insert([
                    'code' => $item['code'],
                    'name' => $item['name'],
                    'description' => $item['description'],
                    'is_active' => true,
                    'sort_order' => $item['sort_order'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // Also migrate any other distinct main_category values already on categories
        $distinctMains = DB::table('categories')
            ->whereNotNull('main_category')
            ->where('main_category', '!=', '')
            ->distinct()
            ->pluck('main_category');

        $nextOrder = 6;
        foreach ($distinctMains as $name) {
            $exists = DB::table('main_categories')->where('name', $name)->first();
            if (! $exists) {
                $slug = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name));
                $code = 'MAIN-'.substr($slug ?: 'CAT', 0, 12);
                while (DB::table('main_categories')->where('code', $code)->exists()) {
                    $code .= $nextOrder;
                }
                DB::table('main_categories')->insert([
                    'code' => $code,
                    'name' => $name,
                    'description' => null,
                    'is_active' => true,
                    'sort_order' => $nextOrder++,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // Link categories.main_category_id
        $allMains = DB::table('main_categories')->get()->keyBy('name');
        $cats = DB::table('categories')->get();
        foreach ($cats as $c) {
            if (! $c->main_category_id && $c->main_category && $allMains->has($c->main_category)) {
                DB::table('categories')
                    ->where('id', $c->id)
                    ->update(['main_category_id' => $allMains->get($c->main_category)->id]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('categories') && Schema::hasColumn('categories', 'main_category_id')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->dropConstrainedForeignId('main_category_id');
            });
        }

        Schema::dropIfExists('main_categories');
    }
};
