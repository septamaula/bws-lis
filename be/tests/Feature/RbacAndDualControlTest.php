<?php

namespace Tests\Feature;

use App\Models\Karyawan;
use App\Models\TnaProposal;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Models\UserAccess;
use App\Models\UserLevel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RbacAndDualControlTest extends TestCase
{
    use DatabaseTransactions;

    public function test_employee_is_blocked_from_superapp_admin_and_import_endpoints_but_can_access_portal(): void
    {
        $employee = User::where('role_name', 'Employee / Participant')->firstOrFail();
        $program = TrainingProgram::firstOrFail();
        $class = TrainingClass::firstOrFail();

        Sanctum::actingAs($employee);

        // Allowed learner endpoints
        $this->getJson('/api/auth/me')->assertOk();
        $this->getJson('/api/portal/learner')->assertOk();

        // Blocked back-office / admin endpoints
        $this->getJson('/api/dashboard')->assertForbidden();
        $this->getJson('/api/audit-logs')->assertForbidden();
        $this->getJson('/api/audit/export')->assertForbidden();
        $this->getJson('/api/users')->assertForbidden();
        $this->getJson('/api/rbac/levels')->assertForbidden();
        $this->postJson('/api/payment-forms', ['payment_detail_ids' => [1]])->assertForbidden();
        $this->postJson('/api/fiscal-years', ['year' => 2035])->assertForbidden();
        $this->postJson('/api/approvals/settings/tna/steps', ['step_name' => 'Test'])->assertForbidden();

        // Blocked 5 import endpoints
        $this->postJson("/api/programs/{$program->id}/import-classes", ['mode' => 'preview', 'rows' => []])->assertForbidden();
        $this->postJson("/api/programs/{$program->id}/import-budgets", ['mode' => 'preview', 'rows' => []])->assertForbidden();
        $this->postJson("/api/classes/{$class->id}/import-participants", ['mode' => 'preview', 'rows' => []])->assertForbidden();
        $this->postJson('/api/payment-details/import', ['mode' => 'preview', 'rows' => []])->assertForbidden();
        $this->postJson('/api/karyawan/import', ['mode' => 'preview', 'rows' => [['nik' => 'X1', 'nama' => 'Test']]])->assertForbidden();
    }

    public function test_class_and_tna_dual_control_enforce_checker_permission(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        $maker = User::where('role_name', 'HC Training (Maker)')->firstOrFail();
        $checker = User::where('role_name', 'HC Learning Head (Checker)')->firstOrFail();

        $program = TrainingProgram::firstOrFail();

        // Class created by Admin
        $adminClass = TrainingClass::create([
            'program_id' => $program->id,
            'class_code' => 'CLS-RBAC-TEST-01',
            'batch_name' => 'Batch RBAC 1',
            'method' => 'In-Classroom',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-02',
            'location_or_url' => 'BWS Learning Center',
            'max_quota' => 20,
            'maker_id' => $admin->id,
            'dual_control_status' => 'PENDING_CHECKER',
        ]);

        // Class created by Checker himself (for self-approval test)
        $checkerOwnClass = TrainingClass::create([
            'program_id' => $program->id,
            'class_code' => 'CLS-RBAC-TEST-02',
            'batch_name' => 'Batch RBAC 2',
            'method' => 'In-Classroom',
            'start_date' => '2026-12-03',
            'end_date' => '2026-12-04',
            'location_or_url' => 'BWS Learning Center',
            'max_quota' => 20,
            'maker_id' => $checker->id,
            'dual_control_status' => 'PENDING_CHECKER',
        ]);

        // Maker lacks class/checker_approve -> 403
        Sanctum::actingAs($maker);
        $this->postJson("/api/classes/{$adminClass->id}/approve", ['decision' => 'APPROVED'])->assertForbidden();

        // Checker cannot approve their own class -> 403
        Sanctum::actingAs($checker);
        $this->postJson("/api/classes/{$checkerOwnClass->id}/approve", ['decision' => 'APPROVED'])->assertForbidden();

        // Checker CAN approve someone else's class -> 200
        $this->postJson("/api/classes/{$adminClass->id}/approve", ['decision' => 'APPROVED'])->assertOk();

        // TNA status & delete require checker/delete permission
        $tna = TnaProposal::create([
            'proposal_code' => 'TNA-RBAC-01',
            'year' => 2026,
            'department' => 'Human Capital',
            'proposed_by' => $maker->id,
            'minimum_regulator_investment' => 1000000,
            'status' => 'DRAFT',
            'tna_status' => 'Aktif',
        ]);

        Sanctum::actingAs($maker);
        $this->postJson("/api/tna/{$tna->id}/status", ['tna_status' => 'Closed'])->assertForbidden();
        $this->deleteJson("/api/tna/{$tna->id}")->assertForbidden();

        Sanctum::actingAs($checker);
        $this->postJson("/api/tna/{$tna->id}/status", ['tna_status' => 'Closed'])->assertOk();
    }

    public function test_karyawan_import_requires_both_permissions_defaults_disable_missing_false_and_blocks_super_admin_escalation(): void
    {
        $levelKaryawanOnly = UserLevel::create([
            'level' => 'HR Import Partial',
            'role' => 'HR1',
            'is_admin' => false,
            'is_active' => true,
        ]);
        UserAccess::create(['level_id' => $levelKaryawanOnly->level_id, 'controller_key' => 'karyawan/manage']);

        $partialUser = User::factory()->create([
            'role_name' => 'HR Import Partial',
            'level_id' => $levelKaryawanOnly->level_id,
            'can_access_superapp' => true,
            'is_active' => true,
        ]);

        Sanctum::actingAs($partialUser);
        $this->postJson('/api/karyawan/import', [
            'mode' => 'preview',
            'rows' => [['nik' => 'IMP-RBAC-01', 'nama' => 'Test User']],
        ])->assertForbidden();

        $levelBoth = UserLevel::create([
            'level' => 'HR Import Full',
            'role' => 'HR2',
            'is_admin' => false,
            'is_active' => true,
        ]);
        UserAccess::create(['level_id' => $levelBoth->level_id, 'controller_key' => 'karyawan/manage']);
        UserAccess::create(['level_id' => $levelBoth->level_id, 'controller_key' => 'users/manage']);

        $hrFullUser = User::factory()->create([
            'role_name' => 'HR Import Full',
            'level_id' => $levelBoth->level_id,
            'can_access_superapp' => true,
            'is_active' => true,
        ]);

        // Existing active employee not in import batch
        $existingEmp = Karyawan::create([
            'nik' => 'KEEP-ACTIVE-001',
            'nama' => 'Karyawan Tetap Aktif',
            'jk' => 'L',
            'email' => 'keep.active@bws.co.id',
            'departemen' => 'Operations',
            'jabatan' => 'Staff',
            'kantor_cabang' => 'Kantor Pusat',
            'st_kerja' => 'AKTIF',
            'tgl_masuk' => '2024-01-01',
            'is_active' => true,
        ]);

        Sanctum::actingAs($hrFullUser);

        // Escalation to Super Admin MUST be rejected (403)
        $this->postJson('/api/karyawan/import', [
            'mode' => 'commit',
            'rows' => [[
                'nik' => 'IMP-ESC-01',
                'nama' => 'Attacker User',
                'email' => 'attacker@bws.co.id',
                'role_name' => 'Super Admin',
            ]],
        ])->assertForbidden();

        // Default disable_missing is FALSE -> KEEP-ACTIVE-001 stays active
        $this->postJson('/api/karyawan/import', [
            'mode' => 'commit',
            'rows' => [[
                'nik' => 'IMP-SAFE-01',
                'nama' => 'Safe Imported User',
                'email' => 'safe.imported@bws.co.id',
                'role_name' => 'Employee / Participant',
            ]],
        ])->assertOk();

        $this->assertTrue((bool) $existingEmp->fresh()->is_active);
    }

    public function test_super_admin_retains_full_access(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->getJson('/api/dashboard')->assertOk();
        $this->getJson('/api/audit-logs')->assertOk();
        $this->getJson('/api/users')->assertOk();
        $this->getJson('/api/rbac/levels')->assertOk();
    }
}
