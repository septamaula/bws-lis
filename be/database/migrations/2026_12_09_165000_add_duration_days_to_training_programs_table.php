<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_programs', function (Blueprint $table) {
            if (! Schema::hasColumn('training_programs', 'duration_days')) {
                $table->integer('duration_days')->nullable()->after('duration_hours');
            }
        });

        // Backfill existing training programs with inclusive day count from start_date/end_date or duration_text
        DB::table('training_programs')
            ->whereNull('duration_days')
            ->orderBy('id')
            ->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    $days = 1;
                    if (! empty($row->start_date) && ! empty($row->end_date)) {
                        $days = max(1, Carbon::parse($row->start_date)->diffInDays(Carbon::parse($row->end_date)) + 1);
                    } elseif (! empty($row->duration_text) && preg_match('/(\d+)\s*(hari|day|days)/i', $row->duration_text, $m)) {
                        $days = max(1, (int) $m[1]);
                    } elseif (! empty($row->duration_hours) && (float) $row->duration_hours > 8) {
                        $days = max(1, (int) ceil(((float) $row->duration_hours) / 8));
                    }

                    DB::table('training_programs')
                        ->where('id', $row->id)
                        ->update(['duration_days' => $days]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('training_programs', function (Blueprint $table) {
            if (Schema::hasColumn('training_programs', 'duration_days')) {
                $table->dropColumn('duration_days');
            }
        });
    }
};
