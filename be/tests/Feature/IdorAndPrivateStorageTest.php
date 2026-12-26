<?php

namespace Tests\Feature;

use App\Models\ClassEnrollment;
use App\Models\FinancialTransaction;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Models\TrainingTask;
use App\Models\User;
use App\Models\UserLevel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IdorAndPrivateStorageTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Storage::fake('public');
    }

    public function test_emp_b_cannot_access_emp_a_transaction_receipt_task_or_class_attachment(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        $program = TrainingProgram::firstOrFail();
        $empLevel = UserLevel::where('is_admin', false)->where('can_access_superapp', false)->first();

        $empA = User::factory()->create([
            'name' => 'Employee A',
            'nik' => 'NIK-IDOR-A',
            'email' => 'empa.idor@bws.co.id',
            'role_name' => 'Employee / Participant',
            'level_id' => $empLevel?->level_id,
            'can_access_superapp' => false,
            'can_access_employee_portal' => true,
        ]);

        $empB = User::factory()->create([
            'name' => 'Employee B',
            'nik' => 'NIK-IDOR-B',
            'email' => 'empb.idor@bws.co.id',
            'role_name' => 'Employee / Participant',
            'level_id' => $empLevel?->level_id,
            'can_access_superapp' => false,
            'can_access_employee_portal' => true,
        ]);

        $facilitator = User::factory()->create([
            'name' => 'Facilitator User',
            'nik' => 'NIK-IDOR-FAC',
            'email' => 'fac.idor@bws.co.id',
            'role_name' => 'Facilitator',
            'level_id' => $empLevel?->level_id,
            'can_access_superapp' => false,
            'can_access_employee_portal' => true,
        ]);

        $superappNoPerm = User::factory()->create([
            'name' => 'Limited Superapp User',
            'nik' => 'NIK-IDOR-LIM',
            'email' => 'lim.idor@bws.co.id',
            'role_name' => 'Viewer Limited',
            'level_id' => null,
            'can_access_superapp' => true,
            'can_access_employee_portal' => true,
        ]);

        $attachmentPath = 'attachments/classes/docs/idor_secret_material.pdf';
        Storage::disk('private')->put($attachmentPath, '%PDF-1.4 secret class material');

        $class = TrainingClass::create([
            'program_id' => $program->id,
            'class_code' => 'CLS-IDOR-01',
            'batch_name' => 'Batch IDOR 1',
            'method' => 'In-Classroom',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-02',
            'location_or_url' => 'BWS Learning Center',
            'max_quota' => 20,
            'facilitator_id' => $facilitator->id,
            'maker_id' => $admin->id,
            'dual_control_status' => 'APPROVED',
            'documents' => [
                [
                    'file_name' => 'idor_secret_material.pdf',
                    'file_path' => $attachmentPath,
                ],
            ],
        ]);

        $enrollmentA = ClassEnrollment::create([
            'training_class_id' => $class->id,
            'user_id' => $empA->id,
            'nik' => $empA->nik,
            'participant_name' => $empA->name,
            'attendance_status' => 'REGISTERED',
        ]);

        $receiptPath = 'attachments/transactions/idor_receipt_a.pdf';
        Storage::disk('private')->put($receiptPath, '%PDF-1.4 secret receipt empA');

        $trxA = FinancialTransaction::create([
            'trx_number' => 'TRX-IDOR-0001',
            'training_class_id' => $class->id,
            'training_program_id' => $program->id,
            'claim_scope' => 'GENERAL',
            'class_enrollment_id' => $enrollmentA->id,
            'category' => 'Reimbursement',
            'description' => 'Transport Emp A',
            'amount' => 150000,
            'maker_id' => $empA->id,
            'status' => 'PENDING_APPROVAL',
            'receipt_file_path' => $receiptPath,
            'receipt_file_name' => 'idor_receipt_a.pdf',
        ]);

        $taskFilePath = 'attachments/tasks/idor_task_a.pdf';
        Storage::disk('private')->put($taskFilePath, '%PDF-1.4 secret task empA');

        $taskA = TrainingTask::create([
            'task_code' => 'TSK-IDOR-0001',
            'training_class_id' => $class->id,
            'class_enrollment_id' => $enrollmentA->id,
            'user_id' => $empA->id,
            'participant_name' => $empA->name,
            'participant_nik' => $empA->nik,
            'title' => 'Action Plan Emp A',
            'file_path' => $taskFilePath,
            'file_name' => 'idor_task_a.pdf',
            'status' => 'SUBMITTED',
            'created_by' => $empA->id,
        ]);

        // --- empB (unrelated employee) MUST be rejected with 403 ---
        Sanctum::actingAs($empB);
        $this->getJson("/api/transactions/{$trxA->id}/receipt")->assertForbidden();
        $this->getJson("/api/tasks/{$taskA->id}/file")->assertForbidden();
        $this->getJson('/api/classes/attachment/download?path='.urlencode($attachmentPath))->assertForbidden();

        // --- Superapp user without transaction/* permission or ownership MUST get 403 on showTransaction ---
        Sanctum::actingAs($superappNoPerm);
        $this->getJson("/api/transactions/{$trxA->id}")->assertForbidden();
        $this->getJson("/api/transactions/{$trxA->id}/receipt")->assertForbidden();

        // --- empA (owner / enrolled participant) MUST get 200 ---
        Sanctum::actingAs($empA);
        $this->get("/api/transactions/{$trxA->id}/receipt")->assertOk();
        $this->get("/api/tasks/{$taskA->id}/file")->assertOk();
        $this->get('/api/classes/attachment/download?path='.urlencode($attachmentPath))->assertOk();

        // --- Facilitator of the class MUST get 200 on task file & class attachment ---
        Sanctum::actingAs($facilitator);
        $this->get("/api/tasks/{$taskA->id}/file")->assertOk();
        $this->get('/api/classes/attachment/download?path='.urlencode($attachmentPath))->assertOk();

        // --- Super Admin MUST get 200 on everything ---
        Sanctum::actingAs($admin);
        $this->getJson("/api/transactions/{$trxA->id}")->assertOk();
        $this->get("/api/transactions/{$trxA->id}/receipt")->assertOk();
        $this->get("/api/tasks/{$taskA->id}/file")->assertOk();
        $this->get('/api/classes/attachment/download?path='.urlencode($attachmentPath))->assertOk();
    }

    public function test_unlinked_class_attachment_download_is_blocked_for_regular_employees(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        $emp = User::factory()->create([
            'role_name' => 'Employee / Participant',
            'can_access_superapp' => false,
            'can_access_employee_portal' => true,
        ]);

        $path = 'attachments/classes/docs/orphan_file.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 orphan');

        Sanctum::actingAs($emp);
        $this->getJson('/api/classes/attachment/download?path='.urlencode($path))->assertForbidden();

        Sanctum::actingAs($admin);
        $this->get('/api/classes/attachment/download?path='.urlencode($path))->assertOk();
    }

    public function test_new_uploads_are_stored_on_private_disk_not_public(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // Class attachment upload
        $classFile = UploadedFile::fake()->create('materi_privasi.pdf', 120, 'application/pdf');
        $uploadRes = $this->postJson('/api/classes/upload-attachment', [
            'file' => $classFile,
            'type' => 'document',
        ])->assertOk();

        $storedClassPath = $uploadRes->json('file_path');
        $this->assertNotEmpty($storedClassPath);
        Storage::disk('private')->assertExists($storedClassPath);
        Storage::disk('public')->assertMissing($storedClassPath);

        // Memo document upload
        $memoFile = UploadedFile::fake()->create('memo_rahasia.pdf', 80, 'application/pdf');
        $memoRes = $this->postJson('/api/memos', [
            'category' => 'INTERNAL',
            'memo_number' => 'MEMO/IDOR/2026/001',
            'memo_date' => '2026-12-20',
            'pic' => 'HC Learning',
            'subject' => 'Memo Uji Private Storage',
            'document' => $memoFile,
        ])->assertCreated();

        $memoPath = $memoRes->json('data.document_path') ?? $memoRes->json('memo.document_path');
        $this->assertNotEmpty($memoPath);
        Storage::disk('private')->assertExists($memoPath);
        Storage::disk('public')->assertMissing($memoPath);

        // Learner task submission upload
        $program = TrainingProgram::firstOrFail();
        $class = TrainingClass::create([
            'program_id' => $program->id,
            'class_code' => 'CLS-PRIV-01',
            'batch_name' => 'Batch Private 1',
            'method' => 'In-Classroom',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-02',
            'location_or_url' => 'BWS Learning Center',
            'max_quota' => 20,
            'maker_id' => $admin->id,
            'dual_control_status' => 'APPROVED',
        ]);

        $emp = User::factory()->create([
            'nik' => 'NIK-PRIV-01',
            'role_name' => 'Employee / Participant',
            'can_access_superapp' => false,
            'can_access_employee_portal' => true,
        ]);

        $enrollment = ClassEnrollment::create([
            'training_class_id' => $class->id,
            'user_id' => $emp->id,
            'nik' => $emp->nik,
            'participant_name' => $emp->name,
            'attendance_status' => 'REGISTERED',
        ]);

        Sanctum::actingAs($emp);
        $taskFile = UploadedFile::fake()->create('action_plan.pdf', 50, 'application/pdf');
        $this->postJson("/api/enrollments/{$enrollment->id}/submit-task", [
            'file' => $taskFile,
        ])->assertOk();

        $enrollment->refresh();
        $relativeTaskPath = ltrim(str_replace('/storage/', '', (string) $enrollment->task_submission_url), '/');
        Storage::disk('private')->assertExists($relativeTaskPath);
        Storage::disk('public')->assertMissing($relativeTaskPath);
    }

    public function test_legacy_public_disk_file_can_still_be_downloaded_via_authorized_controller(): void
    {
        $empA = User::factory()->create([
            'nik' => 'NIK-LEGACY-A',
            'role_name' => 'Employee / Participant',
            'can_access_superapp' => false,
            'can_access_employee_portal' => true,
        ]);

        $legacyPath = 'attachments/transactions/legacy_receipt.pdf';
        Storage::disk('public')->put($legacyPath, '%PDF-1.4 legacy receipt');

        $trx = FinancialTransaction::create([
            'trx_number' => 'TRX-LEGACY-0001',
            'claim_scope' => 'GENERAL',
            'category' => 'Reimbursement',
            'description' => 'Legacy receipt test',
            'amount' => 50000,
            'maker_id' => $empA->id,
            'status' => 'PENDING_APPROVAL',
            'receipt_file_path' => $legacyPath,
            'receipt_file_name' => 'legacy_receipt.pdf',
        ]);

        Sanctum::actingAs($empA);
        $this->get("/api/transactions/{$trx->id}/receipt")->assertOk();
    }
}
