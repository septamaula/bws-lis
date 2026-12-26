<?php

namespace Tests\Feature;

use App\Models\ApprovalFlowStep;
use App\Models\ApprovalModule;
use App\Models\FinancialTransaction;
use App\Models\Memo;
use App\Models\TnaProposal;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityBatch1Test extends TestCase
{
    use DatabaseTransactions;

    public function test_demo_users_is_disabled_when_flag_is_false_or_in_production(): void
    {
        config(['app.demo_auth_enabled' => false]);
        $this->getJson('/api/demo-users')->assertNotFound();

        config(['app.demo_auth_enabled' => true]);
        $this->getJson('/api/demo-users')
            ->assertOk()
            ->assertJsonStructure(['demoUsers']);

        $originalEnv = app()->environment();
        app()->detectEnvironment(fn () => 'production');
        try {
            $this->getJson('/api/demo-users')->assertNotFound();
        } finally {
            app()->detectEnvironment(fn () => $originalEnv);
        }
    }

    public function test_switch_role_is_disabled_when_flag_is_false_or_in_production(): void
    {
        $employee = User::where('role_name', 'Employee')->first()
            ?? User::where('role_name', '!=', 'Super Admin')->firstOrFail();

        Sanctum::actingAs($employee);

        config(['app.demo_auth_enabled' => false]);
        $this->postJson('/api/auth/switch-role', ['role_name' => 'Super Admin'])
            ->assertNotFound();

        config(['app.demo_auth_enabled' => true]);
        $originalEnv = app()->environment();
        app()->detectEnvironment(fn () => 'production');
        try {
            $this->postJson('/api/auth/switch-role', ['role_name' => 'Super Admin'])
                ->assertNotFound();
        } finally {
            app()->detectEnvironment(fn () => $originalEnv);
        }

        $this->postJson('/api/auth/switch-role', ['role_name' => 'Super Admin'])
            ->assertOk()
            ->assertJsonPath('user.role_name', 'Super Admin')
            ->assertJsonStructure(['token', 'user']);
    }

    public function test_document_downloads_require_sanctum_authentication(): void
    {
        Storage::fake('public');

        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();

        Storage::disk('public')->put('tna_attachments/sample.pdf', '%PDF-1.4 tna');
        $tna = TnaProposal::create([
            'proposal_code' => 'TNA-SEC-01',
            'year' => 2026,
            'department' => 'Human Capital',
            'proposed_by' => $admin->id,
            'minimum_regulator_investment' => 100000000,
            'status' => 'APPROVED',
            'tna_status' => 'Aktif',
            'attachment_path' => 'tna_attachments/sample.pdf',
            'attachment_name' => 'sample.pdf',
        ]);

        Storage::disk('public')->put('programs/approval.pdf', '%PDF-1.4 program');
        $program = TrainingProgram::create([
            'program_code' => 'PRG-SEC-01',
            'title' => 'Security Download Test Program',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'status' => 'APPROVED',
            'created_by' => $admin->id,
            'approval_doc_path' => 'programs/approval.pdf',
            'approval_doc_name' => 'approval.pdf',
        ]);

        Storage::disk('public')->put('memos/memo.pdf', '%PDF-1.4 memo');
        $memo = Memo::create([
            'category' => 'INTERNAL',
            'memo_date' => '2026-12-01',
            'memo_number' => 'MEMO-SEC-01',
            'pic' => 'Admin',
            'receiver' => 'HC',
            'subject' => 'Security Test Memo',
            'document_name' => 'memo.pdf',
            'document_path' => 'memos/memo.pdf',
            'created_by' => $admin->id,
        ]);

        $this->getJson("/api/tna/{$tna->id}/attachment")->assertUnauthorized();
        $this->getJson("/api/programs/{$program->id}/document")->assertUnauthorized();
        $this->getJson("/api/memos/{$memo->id}/document")->assertUnauthorized();

        Sanctum::actingAs($admin);

        $this->get("/api/tna/{$tna->id}/attachment")->assertOk();
        $this->get("/api/programs/{$program->id}/document")->assertOk();
        $this->get("/api/memos/{$memo->id}/document")->assertOk();
    }

    public function test_class_upload_attachment_enforces_strict_extension_and_mime_whitelist(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $blockedFiles = [
            UploadedFile::fake()->create('shell.php', 10, 'application/x-php'),
            UploadedFile::fake()->create('shell.phtml', 10, 'text/html'),
            UploadedFile::fake()->create('page.html', 10, 'text/html'),
            UploadedFile::fake()->create('page.htm', 10, 'text/html'),
            UploadedFile::fake()->create('vector.svg', 10, 'image/svg+xml'),
            UploadedFile::fake()->create('script.js', 10, 'application/javascript'),
            UploadedFile::fake()->create('payload.exe', 10, 'application/x-msdownload'),
        ];

        foreach ($blockedFiles as $badFile) {
            $this->postJson('/api/classes/upload-attachment', [
                'file' => $badFile,
                'type' => 'document',
            ])->assertStatus(422);
        }

        // Valid document upload succeeds
        $validPdf = UploadedFile::fake()->create('materi.pdf', 50, 'application/pdf');
        $resPdf = $this->postJson('/api/classes/upload-attachment', [
            'file' => $validPdf,
            'type' => 'document',
        ])->assertOk();
        $this->assertStringEndsWith('.pdf', $resPdf->json('file_path'));
        Storage::disk('private')->assertExists($resPdf->json('file_path'));
        Storage::disk('public')->assertMissing($resPdf->json('file_path'));

        // Valid photo upload succeeds, PDF rejected for type=photo
        $validPng = UploadedFile::fake()->image('dokumentasi.png', 100, 100);
        $this->postJson('/api/classes/upload-attachment', [
            'file' => $validPng,
            'type' => 'photo',
        ])->assertOk();

        $this->postJson('/api/classes/upload-attachment', [
            'file' => UploadedFile::fake()->create('not_a_photo.pdf', 50, 'application/pdf'),
            'type' => 'photo',
        ])->assertStatus(422);
    }

    public function test_transaction_approval_fails_closed_when_flow_steps_are_missing(): void
    {
        $maker = User::where('role_name', 'HC Training (Maker)')->firstOrFail();
        $checker = User::where('role_name', 'HC Learning Head (Checker)')->firstOrFail();

        $trx = FinancialTransaction::create([
            'trx_number' => 'TRX-SEC-001',
            'category' => 'OPERATIONAL',
            'amount' => 500000,
            'description' => 'Fail-closed test transaction',
            'status' => 'PENDING_APPROVAL',
            'current_step_order' => 1,
            'maker_id' => $maker->id,
        ]);

        // Ensure transaction approval module has no active flow steps
        $mod = ApprovalModule::where('module_code', 'transaction')->first();
        $this->assertNotNull($mod, 'Approval module "transaction" must exist in test DB.');
        ApprovalFlowStep::where('module_id', $mod->id)->update(['is_active' => false]);

        Sanctum::actingAs($checker);
        $this->postJson("/api/transactions/{$trx->id}/approve", [
            'decision' => 'APPROVE',
            'notes' => 'Should fail closed',
        ])->assertStatus(422);

        $trx->refresh();
        $this->assertSame('PENDING_APPROVAL', $trx->status);

        // Now test step_order mismatch (flow step exists for step 1, trx is at step 99)
        $step = ApprovalFlowStep::where('module_id', $mod->id)->orderBy('step_order')->first();
        if ($step) {
            $step->update(['is_active' => true, 'role_name' => $checker->role_name]);
        } else {
            ApprovalFlowStep::create([
                'module_id' => $mod->id,
                'step_order' => 1,
                'step_name' => 'Checker Step',
                'role_name' => $checker->role_name,
                'is_active' => true,
            ]);
        }

        $trx->update(['current_step_order' => 99]);
        $this->postJson("/api/transactions/{$trx->id}/approve", [
            'decision' => 'APPROVE',
            'notes' => 'Missing step order should fail closed',
        ])->assertStatus(422);

        $trx->refresh();
        $this->assertSame('PENDING_APPROVAL', $trx->status);

        // Positive case: valid active step matching checker role succeeds
        $trx->update(['current_step_order' => 1]);
        $this->postJson("/api/transactions/{$trx->id}/approve", [
            'decision' => 'APPROVE',
            'notes' => 'Valid step approval',
        ])->assertOk();
    }
}
