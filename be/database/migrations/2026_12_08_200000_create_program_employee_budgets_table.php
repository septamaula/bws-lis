<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_programs', function (Blueprint $table) {
            if (! Schema::hasColumn('training_programs', 'bulky_budgets')) {
                $table->json('bulky_budgets')->nullable()->after('budget_miscellaneous');
            }
        });

        Schema::table('program_budget_items', function (Blueprint $table) {
            if (! Schema::hasColumn('program_budget_items', 'bulky_amount')) {
                $table->decimal('bulky_amount', 15, 2)->nullable()->after('subtotal');
            }
        });

        // Backfill bulky_amount = subtotal for existing program_budget_items rows
        DB::table('program_budget_items')
            ->whereNull('bulky_amount')
            ->update(['bulky_amount' => DB::raw('subtotal')]);

        if (! Schema::hasTable('program_employee_budgets')) {
            Schema::create('program_employee_budgets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('training_program_id')->constrained('training_programs')->cascadeOnDelete();
                $table->foreignId('training_class_id')->constrained('training_classes')->cascadeOnDelete();
                $table->foreignId('class_enrollment_id')->constrained('class_enrollments')->cascadeOnDelete();
                $table->unsignedBigInteger('karyawan_id')->nullable();
                $table->string('nik', 50)->nullable();
                $table->string('employee_name', 150);
                $table->string('budget_key', 80); // e.g. budget_fee_facilitator or custom_{program_budget_item_id}
                $table->unsignedBigInteger('program_budget_item_id')->nullable();
                $table->decimal('amount', 15, 2)->default(0);
                $table->string('notes', 255)->nullable();
                $table->timestamps();

                $table->unique(['class_enrollment_id', 'budget_key'], 'prog_emp_budget_enroll_key_unique');
                $table->index(['training_program_id', 'budget_key'], 'prog_emp_budget_prog_key_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('program_employee_budgets');

        Schema::table('program_budget_items', function (Blueprint $table) {
            if (Schema::hasColumn('program_budget_items', 'bulky_amount')) {
                $table->dropColumn('bulky_amount');
            }
        });

        Schema::table('training_programs', function (Blueprint $table) {
            if (Schema::hasColumn('training_programs', 'bulky_budgets')) {
                $table->dropColumn('bulky_budgets');
            }
        });
    }
};
