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

    public function test_bulky_and_per_employee_claims_with_receipt_prevent_double_claim(): void
    {
        Storage::fake('public');

        $maker = User::where('email', 'admin@bws.co.id')->firstOrFail();
        $checker = User::where('id', '!=', $maker->id)->firstOrFail();
        Sanctum::actingAs($maker);

        // 1. Setup Program with Bulky Facilitator Fee (10M) + 2 employees with Hotel budgets (1.5M and 2M)
        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'PRG-CLM-01',
            'title' => 'Anti-Double-Claim Budget Test Program',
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

        // 2. Claim 6M of 10M Bulky Facilitator Fee with PDF receipt proof
        $resBulky1 = $this->post('/api/transactions', [
            'claim_scope' => 'BULKY',
            'training_program_id' => $programId,
            'description' => 'Pembayaran DP Fasilitator 60%',
            'claim_lines' => json_encode([
                ['budget_key' => 'budget_fee_facilitator', 'amount' => 6000000],
            ]),
            'receipt_file' => UploadedFile::fake()->create('kwitansi_dp.pdf', 120, 'application/pdf'),
        ]);
        $resBulky1->assertStatus(201)->assertJsonPath('transaction.claim_scope', 'BULKY');
        $trx1Id = $resBulky1->json('transaction.id');

        // 3. Double-claim guard: claiming 5M when only 4M remains (even while 6M is PENDING_APPROVAL) MUST FAIL
        $resDouble = $this->post('/api/transactions', [
            'claim_scope' => 'BULKY',
            'training_program_id' => $programId,
            'description' => 'Klaim Ganda Melebihi Sisa',
            'claim_lines' => json_encode([
                ['budget_key' => 'budget_fee_facilitator', 'amount' => 5000000],
            ]),
            'receipt_file' => UploadedFile::fake()->create('kwitansi_ganda.pdf', 100, 'application/pdf'),
        ]);
        $resDouble->assertStatus(422);

        // 4. Claim remaining 4M -> succeeds, Bulky remaining becomes 0
        $resBulky2 = $this->post('/api/transactions', [
            'claim_scope' => 'BULKY',
            'training_program_id' => $programId,
            'description' => 'Pelunasan Fasilitator 40%',
            'claim_lines' => json_encode([
                ['budget_key' => 'budget_fee_facilitator', 'amount' => 4000000],
            ]),
            'receipt_file' => UploadedFile::fake()->create('kwitansi_lunas.pdf', 100, 'application/pdf'),
        ])->assertStatus(201);
        $trx2Id = $resBulky2->json('transaction.id');

        // 5. Claim Per-Employee Hotel for Karyawan 1 (1.5M) -> succeeds; cannot claim again
        $resEmp1 = $this->post('/api/transactions', [
            'claim_scope' => 'EMPLOYEE',
            'training_program_id' => $programId,
            'training_class_id' => $classId,
            'class_enrollment_id' => $enrollIds[0],
            'description' => 'Reimburse Hotel Karyawan 1',
            'claim_lines' => json_encode([
                ['budget_key' => 'budget_hotel', 'amount' => 1500000],
            ]),
            'receipt_file' => UploadedFile::fake()->create('hotel_receipt.pdf', 80, 'application/pdf'),
        ]);
        $resEmp1->assertStatus(201)->assertJsonPath('transaction.claim_scope', 'EMPLOYEE');
        $empTrxId = $resEmp1->json('transaction.id');

        $this->post('/api/transactions', [
            'claim_scope' => 'EMPLOYEE',
            'training_program_id' => $programId,
            'training_class_id' => $classId,
            'class_enrollment_id' => $enrollIds[0],
            'description' => 'Klaim Hotel Karyawan 1 Kedua Kali',
            'claim_lines' => json_encode([
                ['budget_key' => 'budget_hotel', 'amount' => 100000],
            ]),
            'receipt_file' => UploadedFile::fake()->create('hotel_dup.pdf', 80, 'application/pdf'),
        ])->assertStatus(422);

        // Verify downloadable receipt endpoint
        $this->get("/api/transactions/{$trx1Id}/receipt")->assertOk();

        // 6. Checker rejects trx2 (4M) -> 4M becomes claimable again; Checker approves trx1 (6M) + empTrx (1.5M) -> realization = 7.5M
        Sanctum::actingAs($checker);
        $this->postJson("/api/transactions/{$trx2Id}/approve", ['decision' => 'REJECTED'])->assertOk();
        $this->postJson("/api/transactions/{$trx1Id}/approve", ['decision' => 'APPROVED'])->assertOk();
        $this->postJson("/api/transactions/{$empTrxId}/approve", ['decision' => 'APPROVED'])->assertOk();

        $resSummary = $this->getJson("/api/transactions/claimable?program_id={$programId}")->assertOk();
        $this->assertEquals(4000000.0, (float) $resSummary->json('claimable.totals.bulky_remaining'));
        $this->assertEquals(2000000.0, (float) $resSummary->json('claimable.totals.employee_remaining'));

        $program = TrainingProgram::findOrFail($programId);
        $this->assertEquals(7500000.0, (float) $program->realization_amount);
    }
}
