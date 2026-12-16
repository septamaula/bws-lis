<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employee_competencies')) {
            Schema::table('employee_competencies', function (Blueprint $table) {
                if (! Schema::hasColumn('employee_competencies', 'target_level')) {
                    $table->unsignedTinyInteger('target_level')->nullable()->after('current_level');
                }
                if (! Schema::hasColumn('employee_competencies', 'progress_weight')) {
                    $table->decimal('progress_weight', 5, 2)->default(100.00)->after('target_level');
                }
                if (! Schema::hasColumn('employee_competencies', 'is_cleared')) {
                    $table->boolean('is_cleared')->default(true)->after('progress_weight');
                }
            });

            // Backfill existing records cleanly as 100% cleared at their current_level
            DB::table('employee_competencies')
                ->whereNull('target_level')
                ->update([
                    'target_level' => DB::raw('current_level'),
                    'progress_weight' => 100.00,
                    'is_cleared' => true,
                ]);
        }

        if (Schema::hasTable('employee_competency_histories')) {
            Schema::table('employee_competency_histories', function (Blueprint $table) {
                if (! Schema::hasColumn('employee_competency_histories', 'target_level')) {
                    $table->unsignedTinyInteger('target_level')->nullable()->after('new_level');
                }
                if (! Schema::hasColumn('employee_competency_histories', 'weight_gained')) {
                    $table->decimal('weight_gained', 5, 2)->default(0)->after('target_level');
                }
                if (! Schema::hasColumn('employee_competency_histories', 'total_weight_after')) {
                    $table->decimal('total_weight_after', 5, 2)->nullable()->after('weight_gained');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('employee_competencies')) {
            Schema::table('employee_competencies', function (Blueprint $table) {
                foreach (['is_cleared', 'progress_weight', 'target_level'] as $col) {
                    if (Schema::hasColumn('employee_competencies', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('employee_competency_histories')) {
            Schema::table('employee_competency_histories', function (Blueprint $table) {
                foreach (['total_weight_after', 'weight_gained', 'target_level'] as $col) {
                    if (Schema::hasColumn('employee_competency_histories', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
