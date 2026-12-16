<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('class_sessions', 'material_code')) {
                $table->string('material_code', 50)->nullable()->after('training_material_id');
            }
            if (! Schema::hasColumn('class_sessions', 'duration_hours')) {
                $table->decimal('duration_hours', 5, 2)->nullable()->default(2)->after('end_time');
            }
            if (! Schema::hasColumn('class_sessions', 'material_file_name')) {
                $table->string('material_file_name', 255)->nullable()->after('location_or_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('class_sessions', function (Blueprint $table) {
            foreach (['material_file_name', 'duration_hours', 'material_code'] as $col) {
                if (Schema::hasColumn('class_sessions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
