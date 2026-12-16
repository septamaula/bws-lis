<?php

namespace Tests\Feature;

use App\Models\ClassEnrollment;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransactionBudgetClaimFlowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_bulky_and_per_employee_multi_termin_payments_allow_over_budget_and_enforce_multi_approval(): void
    {
        Storage::fake('public');

        $superAdmin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        $maker = User::where('role_name', 'HC Training (Maker)')->firstOrFail();
        $checker1 = User::where('role_name', 'HC Learning Head (Checker)')->firstOrFail();

        // 1. Setup Program with Bulky Facilitator Fee (10M) + 2 employees with Hotel budgets (1.5M and 2M) as Admin
        Sanctum::actingAs($superAdmin);
        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'PRG-CLM-01',
            'title' => 'Multi-Termin & Multi-Approval Test Program',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'budget_fee_facilitator' => 10000000,
            'is_submit' => true,
        ])->assertStatus(201);

        $programId = $resProg->json('program.id');

        $resClass = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch Claim Test',
            'method' => 'In-Classroom',
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-02',
            'location_or_url' => 'BWS LC',
            'max_quota' => 10,
            'enrolled_participants' => [
                ['nik' => 'CLM-001', 'name' => 'Karyawan Claim Satu', 'position' => 'Staff'],
                ['nik' => 'CLM-002', 'name' => 'Karyawan Claim Dua', 'position' => 'Staff'],
            ],
        ])->assertStatus(201);

        $classId = $resClass->json('class.id');
        $enrollIds = ClassEnrollment::where('training_class_id', $classId)->orderBy('id')->pluck('id')->all();

        $this->putJson("/api/programs/{$programId}/employee-budgets", [
            'rows' => [
                ['class_enrollment_id' => $enrollIds[0], 'budgets' => ['budget_hotel' => 1500000]],
                ['class_enrollment_id' => $enrollIds[1], 'budgets' => ['budget_hotel' => 2000000]],
            ],
        ])->assertOk();

        // 2. Switch to Maker & verify per-termin validation (missing proof file or notes -> 422)
        Sanctum::actingAs($maker);
        $this->post('/api/transactions', [
            'claim_scope' => 'BULKY',
            'training_program_id' => $programId,
            'claim_lines' => json_encode([
                ['budget_key' => 'budget_fee_facilitator', 'term_label' => 'DP (Down Payment)', 'notes' => 'DP 40%', 'amount' => 4000000, 'file_index' => 0],
            ]),
        ])->assertStatus(422);

        $this->post('/api/transactions', [
            'claim_scope' => 'BULKY',
            'training_program_id' => $programId,
            'claim_lines' => json_encode([
                ['budget_key' => 'budget_fee_facilitator', 'term_label' => 'DP (Down Payment)', 'notes' => '', 'amount' => 4000000, 'file_index' => 0],
            ]),
            'termin_files' => [
                UploadedFile::fake()->create('dp_only.pdf', 100, 'application/pdf'),
            ],
        ])->assertStatus(422);

        // 3. Submit Multi-Termin BULKY payment (DP 4M + Pelunasan 7M on 10M Pagu -> cumulative over-budget -1M)
        $resBulkyMulti = $this->post('/api/transactions', [
            'claim_scope' => 'BULKY',
            'training_program_id' => $programId,
            'claim_lines' => json_encode([
                [
                    'budget_key' => 'budget_fee_facilitator',
                    'term_label' => 'DP (Down Payment)',
                    'notes' => 'Termin DP 40% Kontrak Fasilitator',
                    'amount' => 4000000,
                    'file_index' => 0,
                ],
                [
                    'budget_key' => 'budget_fee_facilitator',
                    'term_label' => 'Pelunasan (Full Payment)',
                    'notes' => 'Termin Pelunasan Fasilitator Over Budget 1M',
                    'amount' => 7000000,
                    'file_index' => 1,
                ],
            ]),
            'termin_files' => [
                UploadedFile::fake()->create('kwitansi_dp.pdf', 120, 'application/pdf'),
                UploadedFile::fake()->create('kwitansi_pelunasan.pdf', 140, 'application/pdf'),
            ],
        ]);
        $resBulkyMulti->assertStatus(201)
            ->assertJsonPath('transaction.claim_scope', 'BULKY')
            ->assertJsonPath('transaction.current_step_order', 1)
            ->assertJsonCount(2, 'transaction.claim_lines');

        $trx1Id = $resBulkyMulti->json('transaction.id');
        $this->assertEquals(11000000.0, (float) $resBulkyMulti->json('transaction.amount'));
        $this->assertEquals(6000000.0, (float) $resBulkyMulti->json('transaction.claim_lines.0.remaining_after'));
        $this->assertEquals(4000000.0, (float) $resBulkyMulti->json('transaction.claim_lines.1.already_claimed_before'));
        $this->assertEquals(-1000000.0, (float) $resBulkyMulti->json('transaction.claim_lines.1.remaining_after'));
        $this->assertEquals(1000000.0, (float) $resBulkyMulti->json('transaction.claim_lines.1.over_budget_amount'));

        // Verify per-termin proof downloads both succeed
        $this->get("/api/transactions/{$trx1Id}/receipt?line_index=0")->assertOk();
        $this->get("/api/transactions/{$trx1Id}/receipt?line_index=1")->assertOk();

        // 4. Per-Employee Hotel Claim exceeding 1.5M ceiling by 500k (2M total) -> ALLOWED (201)
        $resEmpOver = $this->post('/api/transactions', [
            'claim_scope' => 'EMPLOYEE',
            'training_program_id' => $programId,
            'training_class_id' => $classId,
            'class_enrollment_id' => $enrollIds[0],
            'claim_lines' => json_encode([
                [
                    'budget_key' => 'budget_hotel',
                    'term_label' => 'Reimburse',
                    'notes' => 'Reimburse Hotel Karyawan 1 Over Budget 500rb',
                    'amount' => 2000000,
                    'file_index' => 0,
                ],
            ]),
            'termin_files' => [
                UploadedFile::fake()->create('hotel_over.pdf', 80, 'application/pdf'),
            ],
        ])->assertStatus(201)->assertJsonPath('transaction.claim_scope', 'EMPLOYEE');
        $empTrxId = $resEmpOver->json('transaction.id');
        $this->assertEquals(-500000.0, (float) $resEmpOver->json('transaction.claim_lines.0.remaining_after'));

        // Claimable endpoint returns previous_termins, flow_steps, and signed -1M bulky variance
        $resPreSummary = $this->getJson("/api/transactions/claimable?program_id={$programId}")->assertOk();
        $this->assertEquals(-1000000.0, (float) $resPreSummary->json('claimable.totals.bulky_remaining'));
        $this->assertGreaterThanOrEqual(2, count($resPreSummary->json('flow_steps')));
        $feeRow = collect($resPreSummary->json('claimable.bulky_claims'))->firstWhere('key', 'budget_fee_facilitator');
        $this->assertCount(2, $feeRow['previous_termins']);

        // 5. Multi-Approval Governance:
        // Maker cannot self-approve (403)
        $this->postJson("/api/transactions/{$trx1Id}/workflow-action", [
            'decision' => 'APPROVE',
            'notes' => 'Self approval attempt',
        ])->assertStatus(403);

        // Show detail endpoint returns flow_steps & approval_histories
        $this->getJson("/api/transactions/{$trx1Id}")
            ->assertOk()
            ->assertJsonCount(2, 'transaction.claim_lines')
            ->assertJsonCount(1, 'approval_histories');

        // Stage 1: Checker 1 approves -> status remains PENDING_APPROVAL, current_step_order = 2
        Sanctum::actingAs($checker1);
        $this->postJson("/api/transactions/{$trx1Id}/workflow-action", [
            'decision' => 'APPROVE',
            'notes' => 'Bukti DP dan pelunasan sesuai.',
        ])->assertOk()
            ->assertJsonPath('transaction.status', 'PENDING_APPROVAL')
            ->assertJsonPath('transaction.current_step_order', 2);

        // Checker 1 cannot approve Stage 2 (role is Super Admin) -> 403
        $this->postJson("/api/transactions/{$trx1Id}/workflow-action", [
            'decision' => 'APPROVE',
            'notes' => 'Skip stage 2 attempt',
        ])->assertStatus(403);

        // Stage 1 approve on empTrx too
        $this->postJson("/api/transactions/{$empTrxId}/workflow-action", [
            'decision' => 'APPROVE',
            'notes' => 'Kwitansi hotel valid.',
        ])->assertOk()->assertJsonPath('transaction.current_step_order', 2);

        // Stage 2: Super Admin final approves both -> APPROVED, realization updates to 13M
        Sanctum::actingAs($superAdmin);
        $resFinal1 = $this->postJson("/api/transactions/{$trx1Id}/workflow-action", [
            'decision' => 'APPROVE',
            'notes' => 'Otorisasi final cair.',
        ])->assertOk()
            ->assertJsonPath('transaction.status', 'APPROVED');
        $this->assertCount(3, $resFinal1->json('approval_histories')); // SUBMITTED + Stage 1 + Stage 2

        $this->postJson("/api/transactions/{$empTrxId}/workflow-action", [
            'decision' => 'APPROVE',
            'notes' => 'Otorisasi final reimburse.',
        ])->assertOk()->assertJsonPath('transaction.status', 'APPROVED');

        $program = TrainingProgram::findOrFail($programId);
        $this->assertEquals(13000000.0, (float) $program->realization_amount);
    }

    public function test_transaction_save_as_draft_edit_and_explicit_submit_for_approval(): void
    {
        Storage::fake('public');

        $superAdmin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        $maker = User::where('role_name', 'HC Training (Maker)')->firstOrFail();
        $checker1 = User::where('role_name', 'HC Learning Head (Checker)')->firstOrFail();

        Sanctum::actingAs($superAdmin);
        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'PRG-DRF-01',
            'title' => 'Draft & Edit Transaction Test Program',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'budget_meals' => 5000000,
            'is_submit' => true,
        ])->assertStatus(201);
        $programId = $resProg->json('program.id');

        // 1. Maker saves as DRAFT (is_submit = 0)
        Sanctum::actingAs($maker);
        $resDraft = $this->post('/api/transactions', [
            'claim_scope' => 'BULKY',
            'training_program_id' => $programId,
            'is_submit' => '0',
            'claim_lines' => json_encode([
                [
                    'budget_key' => 'budget_meals',
                    'term_label' => 'DP (Down Payment)',
                    'notes' => 'DP Katering 2jt',
                    'amount' => 2000000,
                    'file_index' => 0,
                ],
            ]),
            'termin_files' => [
                UploadedFile::fake()->create('dp_catering.pdf', 90, 'application/pdf'),
            ],
        ]);
        $resDraft->assertStatus(201)
            ->assertJsonPath('transaction.status', 'DRAFT')
            ->assertJsonPath('transaction.approval_status_badge', 'Draft (Belum Diajukan)');

        $trxId = $resDraft->json('transaction.id');
        $existingPath = $resDraft->json('transaction.claim_lines.0.receipt_file_path');

        // Draft MUST NOT deduct claimable balance or allow checker approval while DRAFT, and must surface in draft_transactions
        $resSummaryDraft = $this->getJson("/api/transactions/claimable?program_id={$programId}")->assertOk();
        $this->assertEquals(5000000.0, (float) $resSummaryDraft->json('claimable.totals.bulky_remaining'));
        $this->assertCount(1, $resSummaryDraft->json('claimable.draft_transactions'));
        $this->assertEquals($trxId, $resSummaryDraft->json('claimable.draft_transactions.0.id'));

        Sanctum::actingAs($checker1);
        $this->postJson("/api/transactions/{$trxId}/workflow-action", [
            'decision' => 'APPROVE',
            'notes' => 'Cannot approve draft',
        ])->assertStatus(422);

        // 2. Maker edits Draft keeping existing file on Termin 1 & adding Termin 2, staying DRAFT
        Sanctum::actingAs($maker);
        $resEditDraft = $this->post("/api/transactions/{$trxId}", [
            '_method' => 'PUT',
            'claim_scope' => 'BULKY',
            'training_program_id' => $programId,
            'is_submit' => '0',
            'claim_lines' => json_encode([
                [
                    'budget_key' => 'budget_meals',
                    'term_label' => 'DP (Down Payment)',
                    'notes' => 'DP Katering 2jt (Revisi catatan)',
                    'amount' => 2000000,
                    'existing_file_path' => $existingPath,
                    'existing_file_name' => 'dp_catering.pdf',
                ],
                [
                    'budget_key' => 'budget_meals',
                    'term_label' => 'Pelunasan (Full Payment)',
                    'notes' => 'Pelunasan Katering 3jt',
                    'amount' => 3000000,
                    'file_index' => 0,
                ],
            ]),
            'termin_files' => [
                UploadedFile::fake()->create('lunas_catering.pdf', 110, 'application/pdf'),
            ],
        ]);
        $resEditDraft->assertOk()
            ->assertJsonPath('transaction.status', 'DRAFT')
            ->assertJsonCount(2, 'transaction.claim_lines');
        $this->assertEquals(5000000.0, (float) $resEditDraft->json('transaction.amount'));

        // 3. Explicit Submit for Approval (Ajukan Approval) -> enters PENDING_APPROVAL + deducts claimable + logs history
        $resSubmit = $this->postJson("/api/transactions/{$trxId}/submit")
            ->assertOk()
            ->assertJsonPath('transaction.status', 'PENDING_APPROVAL')
            ->assertJsonPath('transaction.current_step_order', 1);
        $this->assertCount(1, $resSubmit->json('approval_histories'));

        $resSummaryAfter = $this->getJson("/api/transactions/claimable?program_id={$programId}")->assertOk();
        $this->assertEquals(0.0, (float) $resSummaryAfter->json('claimable.totals.bulky_remaining'));
        $this->assertCount(0, $resSummaryAfter->json('claimable.draft_transactions'));
    }

    public function test_multi_employee_claim_across_batches_tracks_independent_budgets(): void
    {
        Storage::fake('public');

        $superAdmin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        $maker = User::where('role_name', 'HC Training (Maker)')->firstOrFail();
        $checker1 = User::where('role_name', 'HC Learning Head (Checker)')->firstOrFail();

        Sanctum::actingAs($superAdmin);
        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'PRG-MEMP-01',
            'title' => 'Multi-Employee Claim Across Batches Test',
            'category' => 'Operasional Perbankan',
            'year' => 2026,
            'is_submit' => true,
        ])->assertStatus(201);

        $programId = $resProg->json('program.id');

        $classA = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch Alpha',
            'method' => 'In-Classroom',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-02',
            'location_or_url' => 'BWS LC',
            'max_quota' => 10,
            'enrolled_participants' => [
                ['nik' => 'MEMP-001', 'name' => 'Karyawan Multi Satu', 'position' => 'Analyst'],
            ],
        ])->assertStatus(201)->json('class.id');

        $classB = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch Beta',
            'method' => 'In-Classroom',
            'start_date' => '2026-11-05',
            'end_date' => '2026-11-06',
            'location_or_url' => 'BWS LC',
            'max_quota' => 10,
            'enrolled_participants' => [
                ['nik' => 'MEMP-002', 'name' => 'Karyawan Multi Dua', 'position' => 'Manager'],
            ],
        ])->assertStatus(201)->json('class.id');

        $enrollA = ClassEnrollment::where('training_class_id', $classA)->firstOrFail()->id;
        $enrollB = ClassEnrollment::where('training_class_id', $classB)->firstOrFail()->id;

        $this->putJson("/api/programs/{$programId}/employee-budgets", [
            'rows' => [
                ['class_enrollment_id' => $enrollA, 'budgets' => ['budget_meals' => 500000]],
                ['class_enrollment_id' => $enrollB, 'budgets' => ['budget_meals' => 800000]],
            ],
        ])->assertOk();

        // Maker submits one EMPLOYEE transaction covering BOTH employees from different batches
        Sanctum::actingAs($maker);
        $resDraft = $this->post('/api/transactions', [
            'claim_scope' => 'EMPLOYEE',
            'training_program_id' => $programId,
            'is_submit' => '0',
            'claim_lines' => json_encode([
                [
                    'budget_key' => 'budget_meals',
                    'class_enrollment_id' => $enrollA,
                    'training_class_id' => $classA,
                    'term_label' => 'Reimburse',
                    'notes' => 'Reimburse makan Karyawan 1',
                    'amount' => 300000,
                    'file_index' => 0,
                ],
                [
                    'budget_key' => 'budget_meals',
                    'class_enrollment_id' => $enrollB,
                    'training_class_id' => $classB,
                    'term_label' => 'Pembayaran Penuh',
                    'notes' => 'Reimburse makan Karyawan 2 (over 100k)',
                    'amount' => 900000,
                    'file_index' => 1,
                ],
            ]),
            'termin_files' => [
                UploadedFile::fake()->create('emp1_meals.pdf', 80, 'application/pdf'),
                UploadedFile::fake()->create('emp2_meals.pdf', 85, 'application/pdf'),
            ],
        ]);

        $resDraft->assertStatus(201)
            ->assertJsonPath('transaction.status', 'DRAFT')
            ->assertJsonPath('transaction.training_class_id', null)
            ->assertJsonPath('transaction.class_enrollment_id', null)
            ->assertJsonPath('transaction.claim_lines.0.class_enrollment_id', $enrollA)
            ->assertJsonPath('transaction.claim_lines.0.participant_name', 'Karyawan Multi Satu')
            ->assertJsonPath('transaction.claim_lines.1.class_enrollment_id', $enrollB)
            ->assertJsonPath('transaction.claim_lines.1.participant_name', 'Karyawan Multi Dua');

        $this->assertEquals(1200000.0, (float) $resDraft->json('transaction.amount'));
        $this->assertEquals(100000.0, (float) $resDraft->json('transaction.claim_lines.1.over_budget_amount'));

        $trxId = $resDraft->json('transaction.id');

        // Explicit Submit -> PENDING_APPROVAL and independent claimable deduction
        $this->postJson("/api/transactions/{$trxId}/submit")
            ->assertOk()
            ->assertJsonPath('transaction.status', 'PENDING_APPROVAL');

        $summary = $this->getJson("/api/transactions/claimable?program_id={$programId}")
            ->assertOk()
            ->json('claimable');

        $allEnrolls = collect($summary['employee_classes'])->flatMap(fn ($c) => $c['enrollments']);
        $sumA = $allEnrolls->firstWhere('class_enrollment_id', $enrollA);
        $sumB = $allEnrolls->firstWhere('class_enrollment_id', $enrollB);
        $this->assertEquals(300000.0, (float) $sumA['total_claimed']);
        $this->assertEquals(200000.0, (float) $sumA['total_remaining']);
        $this->assertEquals(900000.0, (float) $sumB['total_claimed']);
        $this->assertEquals(-100000.0, (float) $sumB['total_remaining']);

        // Stage 1 + Stage 2 Approval -> APPROVED + realization = 1,200,000
        Sanctum::actingAs($checker1);
        $this->postJson("/api/transactions/{$trxId}/workflow-action", [
            'decision' => 'APPROVE',
            'notes' => 'Stage 1 OK',
        ])->assertOk()->assertJsonPath('transaction.current_step_order', 2);

        Sanctum::actingAs($superAdmin);
        $this->postJson("/api/transactions/{$trxId}/workflow-action", [
            'decision' => 'APPROVE',
            'notes' => 'Final OK',
        ])->assertOk()->assertJsonPath('transaction.status', 'APPROVED');

        $this->assertEquals(1200000.0, (float) TrainingProgram::findOrFail($programId)->realization_amount);
    }
}
