<?php

namespace Tests\Feature;

use App\Models\ClassEnrollment;
use App\Models\FinancialTransaction;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ParticipantPortalDashboardTest extends TestCase
{
    use DatabaseTransactions;

    private function createAdmin(): User
    {
        return User::where('role_name', 'Super Admin')->first() ?? User::factory()->create([
            'nik' => 'TST-ADM-'.uniqid(),
            'role_name' => 'Super Admin',
            'department' => 'Human Capital',
            'branch' => 'Head Office',
            'can_access_employee_portal' => true,
            'can_access_superapp' => true,
        ]);
    }

    private function createParticipant(string $label = 'EMP'): User
    {
        return User::factory()->create([
            'nik' => 'TST-'.$label.'-'.uniqid(),
            'role_name' => 'Employee / Participant',
            'department' => 'Operations',
            'branch' => 'Head Office',
            'can_access_employee_portal' => true,
            'can_access_superapp' => false,
        ]);
    }

    private function createProgramAndClass(User $admin, array $classOverrides = [], array $programOverrides = []): array
    {
        $program = TrainingProgram::create(array_merge([
            'program_code' => 'PRG-PP-'.uniqid(),
            'title' => 'Banking Compliance Program',
            'category' => 'Compliance',
            'year' => (int) date('Y'),
            'passing_grade' => 70,
            'duration_hours' => 8,
            'created_by' => $admin->id,
        ], $programOverrides));

        $class = TrainingClass::create(array_merge([
            'program_id' => $program->id,
            'class_code' => 'CLS-PP-'.uniqid(),
            'batch_name' => 'Batch I',
            'method' => 'In-Classroom',
            'start_date' => now()->addDays(3)->toDateString(),
            'end_date' => now()->addDays(4)->toDateString(),
            'location_or_url' => 'BWS Learning Center',
            'max_quota' => 30,
            'dual_control_status' => 'APPROVED',
            'maker_id' => $admin->id,
        ], $classOverrides));

        return [$program, $class];
    }

    private function enrollParticipant(User $participant, TrainingClass $class, array $overrides = []): ClassEnrollment
    {
        return ClassEnrollment::create(array_merge([
            'participant_code' => 'P26_'.strtoupper(substr(uniqid(), -6)),
            'training_class_id' => $class->id,
            'user_id' => $participant->id,
            'nik' => $participant->nik,
            'participant_name' => $participant->name,
            'department' => $participant->department ?? 'Operations',
            'branch' => $participant->branch ?? 'Head Office',
            'position' => 'Staff',
            'completion_status' => 'ONGOING',
            'attendance_status' => 'REGISTERED',
            'attendance_percentage' => 0,
            'invitation_point' => 1,
            'point_add' => 0,
        ], $overrides));
    }

    public function test_attendance_status_ratio_matches_percentage_and_excludes_excused_absences(): void
    {
        $admin = $this->createAdmin();
        $learner = $this->createParticipant('ATT');

        $configs = [
            ['attendance_status' => 'PRESENT', 'attendance_percentage' => 100, 'point_add' => 1, 'invitation_point' => 1],
            ['attendance_status' => 'PRESENT', 'attendance_percentage' => 100, 'point_add' => 1, 'invitation_point' => 1],
            ['attendance_status' => 'PRESENT', 'attendance_percentage' => 85, 'point_add' => 1, 'invitation_point' => 1],
            // Marked PRESENT with point_add=1 even though attendance_percentage is 0
            ['attendance_status' => 'PRESENT', 'attendance_percentage' => 0, 'point_add' => 1, 'invitation_point' => 1],
            // Absent (unexcused)
            ['attendance_status' => 'ABSENT', 'attendance_percentage' => 0, 'point_add' => 0, 'invitation_point' => 1],
            // Excused sick absence — excluded from denominator
            ['attendance_status' => 'PERMISSION', 'leave_status' => 'Absent - Sick', 'attendance_percentage' => 0, 'point_add' => 0, 'invitation_point' => 0],
        ];

        foreach ($configs as $cfg) {
            [, $class] = $this->createProgramAndClass($admin);
            $this->enrollParticipant($learner, $class, $cfg);
        }

        Sanctum::actingAs($learner);

        $response = $this->getJson('/api/portal/learner?year='.date('Y'));

        $response->assertOk()
            ->assertJsonPath('kpis.enrolled_classes_count', 6)
            ->assertJsonPath('kpis.attendance_classes_present', 4)
            ->assertJsonPath('kpis.attendance_classes_eligible', 5)
            ->assertJsonPath('kpis.attendance_classes_excused', 1)
            ->assertJsonPath('kpis.attendance_overall_pct', 80);
    }

    public function test_upcoming_classes_excludes_past_and_passed_and_sorts_ascending(): void
    {
        $admin = $this->createAdmin();
        $learner = $this->createParticipant('UPC');
        $year = (int) date('Y');

        [, $pastClass] = $this->createProgramAndClass($admin, [
            'start_date' => "{$year}-01-05",
            'end_date' => "{$year}-01-06",
        ]);
        $this->enrollParticipant($learner, $pastClass);

        [, $passedFutureClass] = $this->createProgramAndClass($admin, [
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
        ]);
        $this->enrollParticipant($learner, $passedFutureClass, ['completion_status' => 'PASSED']);

        [, $laterClass] = $this->createProgramAndClass($admin, [
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(11)->toDateString(),
        ]);
        $this->enrollParticipant($learner, $laterClass);

        [, $nearerClass] = $this->createProgramAndClass($admin, [
            'start_date' => now()->addDays(4)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
        ]);
        $this->enrollParticipant($learner, $nearerClass);

        Sanctum::actingAs($learner);

        $response = $this->getJson('/api/portal/learner?year=all');

        $response->assertOk()
            ->assertJsonCount(2, 'upcomingClasses')
            ->assertJsonPath('upcomingClasses.0.class_code', $nearerClass->class_code)
            ->assertJsonPath('upcomingClasses.1.class_code', $laterClass->class_code);
    }

    public function test_upcoming_classes_returns_empty_when_only_past_classes_exist(): void
    {
        $admin = $this->createAdmin();
        $learner = $this->createParticipant('NOUP');

        [, $pastClass] = $this->createProgramAndClass($admin, [
            'start_date' => '2025-02-10',
            'end_date' => '2025-02-11',
        ], ['year' => 2025]);
        $this->enrollParticipant($learner, $pastClass);

        Sanctum::actingAs($learner);

        $response = $this->getJson('/api/portal/learner?year=all');

        $response->assertOk()
            ->assertJsonCount(1, 'enrolledClasses')
            ->assertJsonCount(0, 'upcomingClasses');
    }

    public function test_transactions_support_program_fallback_ongoing_statuses_and_ownership_flags(): void
    {
        $admin = $this->createAdmin();
        $learner = $this->createParticipant('TRX');
        [$program, $class] = $this->createProgramAndClass($admin, [], ['title' => 'Treasury Program Alpha']);
        $enrollment = $this->enrollParticipant($learner, $class);

        $pendingTrx = FinancialTransaction::create([
            'trx_number' => 'TRX-TST-'.uniqid(),
            'training_program_id' => $program->id,
            'training_class_id' => null,
            'category' => 'Meals',
            'description' => 'Program level claim',
            'amount' => 150000,
            'maker_id' => $learner->id,
            'status' => 'PENDING_APPROVAL',
            'submitted_at' => now(),
        ]);

        $approvedUnpaid = FinancialTransaction::create([
            'trx_number' => 'TRX-TST-'.uniqid(),
            'training_class_id' => $class->id,
            'category' => 'Internet',
            'description' => 'Approved awaiting transfer',
            'amount' => 75000,
            'maker_id' => $learner->id,
            'status' => 'APPROVED',
            'submitted_at' => now(),
        ]);

        FinancialTransaction::create([
            'trx_number' => 'TRX-TST-'.uniqid(),
            'training_class_id' => $class->id,
            'category' => 'Transport',
            'description' => 'Already paid',
            'amount' => 50000,
            'maker_id' => $learner->id,
            'status' => 'DISBURSED',
            'submitted_at' => now(),
        ]);

        FinancialTransaction::create([
            'trx_number' => 'TRX-TST-'.uniqid(),
            'training_class_id' => $class->id,
            'category' => 'Other',
            'description' => 'Rejected claim',
            'amount' => 25000,
            'maker_id' => $learner->id,
            'status' => 'REJECTED',
            'submitted_at' => now(),
        ]);

        $picClaimForLearner = FinancialTransaction::create([
            'trx_number' => 'TRX-TST-'.uniqid(),
            'training_class_id' => $class->id,
            'class_enrollment_id' => $enrollment->id,
            'category' => 'Hotel',
            'description' => 'Submitted by PIC for participant',
            'amount' => 500000,
            'maker_id' => $admin->id,
            'status' => 'PENDING_APPROVAL',
            'submitted_at' => now(),
        ]);

        Sanctum::actingAs($learner);

        $response = $this->getJson('/api/portal/learner?year=all');

        $response->assertOk()
            ->assertJsonPath('kpis.ongoing_transactions_count', 3)
            ->assertJsonCount(5, 'transactions');

        $byId = collect($response->json('transactions'))->keyBy('id');

        $this->assertSame('Treasury Program Alpha', $byId[$pendingTrx->id]['class_name']);
        $this->assertTrue($byId[$pendingTrx->id]['is_ongoing']);
        $this->assertTrue($byId[$pendingTrx->id]['can_modify']);

        $this->assertTrue($byId[$approvedUnpaid->id]['is_ongoing']);
        $this->assertFalse($byId[$approvedUnpaid->id]['can_modify']);

        $this->assertTrue($byId[$picClaimForLearner->id]['is_ongoing']);
        $this->assertFalse($byId[$picClaimForLearner->id]['can_modify']);
    }

    public function test_documentation_photo_stream_enforces_enrollment_authorization_and_validates_index(): void
    {
        Storage::fake('public');

        $admin = $this->createAdmin();
        $enrolledLearner = $this->createParticipant('DOC1');
        $otherLearner = $this->createParticipant('DOC2');

        $imagePath = UploadedFile::fake()->image('session1.jpg', 320, 200)->store('attachments/classes/photos', 'public');

        [, $class] = $this->createProgramAndClass($admin, [
            'documentation_photos' => [
                ['photo_number' => 1, 'file_name' => 'session1.jpg', 'file_path' => $imagePath],
                ['photo_number' => 2, 'file_name' => 'traversal.jpg', 'file_path' => '../.env'],
            ],
        ]);
        $this->enrollParticipant($enrolledLearner, $class);

        Sanctum::actingAs($enrolledLearner);

        $this->getJson('/api/portal/learner?year=all')
            ->assertOk()
            ->assertJsonPath('documentationPhotos.0.stream_url', "/portal/classes/{$class->id}/photos/0");

        $this->get("/api/portal/classes/{$class->id}/photos/0")->assertOk();
        $this->get("/api/portal/classes/{$class->id}/photos/1")->assertStatus(422);
        $this->get("/api/portal/classes/{$class->id}/photos/9")->assertNotFound();

        Sanctum::actingAs($otherLearner);
        $this->get("/api/portal/classes/{$class->id}/photos/0")->assertForbidden();
    }

    public function test_learner_portal_filters_records_by_fiscal_year_parameter(): void
    {
        $admin = $this->createAdmin();
        $learner = $this->createParticipant('FY');

        [, $class2025] = $this->createProgramAndClass($admin, [
            'start_date' => '2025-08-10',
            'end_date' => '2025-08-11',
        ], ['year' => 2025]);
        $this->enrollParticipant($learner, $class2025);

        [, $class2026] = $this->createProgramAndClass($admin, [
            'start_date' => '2026-08-10',
            'end_date' => '2026-08-11',
        ], ['year' => 2026]);
        $this->enrollParticipant($learner, $class2026);

        Sanctum::actingAs($learner);

        $this->getJson('/api/portal/learner?year=2025')
            ->assertOk()
            ->assertJsonCount(1, 'enrolledClasses')
            ->assertJsonPath('enrolledClasses.0.class_code', $class2025->class_code);

        $this->getJson('/api/portal/learner?year=2026')
            ->assertOk()
            ->assertJsonCount(1, 'enrolledClasses')
            ->assertJsonPath('enrolledClasses.0.class_code', $class2026->class_code);

        $this->getJson('/api/portal/learner?year=all')
            ->assertOk()
            ->assertJsonCount(2, 'enrolledClasses');
    }
}
