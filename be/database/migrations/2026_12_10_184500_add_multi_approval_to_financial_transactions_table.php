<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('financial_transactions')) {
            Schema::table('financial_transactions', function (Blueprint $table) {
                if (! Schema::hasColumn('financial_transactions', 'current_step_order')) {
                    $table->integer('current_step_order')->default(1)->after('status');
                }
                if (! Schema::hasColumn('financial_transactions', 'approval_status_badge')) {
                    $table->string('approval_status_badge', 150)->nullable()->after('current_step_order');
                }
                if (! Schema::hasColumn('financial_transactions', 'submitted_at')) {
                    $table->timestamp('submitted_at')->nullable()->after('approval_status_badge');
                }
            });

            DB::table('financial_transactions')
                ->whereNull('approval_status_badge')
                ->where('status', 'APPROVED')
                ->update(['approval_status_badge' => 'Disetujui Final']);

            DB::table('financial_transactions')
                ->whereNull('approval_status_badge')
                ->where('status', 'REJECTED')
                ->update(['approval_status_badge' => 'Ditolak']);

            DB::table('financial_transactions')
                ->whereNull('approval_status_badge')
                ->where('status', 'PENDING_APPROVAL')
                ->update(['approval_status_badge' => 'Menunggu Checker 1']);
        }

        // Ensure 'transaction' module multi-approval steps apply sequentially regardless of threshold by default
        $modId = DB::table('approval_modules')->where('module_code', 'transaction')->value('id');
        if ($modId) {
            DB::table('approval_flow_steps')
                ->where('module_id', $modId)
                ->where('step_order', 1)
                ->update([
                    'step_name' => 'Checker 1 - Verifikasi Bukti & Termin Pembayaran',
                    'min_amount' => 0,
                    'max_amount' => null,
                ]);
            DB::table('approval_flow_steps')
                ->where('module_id', $modId)
                ->where('step_order', 2)
                ->update([
                    'step_name' => 'Approver Final - Otorisasi Pengeluaran & Realisasi Anggaran',
                    'min_amount' => 0,
                    'max_amount' => null,
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('financial_transactions')) {
            Schema::table('financial_transactions', function (Blueprint $table) {
                foreach (['submitted_at', 'approval_status_badge', 'current_step_order'] as $col) {
                    if (Schema::hasColumn('financial_transactions', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
