<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_classes', function (Blueprint $table) {
            if (! Schema::hasColumn('training_classes', 'duration_hours')) {
                $table->decimal('duration_hours', 6, 2)->nullable()->after('daily_schedule');
            }
            if (! Schema::hasColumn('training_classes', 'duration_days')) {
                $table->integer('duration_days')->nullable()->after('duration_hours');
            }
        });

        // Backfill existing classes from start_date/end_date and parent program duration_hours
        \Illuminate\Support\Facades\DB::table('training_classes')
            ->whereNull('duration_days')
            ->orWhereNull('duration_hours')
            ->orderBy('id')
            ->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    $days = 1;
                    if ($row->start_date && $row->end_date) {
                        $days = max(1, \Carbon\Carbon::parse($row->start_date)->diffInDays(\Carbon\Carbon::parse($row->end_date)) + 1);
                    }
                    $progHours = null;
                    if ($row->program_id) {
                        $progHours = \Illuminate\Support\Facades\DB::table('training_programs')
                            ->where('id', $row->program_id)
                            ->value('duration_hours');
                    }
                    \Illuminate\Support\Facades\DB::table('training_classes')
                        ->where('id', $row->id)
                        ->update([
                            'duration_days' => $row->duration_days ?? $days,
                            'duration_hours' => $row->duration_hours ?? ($progHours ?: ($days * 8)),
                        ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('training_classes', function (Blueprint $table) {
            $cols = array_filter([
                Schema::hasColumn('training_classes', 'duration_hours') ? 'duration_hours' : null,
                Schema::hasColumn('training_classes', 'duration_days') ? 'duration_days' : null,
            ]);
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
