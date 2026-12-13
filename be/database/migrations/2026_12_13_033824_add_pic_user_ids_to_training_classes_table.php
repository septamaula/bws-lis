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
        Schema::table('training_classes', function (Blueprint $table) {
            if (! Schema::hasColumn('training_classes', 'pic_user_ids')) {
                $table->json('pic_user_ids')->nullable()->after('pic_name');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('training_classes', function (Blueprint $table) {
            if (Schema::hasColumn('training_classes', 'pic_user_ids')) {
                $table->dropColumn('pic_user_ids');
            }
        });
    }
};
