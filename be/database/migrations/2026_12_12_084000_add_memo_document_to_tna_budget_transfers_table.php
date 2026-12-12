<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tna_budget_transfers', 'memo_document_path')) {
            Schema::table('tna_budget_transfers', function (Blueprint $table) {
                $table->string('memo_document_path')->nullable()->after('reason');
                $table->string('memo_document_name')->nullable()->after('memo_document_path');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tna_budget_transfers', 'memo_document_path')) {
            Schema::table('tna_budget_transfers', function (Blueprint $table) {
                $table->dropColumn(['memo_document_path', 'memo_document_name']);
            });
        }
    }
};
