<?php

namespace Tests\Feature;

use App\Models\ClassEnrollment;
use App\Models\Facilitator;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\PaymentDetail;
use App\Models\PaymentForm;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentDetailsAndFormFlowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_end_to_end_bank_masters_create_payment_cf_approval1_and_pf_kadiv_final_approval(): void
    {
        Storage::fake('public');

        $superAdmin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        $picUser = User::where('role_name', 'HC Training (Maker)')->firstOrFail();
        $kadiv = User::where('role_name', 'HC Learning Head (Checker)')->firstOrFail();

        Sanctum::actingAs($superAdmin);

        // 1. Save Bank Account on Master Facilitator & Master Karyawan
        $resFac = $this->postJson('/api/facilitators', [
            'code' => 'FAC-PF-901',
            'name' => 'PT Mitra Pelatihan Jaya',
            'type' => 'External Vendor',
            'bank_name' => 'Bank Mandiri',
            'account_number' => '1234567890',
            'account_name' => 'PT Mitra Pelatihan Jaya',
            'is_active' => true,
        ])->assertStatus(201);

        $this->assertEquals('1234567890', $resFac->json('facilitator.account_number'));

        $this->postJson('/api/karyawan', [
            'nik' => 'PFEMP-001',
            'nama' => 'Peserta Split Satu',
            'email' => 'pfemp1@bws.co.id',
            'departemen' => 'Operations',
            'jabatan' => 'Staff',
            'kantor_cabang' => 'Kantor Pusat Sudirman',
            'st_kerja' => 'AKTIF',
            'bank_name' => 'Bank BWS',
            'account_number' => '888000111',
            'account_name' => 'Peserta Split Satu Rek',
        ])->assertStatus(201);

        $this->postJson('/api/karyawan', [
            'nik' => 'PFEMP-002',
            'nama' => 'Peserta Split Dua',
            'email' => 'pfemp2@bws.co.id',
            'departemen' => 'Operations',
            'jabatan' => 'Staff',
            'kantor_cabang' => 'Kantor Pusat Sudirman',
            'st_kerja' => 'AKTIF',
            'bank_name' => 'Bank BWS',
            'account_number' => '888000222',
            'account_name' => 'Peserta Split Dua Rek',
        ])->assertStatus(201);

        // 2. Create 2 Programs: Program A (PIC assigned to $picUser + Vendor configured in program budget) & Program B (unassigned)
        $resProgA = $this->postJson('/api/programs', [
            'program_code' => 'D26-PF-01',
            'title' => 'Program Payment Pipeline Test',
            'category' => 'Perbankan & Kredit',
            'year' => 2026,
            'facilitator' => 'PT Mitra Pelatihan Jaya',
            'budget_fee_facilitator' => 10000000,
            'budget_business_trip' => 2000000,
            'is_submit' => true,
        ])->assertStatus(201);
        $progAId = (int) $resProgA->json('program.id');

        $resProgB = $this->postJson('/api/programs', [
            'program_code' => 'D26-PF-UNASSIGNED',
            'title' => 'Unassigned Program',
            'category' => 'Perbankan & Kredit',
            'year' => 2026,
            'is_submit' => true,
        ])->assertStatus(201);
        $progBId = (int) $resProgB->json('program.id');

        $resClsA = $this->postJson('/api/classes', [
            'program_id' => $progAId,
            'batch_name' => 'Batch PF-1',
            'method' => 'In-Classroom',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-02',
            'location_or_url' => 'BWS LC',
            'max_quota' => 20,
            'pic_name' => $picUser->name,
            'pic_user_ids' => [$picUser->id],
            'enrolled_participants' => [
                ['nik' => 'PFEMP-001', 'name' => 'Peserta Split Satu', 'position' => 'Staff'],
                ['nik' => 'PFEMP-002', 'name' => 'Peserta Split Dua', 'position' => 'Staff'],
            ],
        ])->assertStatus(201);
        $classAId = (int) $resClsA->json('class.id');
        $classACode = $resClsA->json('class.class_code');
        $enrollIds = ClassEnrollment::where('training_class_id', $classAId)->orderBy('id')->pluck('id')->all();

        // 3. Verify PIC role scoping on GET /api/transactions/claimable
        Sanctum::actingAs($picUser);
        $resClaimPic = $this->getJson("/api/transactions/claimable?program_id={$progAId}&class_id={$classAId}")
            ->assertOk();

        $picProgIds = collect($resClaimPic->json('programs'))->pluck('id')->all();
        $this->assertContains($progAId, $picProgIds);
        $this->assertNotContains($progBId, $picProgIds);
        $this->assertTrue((bool) $resClaimPic->json('pic_scoped'));

        // Verify program_vendors returns the vendor configured on Program A
        $progVendors = collect($resClaimPic->json('claimable.program_vendors'));
        $this->assertTrue($progVendors->contains(fn ($v) => ($v['name'] ?? '') === 'PT Mitra Pelatihan Jaya'));

        // Verify Admin sees both programs
        Sanctum::actingAs($superAdmin);
        $resClaimAdmin = $this->getJson('/api/transactions/claimable')->assertOk();
        $adminProgIds = collect($resClaimAdmin->json('programs'))->pluck('id')->all();
        $this->assertContains($progAId, $adminProgIds);
        $this->assertContains($progBId, $adminProgIds);

        // 4. PIC submits Create Payment with Vendor tax line + Split Participants line
        Sanctum::actingAs($picUser);
        $proof1 = UploadedFile::fake()->create('invoice_vendor.pdf', 120, 'application/pdf');
        $proof2 = UploadedFile::fake()->create('bukti_split_peserta.pdf', 100, 'application/pdf');

        $claimLines = [
            [
                'budget_key' => 'budget_fee_facilitator',
                'training_class_id' => $classAId,
                'payee_type' => 'VENDOR',
                'term_label' => 'Pembayaran Vendor',
                'notes' => 'Fee Fasilitator Vendor Batch 1',
                'amount' => 5000000,
                'dpp_amount' => 5000000,
                'ppn_amount' => 550000,
                'pph_amount' => 100000,
                'total_transfer' => 5450000,
                'nik_or_acc_no' => '1234567890',
                'acc_name' => 'PT Mitra Pelatihan Jaya',
                'bank_name' => 'Bank Mandiri',
                'invoice_number' => 'INV/2026/001',
                'file_index' => 0,
            ],
            [
                'budget_key' => 'budget_business_trip',
                'training_class_id' => $classAId,
                'payee_type' => 'PARTICIPANT',
                'term_label' => 'Uang Saku Split',
                'notes' => 'Split Uang Saku 2 Peserta',
                'amount' => 400000,
                'file_index' => 1,
                'split_participants' => [
                    [
                        'class_enrollment_id' => $enrollIds[0],
                        'nik' => 'PFEMP-001',
                        'participant_name' => 'Peserta Split Satu',
                        'nik_or_acc_no' => '888000111',
                        'acc_name' => 'Peserta Split Satu Rek',
                        'bank_name' => 'Bank BWS',
                        'amount' => 200000,
                        'dpp_amount' => 200000,
                        'ppn_amount' => 0,
                        'pph_amount' => 0,
                        'total_transfer' => 200000,
                    ],
                    [
                        'class_enrollment_id' => $enrollIds[1],
                        'nik' => 'PFEMP-002',
                        'participant_name' => 'Peserta Split Dua',
                        'nik_or_acc_no' => '888000222',
                        'acc_name' => 'Peserta Split Dua Rek',
                        'bank_name' => 'Bank BWS',
                        'amount' => 200000,
                        'dpp_amount' => 200000,
                        'ppn_amount' => 0,
                        'pph_amount' => 0,
                        'total_transfer' => 200000,
                    ],
                ],
            ],
        ];

        $resCreate = $this->post('/api/transactions', [
            'claim_scope' => 'BULKY',
            'training_program_id' => $progAId,
            'training_class_id' => $classAId,
            'is_submit' => '1',
            'claim_lines' => json_encode($claimLines),
            'termin_files' => [$proof1, $proof2],
        ])->assertStatus(201);

        $trxId = (int) $resCreate->json('transaction.id');

        // Verify 3 granular PaymentDetail rows created (1 vendor + 2 split participants)
        $createdDetails = PaymentDetail::where('financial_transaction_id', $trxId)->orderBy('id')->get();
        $this->assertCount(3, $createdDetails);
        $this->assertEquals('PENDING_LND', $createdDetails[0]->validation_status);
        $this->assertEquals(5450000.0, (float) $createdDetails[0]->total_transfer);
        $this->assertEquals('888000111', $createdDetails[1]->nik_or_acc_no);
        $this->assertEquals('888000222', $createdDetails[2]->nik_or_acc_no);

        // Verify Overall Budget & Check Keys appear on GET /api/transactions/claimable
        $resSummaryAfter = $this->getJson("/api/transactions/claimable?program_id={$progAId}&class_id={$classAId}")
            ->assertOk();
        $overallRows = collect($resSummaryAfter->json('claimable.overall_rows'))->keyBy('key');
        $this->assertEquals(5000000.0, (float) $overallRows['budget_fee_facilitator']['realization']);
        $this->assertEquals('On Budget', $overallRows['budget_fee_facilitator']['status']);
        $this->assertNotEmpty($resSummaryAfter->json('claimable.existing_check_keys'));

        // 5. L&D Ops edits Payment Code RS132 & validates Approval 1 (CF Tab)
        Sanctum::actingAs($superAdmin);
        $this->putJson("/api/payment-details/{$createdDetails[1]->id}", [
            'payment_code' => 'RS132',
        ])->assertOk()->assertJsonPath('detail.payment_code', 'RS132');

        $detailIds = $createdDetails->pluck('id')->all();
        $this->postJson('/api/payment-details/bulk-validate', [
            'detail_ids' => $detailIds,
            'decision' => 'APPROVE',
        ])->assertOk()->assertJsonPath('processed_count', 3);

        // Test CF Excel Import Preview (detecting duplicate Check Key for 888000111 + Business Trip Allowance)
        $resImportPrev = $this->postJson('/api/payment-details/import', [
            'mode' => 'preview',
            'rows' => [
                [
                    'cls_code' => $classACode,
                    'program_code' => 'D26-PF-01',
                    'category' => 'Business Trip Allowance',
                    'amount' => 200000,
                    'nik_or_acc_no' => 'PFEMP-001',
                    'acc_name' => 'Peserta Split Satu Rek',
                ],
            ],
        ])->assertOk();
        $this->assertEquals(1, $resImportPrev->json('summary.duplicate_warnings'));

        // 6. Generate Payment Form (PF) from validated APPROVED_1 details
        $resPf = $this->postJson('/api/payment-forms', [
            'payment_detail_ids' => $detailIds,
            'form_date' => '2026-12-15',
            'submit_for_final' => true,
        ])->assertStatus(201);

        $pfId = (int) $resPf->json('form.id');
        $pfNumber = $resPf->json('form.form_number');
        $this->assertStringStartsWith('PF26', $pfNumber);
        $this->assertEquals(5850000.0, (float) $resPf->json('grand_total')); // 5,450,000 + 200,000 + 200,000
        $this->assertEquals(5450000.0, (float) $resPf->json('column_totals.budget_fee_facilitator'));
        $this->assertEquals(400000.0, (float) $resPf->json('column_totals.budget_business_trip'));

        // Verify details now carry payment_id_code & IN_PAYMENT_FORM status
        $this->assertEquals(3, PaymentDetail::where('payment_form_id', $pfId)->where('validation_status', 'IN_PAYMENT_FORM')->count());

        // 7. Kadiv Final Approval on Payment Form
        Sanctum::actingAs($kadiv);
        $resFinal = $this->postJson("/api/payment-forms/{$pfId}/final-approve", [
            'decision' => 'APPROVE',
            'notes' => 'Approved Final by Kadiv L&D',
        ])->assertOk();

        $this->assertEquals('APPROVED_FINAL', $resFinal->json('form.status'));
        $this->assertEquals(3, PaymentDetail::where('payment_form_id', $pfId)->where('validation_status', 'APPROVED_FINAL')->count());

        // Verify FinancialTransaction updated to APPROVED and TrainingProgram.realization_amount synced
        $this->assertEquals('APPROVED', FinancialTransaction::findOrFail($trxId)->status);
        $this->assertGreaterThanOrEqual(5400000.0, (float) TrainingProgram::findOrFail($progAId)->realization_amount);

        // 8. Verify Transactions Monitoring analytics endpoint returns KPIs, Pie Charts & Bar Charts
        $resMon = $this->getJson("/api/transactions/monitoring?training_program_id={$progAId}")->assertOk();
        $this->assertEquals(12000000.0, (float) $resMon->json('kpis.total_budget'));
        $this->assertGreaterThanOrEqual(5850000.0, (float) $resMon->json('kpis.total_realization'));
        $this->assertNotEmpty($resMon->json('component_pie'));
        $this->assertNotEmpty($resMon->json('status_pie'));
        $this->assertCount(12, $resMon->json('monthly_bars'));
        $this->assertNotEmpty($resMon->json('program_bars'));
    }
}
