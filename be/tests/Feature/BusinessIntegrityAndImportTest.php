<?php

namespace Tests\Feature;

use App\Models\ClassEnrollment;
use App\Models\FinancialTransaction;
use App\Models\PaymentDetail;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\ParticipantScoringService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusinessIntegrityAndImportTest extends TestCase
{
    use DatabaseTransactions;

    private function createProgramAndClass(string $status = 'APPROVED', ?int $maxQuota = 10, ?User $maker = null): array
    {
        $admin = $maker ?: User::where('role_name', 'Super Admin')->firstOrFail();

        $program = TrainingProgram::create([
            'program_code' => 'PRG-B4-'.uniqid(),
            'title' => 'Batch 4 Test Program',
            'category' => 'Risk Management',
            'passing_grade' => 70,
            'duration_hours' => 8,
            'created_by' => $admin->id,
        ]);

        $class = TrainingClass::create([
            'program_id' => $program->id,
            'class_code' => 'CLS-B4-'.uniqid(),
            'batch_name' => 'Batch 4 Test',
            'method' => 'In-Classroom',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-11',
            'location_or_url' => 'BWS Learning Center',
            'max_quota' => $maxQuota,
            'is_unlimited' => $maxQuota === null,
            'dual_control_status' => $status,
            'maker_id' => $admin->id,
        ]);

        return [$admin, $program, $class];
    }

    public function test_certificate_eligibility_requires_at_least_80_percent_attendance(): void
    {
        [, , $class] = $this->createProgramAndClass('APPROVED');
        $service = app(ParticipantScoringService::class);

        $lowAttendanceEvenWithPresentFlag = ClassEnrollment::create([
            'training_class_id' => $class->id,
            'nik' => 'B4-LOW-01',
            'participant_name' => 'Low Attendance',
            'completion_status' => 'PASSED',
            'attendance_status' => 'PRESENT',
            'point_add' => 1,
            'attendance_percentage' => 50,
        ]);

        $exact80 = ClassEnrollment::create([
            'training_class_id' => $class->id,
            'nik' => 'B4-OK-01',
            'participant_name' => 'Exact 80',
            'completion_status' => 'PASSED',
            'attendance_status' => 'PRESENT',
            'point_add' => 1,
            'attendance_percentage' => 80,
        ]);

        $this->assertFalse($service->isEligibleForCertificate($lowAttendanceEvenWithPresentFlag));
        $this->assertTrue($service->isEligibleForCertificate($exact80));
    }

    public function test_class_approval_rejects_non_pending_checker_status(): void
    {
        [$admin, , $approvedClass] = $this->createProgramAndClass('APPROVED');
        [, , $rejectedClass] = $this->createProgramAndClass('REJECTED');

        Sanctum::actingAs($admin);

        $this->postJson("/api/classes/{$approvedClass->id}/approve", [
            'decision' => 'REJECTED',
            'checker_notes' => 'Should not overwrite approved class',
        ])->assertStatus(422);

        $this->assertSame('APPROVED', $approvedClass->fresh()->dual_control_status);

        $this->postJson("/api/classes/{$rejectedClass->id}/approve", [
            'decision' => 'APPROVED',
            'checker_notes' => 'Should not overwrite rejected class',
        ])->assertStatus(422);

        $this->assertSame('REJECTED', $rejectedClass->fresh()->dual_control_status);
    }

    public function test_learner_portal_join_and_reimbursement_require_approved_class_and_enrollment(): void
    {
        [, , $pendingClass] = $this->createProgramAndClass('PENDING_CHECKER');
        [, , $rejectedClass] = $this->createProgramAndClass('REJECTED');
        [, , $approvedClass] = $this->createProgramAndClass('APPROVED');

        $learner = User::where('role_name', 'Employee / Participant')->firstOrFail();
        Sanctum::actingAs($learner);

        // Self-enroll guards
        $this->postJson('/api/portal/classes/join', [
            'class_code' => $pendingClass->class_code,
        ])->assertStatus(422);

        $this->postJson('/api/portal/classes/join', [
            'class_code' => $rejectedClass->class_code,
        ])->assertStatus(422);

        // Reimbursement guard when NOT enrolled
        $this->postJson('/api/portal/transactions', [
            'class_code' => $approvedClass->class_code,
            'items' => [
                ['remarks' => 'Meals', 'amount' => 50000],
            ],
        ])->assertStatus(422);

        // Reimbursement guard when class is NOT APPROVED
        $this->postJson('/api/portal/transactions', [
            'class_code' => $rejectedClass->class_code,
            'items' => [
                ['remarks' => 'Meals', 'amount' => 50000],
            ],
        ])->assertStatus(422);

        // Join approved class succeeds
        $this->postJson('/api/portal/classes/join', [
            'class_code' => $approvedClass->class_code,
        ])->assertStatus(201);

        // Reimbursement now succeeds
        $this->postJson('/api/portal/transactions', [
            'class_code' => $approvedClass->class_code,
            'items' => [
                ['remarks' => 'Meals', 'amount' => 50000],
            ],
        ])->assertStatus(201);
    }

    public function test_transaction_number_generator_avoids_collisions(): void
    {
        [$admin, , $class] = $this->createProgramAndClass('APPROVED');
        $year = date('Y');

        FinancialTransaction::create([
            'trx_number' => "TRX-{$year}-9998",
            'training_class_id' => $class->id,
            'category' => 'Meals',
            'description' => 'Collision test',
            'amount' => 10000,
            'maker_id' => $admin->id,
            'status' => 'PENDING_APPROVAL',
        ]);

        $generated = FinancialTransaction::generateNextTrxNumber($year);
        $this->assertSame("TRX-{$year}-9999", $generated);
    }

    public function test_import_participants_blocks_unapproved_deduplicates_and_enforces_quota(): void
    {
        [$admin, , $rejectedClass] = $this->createProgramAndClass('REJECTED', 10);
        [, , $quotaClass] = $this->createProgramAndClass('APPROVED', 1);

        Sanctum::actingAs($admin);

        // Unapproved class blocked
        $this->postJson("/api/classes/{$rejectedClass->id}/import-participants", [
            'dry_run' => false,
            'rows' => [
                ['nik' => 'B4-REJ-1', 'name' => 'Blocked User'],
            ],
        ])->assertStatus(422);

        // Quota exceeded blocked
        $this->postJson("/api/classes/{$quotaClass->id}/import-participants", [
            'dry_run' => false,
            'rows' => [
                ['nik' => 'B4-Q-1', 'name' => 'User One'],
                ['nik' => 'B4-Q-2', 'name' => 'User Two'],
            ],
        ])->assertStatus(422);

        // Duplicate NIK within same batch is deduplicated so it fits quota=1
        $res = $this->postJson("/api/classes/{$quotaClass->id}/import-participants", [
            'dry_run' => false,
            'rows' => [
                ['nik' => 'B4-DUP-1', 'name' => 'First Entry', 'post_test_score' => 70],
                ['nik' => 'B4-DUP-1', 'name' => 'Updated Entry', 'post_test_score' => 88],
            ],
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('summary.total_rows', 1)
            ->assertJsonPath('summary.created', 1);

        $this->assertSame(1, ClassEnrollment::where('training_class_id', $quotaClass->id)->count());
        $this->assertSame(
            'Updated Entry',
            ClassEnrollment::where('training_class_id', $quotaClass->id)->firstOrFail()->participant_name
        );
    }

    public function test_import_payment_details_rejects_negative_amount_missing_ref_and_duplicate_check_key(): void
    {
        [$admin, $program, $class] = $this->createProgramAndClass('APPROVED');
        Sanctum::actingAs($admin);

        // Negative amount rejected
        $this->postJson('/api/payment-details/import', [
            'mode' => 'commit',
            'rows' => [[
                'cls_code' => $class->class_code,
                'program_code' => $program->program_code,
                'category' => 'Meals',
                'amount' => -50000,
                'nik_or_acc_no' => '123456',
            ]],
        ])->assertStatus(422);

        // Unknown cls_code / program_code rejected
        $this->postJson('/api/payment-details/import', [
            'mode' => 'commit',
            'rows' => [[
                'cls_code' => 'CLS-DOES-NOT-EXIST',
                'program_code' => 'PRG-DOES-NOT-EXIST',
                'category' => 'Meals',
                'amount' => 100000,
                'nik_or_acc_no' => '123456',
            ]],
        ])->assertStatus(422);

        // Valid commit succeeds
        $checkKey = 'B4-CHK-'.uniqid();
        $this->postJson('/api/payment-details/import', [
            'mode' => 'commit',
            'rows' => [[
                'cls_code' => $class->class_code,
                'program_code' => $program->program_code,
                'category' => 'Meals',
                'amount' => 100000,
                'nik_or_acc_no' => '123456',
                'check_key' => $checkKey,
            ]],
        ])->assertStatus(200);

        $this->assertTrue(PaymentDetail::where('check_key', $checkKey)->exists());

        // Duplicate check_key rejected on commit
        $this->postJson('/api/payment-details/import', [
            'mode' => 'commit',
            'rows' => [[
                'cls_code' => $class->class_code,
                'program_code' => $program->program_code,
                'category' => 'Meals',
                'amount' => 100000,
                'nik_or_acc_no' => '123456',
                'check_key' => $checkKey,
            ]],
        ])->assertStatus(422);
    }

    public function test_import_program_budgets_rejects_negative_amounts(): void
    {
        [$admin, $program] = $this->createProgramAndClass('APPROVED');
        Sanctum::actingAs($admin);

        $this->postJson("/api/programs/{$program->id}/import-budgets", [
            'mode' => 'preview',
            'rows' => [[
                'nik' => 'EMP-001',
                'name' => 'Negative Budget Test',
                'amounts' => [
                    'budget_accommodation' => -999999,
                ],
            ]],
        ])->assertStatus(422);
    }
}
