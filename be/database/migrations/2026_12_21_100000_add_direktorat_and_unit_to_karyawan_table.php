<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('karyawan')) {
            return;
        }

        Schema::table('karyawan', function (Blueprint $table) {
            if (! Schema::hasColumn('karyawan', 'direktorat')) {
                $table->string('direktorat', 120)->nullable()->after('departemen');
            }
            if (! Schema::hasColumn('karyawan', 'unit')) {
                $table->string('unit', 120)->nullable()->after('direktorat');
            }
        });

        // Backfill unit from kantor_cabang where empty
        DB::table('karyawan')
            ->whereNull('unit')
            ->whereNotNull('kantor_cabang')
            ->update(['unit' => DB::raw('kantor_cabang')]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('karyawan')) {
            return;
        }

        Schema::table('karyawan', function (Blueprint $table) {
            if (Schema::hasColumn('karyawan', 'unit')) {
                $table->dropColumn('unit');
            }
            if (Schema::hasColumn('karyawan', 'direktorat')) {
                $table->dropColumn('direktorat');
            }
        });
    }
};
