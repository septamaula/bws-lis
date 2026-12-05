<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('class_sessions', 'day')) {
            Schema::table('class_sessions', function (Blueprint $table) {
                $table->integer('day')->nullable()->after('topic');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('class_sessions', 'day')) {
            Schema::table('class_sessions', function (Blueprint $table) {
                $table->dropColumn('day');
            });
        }
    }
};
