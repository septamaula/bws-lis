<?php

namespace Tests\Feature;

use App\Models\ClassEnrollment;
use App\Models\Karyawan;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProgramExcelImportsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_import_classes_preview_flags_invalid_master_and_batch_conflicts_and_commit_imports_only_valid(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // Create 3 deterministic active Karyawan records
        $k1 = Karyawan::create([
            'nik' => 'TST-IMP-001',
            'nama' => 'Siti Aminah',
            'email' => 'tst.imp.001@bws.co.id',
            'jabatan' => 'Staff Customer Relation',
            'departemen' => 'Retail Banking',
            'kantor_cabang' => 'KC Energy',
            'golongan' => 'B',
            'st_kerja' => 'TETAP',
            'is_active' => true,
        ]);
        $k2 = Karyawan::create([
            'nik' => 'TST-IMP-002',
            'nama' => 'Bagus Santoso',
            'email' => 'tst.imp.002@bws.co.id',
            'jabatan' => 'Staff Cash',
            'departemen' => 'Operasional',
            'kantor_cabang' => 'KC Ampera',
            'golongan' => 'B',
            'st_kerja' => 'TETAP',
            'is_active' => true,
        ]);
        $k3 = Karyawan::create([
            'nik' => 'TST-IMP-003',
            'nama' => 'Dewi Lestari',
            'email' => 'tst.imp.003@bws.co.id',
            'jabatan' => 'Branch Manager',
            'departemen' => 'Cabang',
            'kantor_cabang' => 'KC Sudirman',
            'golongan' => 'D',
            'st_kerja' => 'TETAP',
            'is_active' => true,
        ]);

        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'D26_IMP_001',
            'title' => 'Program Uji Import Excel Class & Budget',
            'category' => 'Operasional & Layanan Perbankan',
            'execution_type' => 'BATCH',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-20',
            'duration_days' => 2,
            'duration_hours' => 16,
        ])->assertStatus(201);

        $programId = $resProg->json('program.id');

        $rows = [
            // Valid in Batch 1
            [
                'row_no' => 2,
                'class_code' => 'DC26_001',
                'batch_name' => 'Batch 1 Energy',
                'method' => 'In-Classroom',
                'start_date' => '2026-08-02',
                'end_date' => '2026-08-03',
                'max_quota' => 20,
                'nik' => $k1->nik,
                'name' => 'Nama Placeholder',
            ],
            // Valid in Batch 1
            [
                'row_no' => 3,
                'class_code' => 'DC26_001',
                'batch_name' => 'Batch 1 Energy',
                'method' => 'In-Classroom',
                'start_date' => '2026-08-02',
                'end_date' => '2026-08-03',
                'nik' => $k2->nik,
            ],
            // Rejected: Not in Master Karyawan
            [
                'row_no' => 4,
                'class_code' => 'DC26_001',
                'batch_name' => 'Batch 1 Energy',
                'start_date' => '2026-08-02',
                'end_date' => '2026-08-03',
                'nik' => 'NIK-GHOST-999',
                'name' => 'Tidak Ada Di Master',
            ],
            // Rejected: Batch mode conflict (k1 already queued in Batch 1)
            [
                'row_no' => 5,
                'class_code' => 'DC26_002',
                'batch_name' => 'Batch 2 Ampera',
                'start_date' => '2026-08-10',
                'end_date' => '2026-08-11',
                'nik' => $k1->nik,
            ],
            // Valid in Batch 2
            [
                'row_no' => 6,
                'class_code' => 'DC26_002',
                'batch_name' => 'Batch 2 Ampera',
                'start_date' => '2026-08-10',
                'end_date' => '2026-08-11',
                'nik' => $k3->nik,
            ],
        ];

        // 1. Preview detects 3 valid + 2 rejected (1 not in master + 1 cross-batch conflict)
        $resPreview = $this->postJson("/api/programs/{$programId}/import-classes", [
            'mode' => 'preview',
            'rows' => $rows,
        ])->assertOk();

        $resPreview->assertJsonPath('summary.valid_rows', 3)
            ->assertJsonPath('summary.rejected_rows', 2)
            ->assertJsonPath('summary.not_found_in_master_count', 1)
            ->assertJsonPath('summary.already_in_other_batch_count', 1)
            ->assertJsonPath('summary.classes_count', 2);

        // Enriched from Master Karyawan
        $previewRows = collect($resPreview->json('rows_preview'))->keyBy('row_no');
        $this->assertSame('VALID', $previewRows[2]['status']);
        $this->assertSame('Siti Aminah', $previewRows[2]['name']);
        $this->assertSame('KC Energy', $previewRows[2]['placement']);
        $this->assertSame('REJECTED', $previewRows[4]['status']);
        $this->assertSame('NOT_FOUND_IN_MASTER', $previewRows[4]['reason_code']);
        $this->assertSame('REJECTED', $previewRows[5]['status']);
        $this->assertSame('ALREADY_IN_OTHER_BATCH', $previewRows[5]['reason_code']);

        // 2. Commit imports ONLY the 3 valid participants & creates the 2 classes
        $resCommit = $this->postJson("/api/programs/{$programId}/import-classes", [
            'mode' => 'commit',
            'rows' => $rows,
        ])->assertOk();

        $resCommit->assertJsonPath('created_classes', 2)
            ->assertJsonPath('imported_participants', 3)
            ->assertJsonPath('rejected_rows', 2);

        $cls1 = TrainingClass::where('program_id', $programId)->where('class_code', 'DC26_001')->firstOrFail();
        $cls2 = TrainingClass::where('program_id', $programId)->where('class_code', 'DC26_002')->firstOrFail();
        $this->assertSame(2, $cls1->enrollments()->count());
        $this->assertSame(1, $cls2->enrollments()->count());
        $this->assertDatabaseMissing('class_enrollments', [
            'training_class_id' => $cls1->id,
            'nik' => 'NIK-GHOST-999',
        ]);
    }

    public function test_import_ss2_budgets_routes_participants_and_internal_facilitator_to_employee_and_pic_external_to_bulky(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $participantKar = Karyawan::create([
            'nik' => 'TST-BUD-101',
            'nama' => 'Rudi Hartono',
            'email' => 'tst.bud.101@bws.co.id',
            'jabatan' => 'Staff Customer Relation',
            'departemen' => 'Layanan Cabang',
            'kantor_cabang' => 'KC Energy',
            'golongan' => 'B',
            'st_kerja' => 'TETAP',
            'is_active' => true,
        ]);
        $internalFacKar = Karyawan::create([
            'nik' => 'TST-FAC-201',
            'nama' => 'Bambang Trainer Internal',
            'email' => 'tst.fac.201@bws.co.id',
            'jabatan' => 'Senior Learning Specialist',
            'departemen' => 'Human Capital',
            'kantor_cabang' => 'Kantor Pusat',
            'golongan' => 'E',
            'st_kerja' => 'TETAP',
            'is_active' => true,
        ]);
        $picKar = Karyawan::create([
            'nik' => 'TST-PIC-301',
            'nama' => 'Sinta PIC Vendor',
            'email' => 'tst.pic.301@bws.co.id',
            'jabatan' => 'HC Operations Support',
            'departemen' => 'Human Capital',
            'kantor_cabang' => 'KC Ampera',
            'golongan' => 'C',
            'st_kerja' => 'TETAP',
            'is_active' => true,
        ]);

        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'D26_BUD_001',
            'title' => 'Program Uji SS2 Budget Import',
            'category' => 'Operasional & Layanan Perbankan',
            'execution_type' => 'BATCH',
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-10',
        ])->assertStatus(201);

        $programId = $resProg->json('program.id');

        $resCls = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'class_code' => 'DC26_001',
            'batch_name' => 'Batch 1 SS2',
            'method' => 'In-Classroom',
            'start_date' => '2026-09-02',
            'end_date' => '2026-09-03',
            'location_or_url' => 'Ruang 101',
            'max_quota' => 25,
        ])->assertStatus(201);

        $classId = $resCls->json('class.id');

        // SS2 style rows:
        // 1) Facilitator (External / non-NIK "Facilitator") -> BULKY: 50,000,000 + 100,000 + 400,000 = 50,500,000
        // 2) Facilitator (Internal Employee NIK TST-FAC-201) -> EMPLOYEE (INTERNAL_FACILITATOR): 2,000,000 + 100,000 + 400,000 = 2,500,000
        // 3) PIC / Observer / Support (NIK TST-PIC-301) -> BULKY (PIC_VENDOR): 100,000 + 400,000 = 500,000
        // 4) Participants (NIK TST-BUD-101, auto-enrolled) -> EMPLOYEE (PARTICIPANT): 100,000 + 400,000 = 500,000
        $budgetRows = [
            [
                'row_no' => 5,
                'row_key' => 'r_5',
                'class_code' => 'DC26_001',
                'program_code' => 'D26_BUD_001',
                'nik' => 'Facilitator',
                'name' => 'Vendor Eksternal XYZ',
                'item' => 'Facilitator',
                'position' => 'External Trainer',
                'placement' => 'External',
                'grade' => '-',
                'amounts' => [
                    'budget_fee_facilitator' => 50000000,
                    'meals_meeting_package' => 100000,
                    'budget_hotel' => 400000,
                ],
            ],
            [
                'row_no' => 6,
                'row_key' => 'r_6',
                'class_code' => 'DC26_001',
                'program_code' => 'D26_BUD_001',
                'nik' => $internalFacKar->nik,
                'name' => 'Override Ignored',
                'item' => 'Facilitator',
                'amounts' => [
                    'budget_fee_facilitator' => 2000000,
                    'meals_meeting_package' => 100000,
                    'budget_hotel' => 400000,
                ],
            ],
            [
                'row_no' => 7,
                'row_key' => 'r_7',
                'class_code' => 'DC26_001',
                'program_code' => 'D26_BUD_001',
                'nik' => $picKar->nik,
                'item' => 'PIC / Observer / Support',
                'amounts' => [
                    'meals_meeting_package' => 100000,
                    'budget_hotel' => 400000,
                ],
            ],
            [
                'row_no' => 8,
                'row_key' => 'r_8',
                'class_code' => 'DC26_001',
                'program_code' => 'D26_BUD_001',
                'nik' => $participantKar->nik,
                'item' => 'Participants',
                'amounts' => [
                    'meals_meeting_package' => 100000,
                    'budget_hotel' => 400000,
                ],
            ],
        ];

        $resPreview = $this->postJson("/api/programs/{$programId}/import-budgets", [
            'mode' => 'preview',
            'replace_strategy' => 'replace',
            'meals_package_target' => 'budget_meals',
            'auto_enroll_missing' => true,
            'rows' => $budgetRows,
        ])->assertOk();

        $resPreview->assertJsonPath('summary.valid_rows', 4)
            ->assertJsonPath('summary.rejected_rows', 0)
            ->assertJsonPath('summary.employee_total', 3000000)
            ->assertJsonPath('summary.bulky_total', 51000000)
            ->assertJsonPath('summary.grand_total', 54000000);

        $previewMap = collect($resPreview->json('rows_preview'))->keyBy('row_no');
        $this->assertSame('EXTERNAL_FACILITATOR', $previewMap[5]['role_type']);
        $this->assertSame('BULKY', $previewMap[5]['allocation_scope']);

        $this->assertSame('INTERNAL_FACILITATOR', $previewMap[6]['role_type']);
        $this->assertSame('EMPLOYEE', $previewMap[6]['allocation_scope']);
        $this->assertSame('Bambang Trainer Internal', $previewMap[6]['name']);
        $this->assertSame('E', $previewMap[6]['grade']);

        $this->assertSame('PIC_VENDOR', $previewMap[7]['role_type']);
        $this->assertSame('BULKY', $previewMap[7]['allocation_scope']);
        $this->assertSame('KC Ampera', $previewMap[7]['placement']);

        $this->assertSame('PARTICIPANT', $previewMap[8]['role_type']);
        $this->assertSame('EMPLOYEE', $previewMap[8]['allocation_scope']);
        $this->assertTrue((bool) $previewMap[8]['will_auto_enroll']);

        // Commit budget import
        $resCommit = $this->postJson("/api/programs/{$programId}/import-budgets", [
            'mode' => 'commit',
            'replace_strategy' => 'replace',
            'meals_package_target' => 'budget_meals',
            'auto_enroll_missing' => true,
            'rows' => $budgetRows,
        ])->assertOk();

        $resCommit->assertJsonPath('summary.bulky_total', 51000000)
            ->assertJsonPath('summary.employee_total', 3000000)
            ->assertJsonPath('summary.grand_total', 54000000);

        // Internal Facilitator does NOT pollute student class roster (only participantKar was auto-enrolled)
        $this->assertSame(1, ClassEnrollment::where('training_class_id', $classId)->count());
        $this->assertDatabaseHas('class_enrollments', [
            'training_class_id' => $classId,
            'nik' => $participantKar->nik,
        ]);
        $this->assertDatabaseMissing('class_enrollments', [
            'training_class_id' => $classId,
            'nik' => $internalFacKar->nik,
        ]);

        // Program totals & bulky_budgets updated accurately without double counting
        $prog = TrainingProgram::findOrFail($programId);
        $this->assertEquals(54000000.0, (float) $prog->total_budget);
        $this->assertEquals(50000000.0, (float) ($prog->bulky_budgets['budget_fee_facilitator'] ?? 0));
        $this->assertEquals(200000.0, (float) ($prog->bulky_budgets['budget_meals'] ?? 0));
        $this->assertEquals(800000.0, (float) ($prog->bulky_budgets['budget_hotel'] ?? 0));

        // Verify internal_facilitators & bulky_allocations sections returned on GET employee-budgets
        $resMatrix = $this->getJson("/api/programs/{$programId}/employee-budgets")->assertOk();
        $resMatrix->assertJsonCount(1, 'internal_facilitators')
            ->assertJsonCount(2, 'bulky_allocations')
            ->assertJsonPath('internal_facilitators.0.nik', $internalFacKar->nik)
            ->assertJsonPath('internal_facilitators.0.total', 2500000);

        // Verify saving unified Overview matrix edits (add/update bulky_rows & internal_facilitator_rows) syncs back cleanly
        $enrollId = ClassEnrollment::where('training_class_id', $classId)->value('id');
        $resSaveMatrix = $this->putJson("/api/programs/{$programId}/employee-budgets", [
            'rows' => [
                [
                    'class_enrollment_id' => $enrollId,
                    'budgets' => ['budget_meals' => 150000, 'budget_hotel' => 450000], // 600K
                ],
            ],
            'internal_facilitator_rows' => [
                [
                    'payee_key' => $resMatrix->json('internal_facilitators.0.payee_key'),
                    'training_class_id' => $classId,
                    'karyawan_id' => $internalFacKar->karyawan_id,
                    'nik' => $internalFacKar->nik,
                    'employee_name' => $internalFacKar->nama,
                    'position' => $internalFacKar->jabatan,
                    'placement' => $internalFacKar->kantor_cabang,
                    'grade' => $internalFacKar->golongan,
                    'budgets' => ['budget_fee_facilitator' => 3000000], // 3M
                ],
            ],
            'bulky_rows' => [
                [
                    'payee_key' => 'manual_pic_edit_1',
                    'training_class_id' => $classId,
                    'nik' => 'PIC',
                    'employee_name' => 'Vendor Paket Hotel & Ruangan',
                    'role_type' => 'PIC_VENDOR',
                    'position' => 'PIC Vendor',
                    'placement' => 'Jakarta',
                    'grade' => 'B',
                    'budgets' => ['budget_meeting_package' => 12000000],
                ],
            ],
            'sync_non_enrollment_rows' => true,
            'sync_bulky_totals' => true,
        ])->assertOk();

        $resSaveMatrix->assertJsonPath('summary.bulky_total', 12000000)
            ->assertJsonPath('summary.employee_total', 3600000)
            ->assertJsonPath('summary.grand_total', 15600000)
            ->assertJsonCount(1, 'bulky_allocations')
            ->assertJsonCount(1, 'internal_facilitators');

        // Also test switching enrolled participant from Reimburse Mandiri (EMPLOYEE) to Payment via PIC (BULKY)
        // AND saving a "To Be Discuss" row without a Master Karyawan NIK
        $resToggle = $this->putJson("/api/programs/{$programId}/employee-budgets", [
            'rows' => [
                [
                    'class_enrollment_id' => $enrollId,
                    'allocation_scope' => 'BULKY',
                    'budgets' => ['budget_meals' => 150000, 'budget_hotel' => 450000], // 600K moves to BULKY
                ],
            ],
            'internal_facilitator_rows' => [],
            'bulky_rows' => [
                [
                    'payee_key' => 'tbd_vendor_1',
                    'training_class_id' => $classId,
                    'nik' => 'To Be Discuss',
                    'employee_name' => 'To Be Discuss',
                    'role_type' => 'PIC_VENDOR',
                    'budgets' => ['budget_fee_facilitator' => 5000000],
                ],
            ],
            'sync_non_enrollment_rows' => true,
            'sync_bulky_totals' => true,
        ])->assertOk();

        $resToggle->assertJsonPath('summary.bulky_total', 5600000)
            ->assertJsonPath('summary.employee_total', 0)
            ->assertJsonPath('summary.grand_total', 5600000);
    }

    public function test_three_sheet_class_import_for_open_for_all_and_tbd_budget_import_locks(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $emp = Karyawan::create([
            'nik' => 'TST-3SH-001',
            'nama' => 'Ahmad Tiga Sheet',
            'email' => 'tst.3sh.001@bws.co.id',
            'jabatan' => 'Analyst',
            'departemen' => 'Kredit',
            'kantor_cabang' => 'KC Bandung',
            'golongan' => 'C',
            'st_kerja' => 'TETAP',
            'is_active' => true,
        ]);

        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'D26_3SH_001',
            'title' => 'Open Class 3 Sheet Import',
            'category' => 'Perkreditan',
            'execution_type' => 'OPEN_FOR_ALL',
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-30',
        ])->assertStatus(201);

        $programId = $resProg->json('program.id');

        // 3-Sheet Class Import Preview: 2 Materials (Sheet 2), 1 valid NIK + 1 invalid NIK (Sheet 3)
        $resClassPreview = $this->postJson("/api/programs/{$programId}/import-classes", [
            'mode' => 'preview',
            'class_info' => [
                'batch_name' => 'Open Class Khusus Bandung',
                'method' => 'Hybrid',
                'start_date' => '2026-10-05',
                'end_date' => '2026-10-06',
                'location_or_url' => 'KC Bandung',
                'trainer_name' => 'Trainer Bandung',
            ],
            'materials' => [
                ['material_code' => 'M-BDG-1', 'material_name' => 'Analisis Kredit Mikro', 'day' => 1, 'duration_hours' => 3],
                ['material_code' => 'M-BDG-2', 'material_name' => 'Mitigasi Risiko Cabang', 'day' => 2, 'duration_hours' => 4],
            ],
            'participants' => [
                ['row_no' => 2, 'nik' => $emp->nik, 'name' => 'Ignored Placeholder'],
                ['row_no' => 3, 'nik' => 'NIK-TIDAK-ADA', 'name' => 'Orang Asing'],
            ],
        ])->assertOk();

        $resClassPreview->assertJsonPath('structured', true)
            ->assertJsonPath('summary.materials_count', 2)
            ->assertJsonPath('summary.valid_rows', 1)
            ->assertJsonPath('summary.rejected_rows', 1)
            ->assertJsonPath('summary.not_found_in_master_count', 1);

        // Commit 3-Sheet Class Import
        $resClassCommit = $this->postJson("/api/programs/{$programId}/import-classes", [
            'mode' => 'commit',
            'class_info' => [
                'batch_name' => 'Open Class Khusus Bandung',
                'method' => 'Hybrid',
                'start_date' => '2026-10-05',
                'end_date' => '2026-10-06',
                'location_or_url' => 'KC Bandung',
                'trainer_name' => 'Trainer Bandung',
            ],
            'materials' => [
                ['material_code' => 'M-BDG-1', 'material_name' => 'Analisis Kredit Mikro', 'day' => 1, 'duration_hours' => 3],
                ['material_code' => 'M-BDG-2', 'material_name' => 'Mitigasi Risiko Cabang', 'day' => 2, 'duration_hours' => 4],
            ],
            'participants' => [
                ['row_no' => 2, 'nik' => $emp->nik],
                ['row_no' => 3, 'nik' => 'NIK-TIDAK-ADA'],
            ],
        ])->assertOk();

        $resClassCommit->assertJsonPath('materials_count', 2)
            ->assertJsonPath('imported_participants', 1)
            ->assertJsonPath('rejected_rows', 1);

        $importedCls = TrainingClass::with('sessions', 'enrollments')
            ->where('program_id', $programId)
            ->where('batch_name', 'Open Class Khusus Bandung')
            ->firstOrFail();
        $this->assertTrue((bool) $importedCls->is_unlimited);
        $this->assertCount(2, $importedCls->sessions);
        $this->assertSame('Analisis Kredit Mikro', $importedCls->sessions[0]->topic);
        $this->assertCount(1, $importedCls->enrollments);

        // Verify Budget Import locks NIK when Payment Method = Reimburse Mandiri, and allows "To Be Discuss" when Payment Method = Payment via PIC
        $resBudgetPreview = $this->postJson("/api/programs/{$programId}/import-budgets", [
            'mode' => 'preview',
            'rows' => [
                [
                    'row_no' => 2,
                    'row_key' => 'r_2',
                    'class_code' => $importedCls->class_code,
                    'nik' => 'To Be Discuss',
                    'name' => 'To Be Discuss',
                    'payment_method' => 'Payment via PIC',
                    'amounts' => ['budget_fee_facilitator' => 7500000],
                ],
                [
                    'row_no' => 3,
                    'row_key' => 'r_3',
                    'class_code' => $importedCls->class_code,
                    'nik' => $emp->nik,
                    'payment_method' => 'Reimburse Mandiri',
                    'amounts' => ['budget_meals' => 250000],
                ],
                [
                    'row_no' => 4,
                    'row_key' => 'r_4',
                    'class_code' => $importedCls->class_code,
                    'nik' => 'NIK-INVALID-99',
                    'name' => 'Pegawai Fiktif',
                    'payment_method' => 'Reimburse Mandiri',
                    'amounts' => ['budget_meals' => 100000],
                ],
            ],
        ])->assertOk();

        $resBudgetPreview->assertJsonPath('summary.valid_rows', 2)
            ->assertJsonPath('summary.rejected_rows', 1)
            ->assertJsonPath('summary.bulky_total', 7500000)
            ->assertJsonPath('summary.employee_total', 250000);
    }
}
