<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('financial_transactions', 'training_program_id')) {
                $table->foreignId('training_program_id')
                    ->nullable()
                    ->after('training_class_id')
                    ->constrained('training_programs')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('financial_transactions', 'claim_scope')) {
                $table->string('claim_scope', 30)->default('GENERAL')->after('training_program_id'); // BULKY | EMPLOYEE | GENERAL
            }
            if (! Schema::hasColumn('financial_transactions', 'class_enrollment_id')) {
                $table->foreignId('class_enrollment_id')
                    ->nullable()
                    ->after('claim_scope')
                    ->constrained('class_enrollments')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('financial_transactions', 'budget_key')) {
                $table->string('budget_key', 80)->nullable()->after('class_enrollment_id');
            }
            if (! Schema::hasColumn('financial_transactions', 'claim_lines')) {
                $table->json('claim_lines')->nullable()->after('items');
            }
            if (! Schema::hasColumn('financial_transactions', 'receipt_file_path')) {
                $table->string('receipt_file_path')->nullable()->after('receipt_attachment_url');
            }
            if (! Schema::hasColumn('financial_transactions', 'receipt_file_name')) {
                $table->string('receipt_file_name')->nullable()->after('receipt_file_path');
            }

            $table->index(['training_program_id', 'claim_scope', 'status'], 'fin_trx_prog_scope_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->dropIndex('fin_trx_prog_scope_status_idx');
            foreach (['receipt_file_name', 'receipt_file_path', 'claim_lines', 'budget_key'] as $col) {
                if (Schema::hasColumn('financial_transactions', $col)) {
                    $table->dropColumn($col);
                }
            }
            if (Schema::hasColumn('financial_transactions', 'class_enrollment_id')) {
                $table->dropConstrainedForeignId('class_enrollment_id');
            }
            if (Schema::hasColumn('financial_transactions', 'claim_scope')) {
                $table->dropColumn('claim_scope');
            }
            if (Schema::hasColumn('financial_transactions', 'training_program_id')) {
                $table->dropConstrainedForeignId('training_program_id');
            }
        });
    }
};
