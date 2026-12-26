<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('program_employee_budgets')) {
            return;
        }

        // Drop foreign key first so MySQL allows dropping the composite unique index if needed
        Schema::table('program_employee_budgets', function (Blueprint $table) {
            try {
                $table->dropForeign(['class_enrollment_id']);
            } catch (Throwable $e) {
                // ignore if foreign key uses a different name or already dropped
            }
        });

        Schema::table('program_employee_budgets', function (Blueprint $table) {
            try {
                $table->dropUnique('prog_emp_budget_enroll_key_unique');
            } catch (Throwable $e) {
                // ignore if already dropped
            }
        });

        // Alter class_enrollment_id nullable so internal facilitators & PIC/vendor rows do not require student enrollments
        Schema::table('program_employee_budgets', function (Blueprint $table) {
            $table->unsignedBigInteger('class_enrollment_id')->nullable()->change();
        });

        Schema::table('program_employee_budgets', function (Blueprint $table) {
            if (! Schema::hasColumn('program_employee_budgets', 'role_type')) {
                $table->string('role_type', 40)->default('PARTICIPANT')->after('employee_name');
            }
            if (! Schema::hasColumn('program_employee_budgets', 'allocation_scope')) {
                $table->string('allocation_scope', 20)->default('EMPLOYEE')->after('role_type');
            }
            if (! Schema::hasColumn('program_employee_budgets', 'payee_key')) {
                $table->string('payee_key', 120)->nullable()->after('allocation_scope');
            }
            if (! Schema::hasColumn('program_employee_budgets', 'position')) {
                $table->string('position', 120)->nullable()->after('payee_key');
            }
            if (! Schema::hasColumn('program_employee_budgets', 'placement')) {
                $table->string('placement', 150)->nullable()->after('position');
            }
            if (! Schema::hasColumn('program_employee_budgets', 'grade')) {
                $table->string('grade', 50)->nullable()->after('placement');
            }
        });

        // Re-attach nullable FK and add helpful indexes
        Schema::table('program_employee_budgets', function (Blueprint $table) {
            $table->foreign('class_enrollment_id')
                ->references('id')
                ->on('class_enrollments')
                ->nullOnDelete();

            $table->index(['training_program_id', 'allocation_scope', 'role_type'], 'prog_emp_budget_scope_role_idx');
            $table->index(['training_program_id', 'payee_key'], 'prog_emp_budget_payee_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('program_employee_budgets')) {
            return;
        }

        Schema::table('program_employee_budgets', function (Blueprint $table) {
            try {
                $table->dropIndex('prog_emp_budget_scope_role_idx');
            } catch (Throwable $e) {
            }
            try {
                $table->dropIndex('prog_emp_budget_payee_idx');
            } catch (Throwable $e) {
            }
            foreach (['role_type', 'allocation_scope', 'payee_key', 'position', 'placement', 'grade'] as $col) {
                if (Schema::hasColumn('program_employee_budgets', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
