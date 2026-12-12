<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tna_budget_transfers', 'approval_type')) {
            Schema::table('tna_budget_transfers', function (Blueprint $table) {
                $table->string('approval_type', 20)->default('DOCUMENT')->after('reason');
                $table->string('status', 30)->default('APPROVED')->after('approval_type');
                $table->text('approval_notes')->nullable()->after('memo_document_name');
                $table->foreignId('approved_by')->nullable()->after('transferred_at')->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable()->after('approved_by');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tna_budget_transfers', 'approval_type')) {
            Schema::table('tna_budget_transfers', function (Blueprint $table) {
                $table->dropConstrainedForeignId('approved_by');
                $table->dropColumn(['approval_type', 'status', 'approval_notes', 'approved_at']);
            });
        }
    }
};
