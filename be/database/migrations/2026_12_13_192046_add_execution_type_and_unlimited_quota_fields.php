<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('training_programs', function (Blueprint $table) {
            if (! Schema::hasColumn('training_programs', 'execution_type')) {
                $table->string('execution_type', 30)->default('BATCH')->after('program_type');
            }
        });

        Schema::table('training_classes', function (Blueprint $table) {
            if (! Schema::hasColumn('training_classes', 'is_unlimited')) {
                $table->boolean('is_unlimited')->default(false)->after('max_quota');
            }
            $table->integer('max_quota')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('training_classes', function (Blueprint $table) {
            if (Schema::hasColumn('training_classes', 'is_unlimited')) {
                $table->dropColumn('is_unlimited');
            }
            $table->integer('max_quota')->nullable(false)->default(30)->change();
        });

        Schema::table('training_programs', function (Blueprint $table) {
            if (Schema::hasColumn('training_programs', 'execution_type')) {
                $table->dropColumn('execution_type');
            }
        });
    }
};
