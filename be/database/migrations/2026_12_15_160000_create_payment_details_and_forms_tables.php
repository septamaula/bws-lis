<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('karyawan')) {
            Schema::table('karyawan', function (Blueprint $table) {
                if (! Schema::hasColumn('karyawan', 'bank_name')) {
                    $table->string('bank_name', 80)->nullable()->after('hp');
                }
                if (! Schema::hasColumn('karyawan', 'account_number')) {
                    $table->string('account_number', 60)->nullable()->after('bank_name');
                }
                if (! Schema::hasColumn('karyawan', 'account_name')) {
                    $table->string('account_name', 150)->nullable()->after('account_number');
                }
            });
        }

        if (Schema::hasTable('facilitators')) {
            Schema::table('facilitators', function (Blueprint $table) {
                if (! Schema::hasColumn('facilitators', 'bank_name')) {
                    $table->string('bank_name', 80)->nullable()->after('address');
                }
                if (! Schema::hasColumn('facilitators', 'account_number')) {
                    $table->string('account_number', 60)->nullable()->after('bank_name');
                }
                if (! Schema::hasColumn('facilitators', 'account_name')) {
                    $table->string('account_name', 150)->nullable()->after('account_number');
                }
            });
        }

        if (! Schema::hasTable('payment_forms')) {
            Schema::create('payment_forms', function (Blueprint $table) {
                $table->id();
                $table->string('form_number', 40)->unique(); // e.g. PF26001
                $table->date('form_date');
                $table->string('title', 255)->nullable();
                $table->string('division_name', 120)->default('Learning & Development Division');
                $table->foreignId('maker_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('maker_name', 150)->nullable();
                $table->string('maker_title', 150)->nullable();
                $table->foreignId('checker_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('checker_name', 150)->nullable();
                $table->string('checker_title', 150)->nullable();
                $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('approver_name', 150)->nullable();
                $table->string('approver_title', 150)->nullable();
                $table->string('remuneration_staff_name', 150)->default('Cyntia Miranda');
                $table->string('remuneration_unit_head_name', 150)->default('Nur Shaadiqawati');
                $table->string('remuneration_dept_head_name', 150)->default('Vary Chandra');
                $table->decimal('total_amount', 15, 2)->default(0);
                $table->string('status', 30)->default('DRAFT'); // DRAFT | SUBMITTED | APPROVED_FINAL | DISBURSED | REVISED | REJECTED
                $table->text('notes')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('checked_at')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('disbursed_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'form_date'], 'payment_forms_status_date_idx');
            });
        }

        if (! Schema::hasTable('payment_details')) {
            Schema::create('payment_details', function (Blueprint $table) {
                $table->id();
                $table->string('detail_number', 30)->nullable(); // e.g. 00001
                $table->foreignId('payment_form_id')->nullable()->constrained('payment_forms')->nullOnDelete();
                $table->string('payment_id_code', 40)->nullable(); // PF26001
                $table->foreignId('financial_transaction_id')->nullable()->constrained('financial_transactions')->cascadeOnDelete();
                $table->unsignedInteger('source_line_index')->nullable();
                $table->foreignId('training_program_id')->nullable()->constrained('training_programs')->nullOnDelete();
                $table->foreignId('training_class_id')->nullable()->constrained('training_classes')->nullOnDelete();
                $table->foreignId('class_enrollment_id')->nullable()->constrained('class_enrollments')->nullOnDelete();
                $table->foreignId('pic_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('pic_name', 150)->nullable();
                $table->date('transaction_date')->nullable();
                $table->string('cls_code', 60)->nullable();
                $table->string('program_code', 60)->nullable();
                $table->string('program_name', 255)->nullable();
                $table->string('budget_key', 80)->nullable();
                $table->string('category', 120)->nullable();
                $table->string('payee_type', 30)->default('PARTICIPANT'); // PARTICIPANT | VENDOR | PIC | INTERNAL_FACILITATOR
                $table->decimal('amount', 15, 2)->default(0);
                $table->string('nik_or_acc_no', 80)->nullable();
                $table->string('acc_name', 150)->nullable();
                $table->string('bank_name', 80)->nullable();
                $table->string('invoice_number', 100)->nullable();
                $table->string('remarks', 500)->nullable();
                $table->decimal('dpp_amount', 15, 2)->default(0);
                $table->decimal('ppn_amount', 15, 2)->default(0);
                $table->decimal('pph_amount', 15, 2)->default(0);
                $table->decimal('total_transfer', 15, 2)->default(0);
                $table->string('payment_code', 40)->nullable(); // e.g. RS132
                $table->string('check_key', 255)->nullable(); // CLS_ID + Category + NIK/Acc No
                $table->string('receipt_file_path', 255)->nullable();
                $table->string('receipt_file_name', 255)->nullable();
                $table->string('validation_status', 30)->default('PENDING_LND'); // PENDING_LND | APPROVED_1 | IN_PAYMENT_FORM | APPROVED_FINAL | REJECTED
                $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('validated_at')->nullable();
                $table->string('validation_notes', 500)->nullable();
                $table->timestamps();

                $table->index(['validation_status', 'payment_form_id'], 'payment_details_status_form_idx');
                $table->index(['training_program_id', 'training_class_id'], 'payment_details_prog_cls_idx');
                $table->index('check_key', 'payment_details_check_key_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_details');
        Schema::dropIfExists('payment_forms');

        foreach (['karyawan', 'facilitators'] as $tbl) {
            if (Schema::hasTable($tbl)) {
                Schema::table($tbl, function (Blueprint $table) use ($tbl) {
                    foreach (['bank_name', 'account_number', 'account_name'] as $col) {
                        if (Schema::hasColumn($tbl, $col)) {
                            $table->dropColumn($col);
                        }
                    }
                });
            }
        }
    }
};
