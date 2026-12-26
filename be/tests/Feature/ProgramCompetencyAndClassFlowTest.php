<?php

namespace Tests\Feature;

use App\Models\ClassEnrollment;
use App\Models\Competency;
use App\Models\ProgramEmployeeBudget;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProgramCompetencyAndClassFlowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_master_competency_crud_levels_and_active_toggle(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // Create Level 3 competency
        $resCreate = $this->postJson('/api/competencies', [
            'code' => 'KMP-TST-301',
            'name' => 'DevSecOps & Core Banking Resilience',
            'level' => 3,
            'cluster' => 'Teknologi Informasi',
            'description' => 'Pengujian keamanan aplikasi perbankan terintegrasi.',
            'is_active' => true,
        ]);

        $resCreate->assertStatus(201)
            ->assertJsonPath('competency.code', 'KMP-TST-301')
            ->assertJsonPath('competency.level', 3)
            ->assertJsonPath('competency.level_label', 'Level 3 - Lanjutan')
            ->assertJsonPath('competency.is_active', true);

        $compId = $resCreate->json('competency.id');

        // Toggle inactive -> excluded from ?active_only=1
        $this->patchJson("/api/competencies/{$compId}/toggle-status")
            ->assertOk()
            ->assertJsonPath('competency.is_active', false);

        $activeIds = collect($this->getJson('/api/competencies?active_only=1')->assertOk()->json('competencies'))
            ->pluck('id')
            ->all();
        $this->assertNotContains($compId, $activeIds);

        // Toggle back active and update level to 4
        $this->patchJson("/api/competencies/{$compId}/toggle-status")
            ->assertOk()
            ->assertJsonPath('competency.is_active', true);

        $this->putJson("/api/competencies/{$compId}", [
            'name' => 'DevSecOps & Cloud Architecture',
            'level' => 4,
        ])->assertOk()
            ->assertJsonPath('competency.level', 4)
            ->assertJsonPath('competency.level_label', 'Level 4 - Ahli');
    }

    public function test_program_saves_additional_costs_multiple_positions_competencies_and_multiple_classes(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $compA = Competency::create([
            'code' => 'KMP-PRG-101',
            'name' => 'Fundamental Risk Governance',
            'level' => 1,
            'level_label' => 'Level 1 - Dasar',
            'cluster' => 'Risiko',
            'is_active' => true,
        ]);

        $compB = Competency::create([
            'code' => 'KMP-PRG-401',
            'name' => 'Enterprise Cyber Strategy',
            'level' => 4,
            'level_label' => 'Level 4 - Ahli',
            'cluster' => 'Teknologi Informasi',
            'is_active' => true,
        ]);

        // 1. Create Program with 0 standard budget, 2 Additional Cost rows, 2 target positions, and 2 competencies
        $resStore = $this->postJson('/api/programs', [
            'program_code' => 'PRG-TEST-CLS01',
            'title' => 'Cyber & Risk Governance Bootcamp',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'duration_hours' => 16,
            'duration_days' => 2,
            'target_positions' => ['IT Security Officer', 'Branch Manager'],
            'competencies' => [
                ['id' => $compA->id, 'code' => $compA->code, 'name' => $compA->name, 'level' => 1],
                ['id' => $compB->id, 'code' => $compB->code, 'name' => $compB->name, 'level' => 4],
            ],
            'budget_fee_facilitator' => 0,
            'budget_meals' => 0,
            'budget_hotel' => 0,
            'budget_meeting_package' => 0,
            'budget_transportation' => 0,
            'budget_business_trip' => 0,
            'budget_reward' => 0,
            'budget_material' => 0,
            'budget_internet' => 0,
            'budget_miscellaneous' => 0,
            'budget_items' => [
                [
                    'item_type' => 'OTHER',
                    'description' => 'Lisensi Lab Simulasi Phishing',
                    'quantity' => 1,
                    'unit' => 'Paket',
                    'unit_price' => 3500000,
                    'subtotal' => 3500000,
                ],
                [
                    'item_type' => 'OTHER',
                    'description' => 'Ujian Sertifikasi Eksternal',
                    'quantity' => 1,
                    'unit' => 'Paket',
                    'unit_price' => 1500000,
                    'subtotal' => 1500000,
                ],
            ],
            'approval_scenario' => 'WITH_BUDGET',
            'is_submit' => true,
        ]);

        $resStore->assertStatus(201);
        $programId = $resStore->json('program.id');
        $this->assertNotNull($programId);
        $program = TrainingProgram::with('budgetItems')->findOrFail($programId);

        // Ensure newly created ID can be immediately loaded for post-save Edit mode
        $this->getJson("/api/programs/{$programId}")
            ->assertOk()
            ->assertJsonPath('program.id', $programId)
            ->assertJsonPath('program.duration_hours', 16)
            ->assertJsonPath('program.duration_days', 2);

        $this->assertEquals(5000000.0, (float) $program->total_budget);
        $this->assertEquals(16.0, (float) $program->duration_hours);
        $this->assertSame(2, $program->duration_days);
        $this->assertCount(2, $program->budgetItems);
        $this->assertSame(['IT Security Officer', 'Branch Manager'], $program->target_positions);
        $this->assertCount(2, $program->competencies);
        $this->assertSame('Level 4 - Ahli', $program->competencies[1]['level_label']);

        // 2. Edit Program: update Additional Cost & clear/replace positions/competencies
        $resUpdate = $this->putJson("/api/programs/{$programId}", [
            'has_custom_budget' => '1',
            'has_target_positions' => '1',
            'has_competencies' => '1',
            'target_positions' => ['IT Infrastructure Lead'],
            'competencies' => [
                ['id' => $compB->id, 'code' => $compB->code, 'name' => $compB->name, 'level' => 4],
            ],
            'budget_fee_facilitator' => 2000000,
            'budget_items' => [
                [
                    'item_type' => 'OTHER',
                    'description' => 'Sertifikasi Cloud Security',
                    'quantity' => 1,
                    'unit' => 'Paket',
                    'unit_price' => 4000000,
                    'subtotal' => 4000000,
                ],
            ],
        ]);

        $resUpdate->assertOk();
        $program->refresh();
        $this->assertEquals(6000000.0, (float) $program->total_budget);
        $this->assertSame(['IT Infrastructure Lead'], $program->target_positions);
        $this->assertCount(1, $program->competencies);

        // 3. Create multiple Classes linked to this Program with explicit max_quota, duration_hours, and duration_days
        $resCls1 = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 1 — Kantor Pusat',
            'method' => 'In-Classroom',
            'start_date' => '2026-08-10',
            'end_date' => '2026-08-12',
            'duration_hours' => 24,
            'duration_days' => 3,
            'location_or_url' => 'BWS Corporate Learning Center',
            'max_quota' => 30,
        ])->assertStatus(201)
            ->assertJsonPath('class.max_quota', 30)
            ->assertJsonPath('class.duration_hours', 24)
            ->assertJsonPath('class.duration_days', 3);

        $cls1Id = $resCls1->json('class.id');

        $this->putJson("/api/classes/{$cls1Id}", [
            'duration_hours' => 18.5,
            'duration_days' => 4,
        ])->assertOk()
            ->assertJsonPath('class.duration_hours', 18.5)
            ->assertJsonPath('class.duration_days', 4);

        $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 2 — Kantor Wilayah',
            'method' => 'Virtual',
            'start_date' => '2026-08-20',
            'end_date' => '2026-08-22',
            'duration_hours' => 16,
            'duration_days' => 2,
            'location_or_url' => 'https://zoom.us/j/bws-batch-2',
            'max_quota' => 45,
        ])->assertStatus(201)->assertJsonPath('class.max_quota', 45);

        $resDetail = $this->getJson("/api/programs/{$programId}")->assertOk();
        $classes = $resDetail->json('program.classes');
        $this->assertCount(2, $classes);
        $this->assertEqualsCanonicalizing([30, 45], array_column($classes, 'max_quota'));

        // Verify /api/classes?year=... filter from Fiscal Year Master
        $ids2026 = collect($this->getJson('/api/classes?year=2026')->assertOk()->json('classes'))->pluck('id')->all();
        $this->assertContains($cls1Id, $ids2026);
        $ids2099 = collect($this->getJson('/api/classes?year=2099')->assertOk()->json('classes'))->pluck('id')->all();
        $this->assertNotContains($cls1Id, $ids2099);

        // 4. Verify sequential DB-based next-code generation D{YY}_{NNN}
        TrainingProgram::create([
            'program_code' => 'D29_001',
            'title' => 'Test Sequential Code',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2029,
            'status' => 'SUBMITTED',
            'created_by' => $admin->id,
        ]);
        $this->getJson('/api/programs/next-code?year=2029')
            ->assertOk()
            ->assertJsonPath('program_code', 'D29_002');
    }

    public function test_program_employee_budgets_sync_dynamically_with_front_tab_and_summarize(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // 1. Create program with bulky Facilitator Fee (10M) + 1 Additional Cost "Sertifikasi BNSP" (2M bulky)
        $resStore = $this->postJson('/api/programs', [
            'program_code' => 'PRG-TST-EBUDGET',
            'title' => 'Employee Budget Sync Bootcamp',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'budget_fee_facilitator' => 10000000,
            'budget_items' => [
                [
                    'item_type' => 'OTHER',
                    'description' => 'Sertifikasi BNSP',
                    'quantity' => 1,
                    'unit' => 'Paket',
                    'unit_price' => 2000000,
                    'subtotal' => 2000000,
                ],
            ],
            'is_submit' => true,
        ])->assertStatus(201);

        $programId = $resStore->json('program.id');
        $customItemId = $resStore->json('program.budget_items.0.id');
        $customKey = "custom_{$customItemId}";

        // 2. Create Class Batch with 2 enrolled employees
        $resClass = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 1 Budget Test',
            'method' => 'In-Classroom',
            'start_date' => '2026-09-10',
            'end_date' => '2026-09-11',
            'location_or_url' => 'BWS LC',
            'max_quota' => 20,
            'enrolled_participants' => [
                ['nik' => 'EMP-B01', 'name' => 'Peserta Budget 1', 'position' => 'Staff'],
                ['nik' => 'EMP-B02', 'name' => 'Peserta Budget 2', 'position' => 'Staff'],
            ],
        ])->assertStatus(201);

        $enrollIds = ClassEnrollment::where('training_class_id', $resClass->json('class.id'))
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $this->assertCount(2, $enrollIds);

        // 3. Allocate per-employee hotel (1.5M each = 3M) & Additional Cost "Sertifikasi BNSP" (500K + 750K = 1.25M)
        $resEmpBudget = $this->putJson("/api/programs/{$programId}/employee-budgets", [
            'rows' => [
                [
                    'class_enrollment_id' => $enrollIds[0],
                    'budgets' => [
                        'budget_hotel' => 1500000,
                        $customKey => 500000,
                    ],
                ],
                [
                    'class_enrollment_id' => $enrollIds[1],
                    'budgets' => [
                        'budget_hotel' => 1500000,
                        $customKey => 750000,
                    ],
                ],
            ],
        ])->assertOk();

        // Tab 1 summary should now combine: 10M (bulky fee) + 2M (bulky custom) + 3M (emp hotel) + 1.25M (emp custom) = 16.25M
        $this->assertEquals(12000000.0, (float) $resEmpBudget->json('summary.bulky_total'));
        $this->assertEquals(4250000.0, (float) $resEmpBudget->json('summary.employee_total'));
        $this->assertEquals(16250000.0, (float) $resEmpBudget->json('summary.grand_total'));

        $program = TrainingProgram::with('budgetItems')->findOrFail($programId);
        $this->assertEquals(16250000.0, (float) $program->total_budget);
        $this->assertEquals(3000000.0, (float) $program->budget_hotel);
        $this->assertEquals(3250000.0, (float) $program->budgetItems->first()->subtotal);

        // 4. Add a new Additional Cost on Tab 1 AND remove "Sertifikasi BNSP" -> Tab 3 schema & summary must adapt cleanly
        $resUpdate = $this->putJson("/api/programs/{$programId}", [
            'has_custom_budget' => '1',
            'budget_items' => [
                [
                    'item_type' => 'OTHER',
                    'description' => 'Sewa Cloud Sandbox',
                    'quantity' => 1,
                    'unit' => 'Paket',
                    'unit_price' => 1000000,
                    'subtotal' => 1000000,
                ],
            ],
        ])->assertOk();

        // Remaining total = 10M (bulky fee) + 1M (new bulky custom) + 3M (emp hotel kept!) = 14M (removed custom_X emp budget cleaned!)
        $this->assertEquals(14000000.0, (float) $resUpdate->json('program.total_budget'));

        $resMatrix = $this->getJson("/api/programs/{$programId}/employee-budgets")->assertOk();
        $schemaLabels = collect($resMatrix->json('schema'))->pluck('label_en')->all();
        $this->assertContains('Sewa Cloud Sandbox', $schemaLabels);
        $this->assertNotContains('Sertifikasi BNSP', $schemaLabels);
    }

    public function test_class_dates_must_fall_within_program_date_period_and_inherit_duration(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // Inverted program Date Period must be rejected
        $this->postJson('/api/programs', [
            'program_code' => 'PRG-TST-BADDATE',
            'title' => 'Bad Date Period Program',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'start_date' => '2026-03-19',
            'end_date' => '2026-03-10',
            'is_submit' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['end_date']);

        // Valid Program Date Period: 2026-03-10 to 2026-03-19, 16 hours
        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'PRG-TST-PERIOD',
            'title' => 'Date Period Guarded Program',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'start_date' => '2026-03-10',
            'end_date' => '2026-03-19',
            'duration_hours' => 16,
            'duration_days' => 10,
            'is_submit' => true,
        ])->assertStatus(201);

        $programId = $resProg->json('program.id');

        // Class starting before program.start_date -> hard reject (422)
        $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch Too Early',
            'method' => 'In-Classroom',
            'start_date' => '2026-03-09',
            'end_date' => '2026-03-12',
            'location_or_url' => 'BWS LC',
            'max_quota' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);

        // Class ending after program.end_date -> hard reject (422)
        $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch Too Late',
            'method' => 'In-Classroom',
            'start_date' => '2026-03-18',
            'end_date' => '2026-03-20',
            'location_or_url' => 'BWS LC',
            'max_quota' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors(['end_date']);

        // Class inside Date Period without duration_hours/duration_days inherits duration_hours (16) and computes duration_days (3)
        $resOk = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch Valid Window',
            'method' => 'In-Classroom',
            'start_date' => '2026-03-10',
            'end_date' => '2026-03-12',
            'location_or_url' => 'BWS LC',
            'max_quota' => 20,
        ])->assertStatus(201)
            ->assertJsonPath('class.duration_hours', 16)
            ->assertJsonPath('class.duration_days', 3);

        $classId = $resOk->json('class.id');

        // Updating class dates outside program Date Period -> hard reject (422)
        $this->putJson("/api/classes/{$classId}", [
            'start_date' => '2026-03-10',
            'end_date' => '2026-03-25',
        ])->assertStatus(422)->assertJsonValidationErrors(['end_date']);
    }

    public function test_employee_enrolled_in_one_batch_cannot_be_enrolled_in_another_batch_of_same_program(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'PRG-TST-UNIQEMP',
            'title' => 'Unique Participant Across Batches Program',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'start_date' => '2026-04-10',
            'end_date' => '2026-04-20',
            'is_submit' => true,
        ])->assertStatus(201);

        $programId = $resProg->json('program.id');

        // Enroll EMP-DUP-01 in Batch 1
        $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 1',
            'method' => 'In-Classroom',
            'start_date' => '2026-04-10',
            'end_date' => '2026-04-12',
            'location_or_url' => 'BWS LC',
            'max_quota' => 20,
            'enrolled_participants' => [
                ['nik' => 'EMP-DUP-01', 'name' => 'Karyawan Batch Satu', 'position' => 'Staff'],
            ],
        ])->assertStatus(201);

        // Program detail must expose existing batch enrollments so UI can disable already-enrolled employees
        $progDetail = $this->getJson("/api/programs/{$programId}")->assertOk();
        $batch1EnrolledNiks = collect($progDetail->json('program.classes.0.enrollments'))->pluck('nik')->all();
        $this->assertContains('EMP-DUP-01', $batch1EnrolledNiks);

        // Creating Batch 2 with EMP-DUP-01 must fail with 422
        $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 2',
            'method' => 'In-Classroom',
            'start_date' => '2026-04-15',
            'end_date' => '2026-04-17',
            'location_or_url' => 'BWS LC',
            'max_quota' => 20,
            'enrolled_participants' => [
                ['nik' => 'EMP-DUP-01', 'name' => 'Karyawan Batch Satu', 'position' => 'Staff'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['enrolled_participants']);

        // Creating Batch 2 with EMP-DUP-02 succeeds
        $resBatch2 = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 2',
            'method' => 'In-Classroom',
            'start_date' => '2026-04-15',
            'end_date' => '2026-04-17',
            'location_or_url' => 'BWS LC',
            'max_quota' => 20,
            'enrolled_participants' => [
                ['nik' => 'EMP-DUP-02', 'name' => 'Karyawan Batch Dua', 'position' => 'Staff'],
            ],
        ])->assertStatus(201);

        $batch2Id = $resBatch2->json('class.id');

        // Class detail for Batch 2 reports EMP-DUP-01 in other_batch_enrollments and /enroll rejects EMP-DUP-01
        $batch2Detail = $this->getJson("/api/classes/{$batch2Id}")->assertOk();
        $otherNiks = collect($batch2Detail->json('other_batch_enrollments'))->pluck('nik')->all();
        $this->assertContains('EMP-DUP-01', $otherNiks);

        $this->postJson("/api/classes/{$batch2Id}/enroll", [
            'participants' => [
                ['nik' => 'EMP-DUP-01', 'name' => 'Karyawan Batch Satu', 'position' => 'Staff'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['enrolled_participants']);
    }

    public function test_attendance_auto_transfers_participant_from_another_batch_and_preserves_after_class_update(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'PRG-TST-XFER',
            'title' => 'Cross-Batch Attendance Transfer Program',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'start_date' => '2026-05-10',
            'end_date' => '2026-05-20',
            'is_submit' => true,
        ])->assertStatus(201);

        $programId = $resProg->json('program.id');

        // Batch 1: Rudi & Siska
        $resB1 = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 1',
            'method' => 'In-Classroom',
            'start_date' => '2026-05-10',
            'end_date' => '2026-05-11',
            'location_or_url' => 'Ruang 1',
            'max_quota' => 20,
            'sessions' => [
                ['session_number' => 1, 'topic' => 'Sesi 1 B1', 'day' => 1],
            ],
            'enrolled_participants' => [
                ['nik' => 'NIK-RUDI', 'name' => 'Rudi', 'position' => 'Staff'],
                ['nik' => 'NIK-SISKA', 'name' => 'Siska', 'position' => 'Staff'],
            ],
        ])->assertStatus(201);
        $batch1Id = $resB1->json('class.id');

        // Batch 2: Anto & Toni
        $resB2 = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 2',
            'method' => 'In-Classroom',
            'start_date' => '2026-05-15',
            'end_date' => '2026-05-16',
            'location_or_url' => 'Ruang 2',
            'max_quota' => 20,
            'sessions' => [
                ['session_number' => 1, 'topic' => 'Sesi 1 B2', 'day' => 1],
            ],
            'enrolled_participants' => [
                ['nik' => 'NIK-ANTO', 'name' => 'Anto', 'position' => 'Staff'],
                ['nik' => 'NIK-TONI', 'name' => 'Toni', 'position' => 'Staff'],
            ],
        ])->assertStatus(201);
        $batch2Id = $resB2->json('class.id');
        $batch2SessionId = $resB2->json('class.sessions.0.id');

        // Record Rudi as HADIR in Batch 1 first (simulate prior status before he showed up in Batch 2)
        $rudiEnrollment = ClassEnrollment::where('training_class_id', $batch1Id)
            ->where('nik', 'NIK-RUDI')
            ->firstOrFail();

        // Give Rudi a per-employee budget linked to Batch 1
        ProgramEmployeeBudget::create([
            'training_program_id' => $programId,
            'training_class_id' => $batch1Id,
            'class_enrollment_id' => $rudiEnrollment->id,
            'nik' => 'NIK-RUDI',
            'employee_name' => 'Rudi',
            'budget_key' => 'budget_hotel',
            'amount' => 500000,
        ]);

        // Now save attendance in Batch 2 including Rudi (by NIK/enrollment_id from Batch 1)
        $resAtt = $this->postJson("/api/classes/{$batch2Id}/attendance", [
            'session_id' => $batch2SessionId,
            'attendances' => [
                ['nik' => 'NIK-ANTO', 'status' => 'HADIR', 'check_in_time' => '08:30 WIB'],
                ['nik' => 'NIK-TONI', 'status' => 'HADIR', 'check_in_time' => '08:31 WIB'],
                ['enrollment_id' => $rudiEnrollment->id, 'nik' => 'NIK-RUDI', 'name' => 'Rudi', 'status' => 'HADIR', 'check_in_time' => '08:35 WIB'],
            ],
        ])->assertOk();

        $this->assertCount(1, $resAtt->json('transferred_participants'));
        $this->assertSame('NIK-RUDI', $resAtt->json('transferred_participants.0.nik'));
        $this->assertSame('Batch 1', $resAtt->json('transferred_participants.0.from_batch'));

        // Batch 1 now only has Siska (enrolled_count = 1), Batch 2 has Anto, Toni, Rudi (enrolled_count = 3)
        $this->assertDatabaseHas('training_classes', ['id' => $batch1Id, 'enrolled_count' => 1]);
        $this->assertDatabaseHas('training_classes', ['id' => $batch2Id, 'enrolled_count' => 3]);
        $this->assertDatabaseHas('class_enrollments', [
            'id' => $rudiEnrollment->id,
            'training_class_id' => $batch2Id,
            'attendance_percentage' => 100.0,
        ]);
        $this->assertDatabaseHas('program_employee_budgets', [
            'class_enrollment_id' => $rudiEnrollment->id,
            'training_class_id' => $batch2Id,
        ]);

        // Saving Class Edit ("Save Changes") afterwards must preserve Rudi's attendance record & percentage
        $batch2Enrollments = ClassEnrollment::where('training_class_id', $batch2Id)->get();
        $this->putJson("/api/classes/{$batch2Id}", [
            'batch_name' => 'Batch 2 Updated',
            'enrolled_participants' => $batch2Enrollments->map(fn ($e) => [
                'id' => $e->id,
                'nik' => $e->nik,
                'name' => $e->participant_name,
            ])->all(),
        ])->assertOk();

        $this->assertDatabaseHas('class_enrollments', [
            'id' => $rudiEnrollment->id,
            'training_class_id' => $batch2Id,
            'attendance_percentage' => 100.0,
        ]);
    }

    public function test_program_cannot_be_deleted_when_it_has_classes_or_dependent_inheritance_records(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'PRG-TST-DELGUARD',
            'title' => 'Delete Guard Program',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-05',
            'is_submit' => true,
        ])->assertStatus(201);

        $programId = $resProg->json('program.id');

        // Add a Class Batch with 1 enrolled student
        $resCls = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch Guard 1',
            'method' => 'In-Classroom',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-02',
            'location_or_url' => 'Ruang 1',
            'max_quota' => 15,
            'enrolled_participants' => [
                ['nik' => 'EMP-DEL-1', 'name' => 'Peserta Guard', 'position' => 'Staff'],
            ],
        ])->assertStatus(201);
        $classId = $resCls->json('class.id');

        // Program listing includes classes_count = 1
        $listed = collect($this->getJson('/api/programs')->assertOk()->json('programs'))
            ->firstWhere('id', $programId);
        $this->assertSame(1, $listed['classes_count']);

        // Attempting to delete Program while Class exists must be blocked (422)
        $this->deleteJson("/api/programs/{$programId}")
            ->assertStatus(422)
            ->assertJsonPath('dependencies.classes_count', 1)
            ->assertJsonPath('dependencies.enrollments_count', 1);

        $this->assertDatabaseHas('training_programs', ['id' => $programId]);

        // Deleting the Class first allows Program deletion afterwards
        $this->deleteJson("/api/classes/{$classId}")->assertOk();

        $this->deleteJson("/api/programs/{$programId}")->assertOk();
        $this->assertDatabaseMissing('training_programs', ['id' => $programId]);
    }

    public function test_class_attachment_upload_and_secure_download(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        Storage::fake('private');

        $file = UploadedFile::fake()->create('Panduan_Modul_Cyber.pdf', 120, 'application/pdf');
        $uploadRes = $this->postJson('/api/classes/upload-attachment', [
            'file' => $file,
            'type' => 'material',
        ])->assertOk();

        $filePath = $uploadRes->json('file_path');
        $fileName = $uploadRes->json('file_name');
        $this->assertStringStartsWith('attachments/classes/docs/', $filePath);
        $this->assertSame('Panduan_Modul_Cyber.pdf', $fileName);
        Storage::disk('private')->assertExists($filePath);

        // Authorized download succeeds with original requested name
        $downloadRes = $this->get('/api/classes/attachment/download?path='.urlencode($filePath).'&name='.urlencode($fileName));
        $downloadRes->assertOk();
        $this->assertStringContainsString('Panduan_Modul_Cyber.pdf', (string) $downloadRes->headers->get('content-disposition'));

        // Path traversal outside attachments/classes/ is blocked
        $this->getJson('/api/classes/attachment/download?path='.urlencode('../../.env'))
            ->assertStatus(422);
    }

    public function test_cross_batch_transfer_blocks_subsequent_session_conflict_and_preserves_earlier_sessions(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'PRG-TST-SESSGUARD',
            'title' => 'Session Conflict Guard Program',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-20',
            'is_submit' => true,
        ])->assertStatus(201);

        $programId = $resProg->json('program.id');

        $resB1 = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 1',
            'method' => 'In-Classroom',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-02',
            'location_or_url' => 'Ruang 1',
            'max_quota' => 20,
            'sessions' => [
                ['session_number' => 1, 'topic' => 'MAT-001 Hari 1', 'day' => 1],
                ['session_number' => 2, 'topic' => 'MAT-002 Hari 2', 'day' => 2],
            ],
            'enrolled_participants' => [
                ['nik' => 'NIK-RUDI-EARLY', 'name' => 'Rudi Earlier', 'position' => 'Staff'],
                ['nik' => 'NIK-SISKA-LATER', 'name' => 'Siska Subsequent', 'position' => 'Staff'],
            ],
        ])->assertStatus(201);
        $batch1Id = $resB1->json('class.id');
        $b1Sess1 = $resB1->json('class.sessions.0.id');
        $b1Sess2 = $resB1->json('class.sessions.1.id');

        $resB2 = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 2',
            'method' => 'In-Classroom',
            'start_date' => '2026-07-10',
            'end_date' => '2026-07-11',
            'location_or_url' => 'Ruang 2',
            'max_quota' => 20,
            'sessions' => [
                ['session_number' => 1, 'topic' => 'MAT-001 Hari 1', 'day' => 1],
                ['session_number' => 2, 'topic' => 'MAT-002 Hari 2', 'day' => 2],
            ],
            'enrolled_participants' => [
                ['nik' => 'NIK-ANTO-B2', 'name' => 'Anto Batch2', 'position' => 'Staff'],
            ],
        ])->assertStatus(201);
        $batch2Id = $resB2->json('class.id');
        $b2Sess1 = $resB2->json('class.sessions.0.id');
        $b2Sess2 = $resB2->json('class.sessions.1.id');

        $rudiEnr = ClassEnrollment::where('training_class_id', $batch1Id)->where('nik', 'NIK-RUDI-EARLY')->firstOrFail();
        $siskaEnr = ClassEnrollment::where('training_class_id', $batch1Id)->where('nik', 'NIK-SISKA-LATER')->firstOrFail();

        // Rudi attended Session 1 in Batch 1; Siska attended Session 2 (subsequent) in Batch 1
        $this->postJson("/api/classes/{$batch1Id}/attendance", [
            'session_id' => $b1Sess1,
            'attendances' => [
                ['enrollment_id' => $rudiEnr->id, 'status' => 'HADIR'],
            ],
        ])->assertOk();

        $this->postJson("/api/classes/{$batch1Id}/attendance", [
            'session_id' => $b1Sess2,
            'attendances' => [
                ['enrollment_id' => $siskaEnr->id, 'status' => 'HADIR'],
            ],
        ])->assertOk();

        // 1. Siska ALREADY attended Session 2 in Batch 1 -> trying to move her into Batch 2 Session 1 is BLOCKED (422)
        $this->postJson("/api/classes/{$batch2Id}/attendance", [
            'session_id' => $b2Sess1,
            'attendances' => [
                ['enrollment_id' => $siskaEnr->id, 'nik' => 'NIK-SISKA-LATER', 'status' => 'HADIR'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['attendances']);

        // Siska remains in Batch 1
        $this->assertDatabaseHas('class_enrollments', ['id' => $siskaEnr->id, 'training_class_id' => $batch1Id]);

        // 2. Rudi ONLY attended earlier Session 1 in Batch 1 -> attending Session 2 in Batch 2 auto-moves him and keeps Session 1 HADIR (100%)
        $this->postJson("/api/classes/{$batch2Id}/attendance", [
            'session_id' => $b2Sess2,
            'attendances' => [
                ['enrollment_id' => $rudiEnr->id, 'nik' => 'NIK-RUDI-EARLY', 'status' => 'HADIR'],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('class_enrollments', [
            'id' => $rudiEnr->id,
            'training_class_id' => $batch2Id,
            'attendance_percentage' => 100.0,
        ]);
        $this->assertDatabaseHas('class_attendances', [
            'class_enrollment_id' => $rudiEnr->id,
            'training_class_id' => $batch2Id,
            'class_session_id' => $b2Sess1,
            'status' => 'HADIR',
        ]);
        $this->assertDatabaseHas('class_attendances', [
            'class_enrollment_id' => $rudiEnr->id,
            'training_class_id' => $batch2Id,
            'class_session_id' => $b2Sess2,
            'status' => 'HADIR',
        ]);
    }

    public function test_two_way_material_day_facilitator_and_module_sync_across_program_and_classes(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // 1. Create Program with initial Material 1 (Day 1)
        $resProg = $this->postJson('/api/programs', [
            'program_code' => 'PRG-SYNC-01',
            'title' => 'Two-Way Material Sync Program',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'materials' => [
                [
                    'material_code' => 'MAT-SYNC-1',
                    'material_name' => 'Initial Topic One',
                    'day' => 1,
                ],
            ],
            'is_submit' => true,
        ])->assertStatus(201);
        $programId = $resProg->json('program.id');

        // 2. Create Batch 1 (session_date 2026-08-01, hours 3) and Batch 2 (session_date 2026-08-10, hours 4)
        $resB1 = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 1 Sync',
            'method' => 'In-Classroom',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-03',
            'location_or_url' => 'Ruang A',
            'max_quota' => 20,
            'sessions' => [
                [
                    'material_code' => 'MAT-SYNC-1',
                    'topic' => 'Initial Topic One',
                    'day' => 1,
                    'session_date' => '2026-08-01',
                    'duration_hours' => 3,
                    'trainer_name' => 'Trainer Awal',
                ],
            ],
        ])->assertStatus(201);
        $batch1Id = $resB1->json('class.id');
        $b1SessId = $resB1->json('class.sessions.0.id');

        $resB2 = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 2 Sync',
            'method' => 'In-Classroom',
            'start_date' => '2026-08-10',
            'end_date' => '2026-08-12',
            'location_or_url' => 'Ruang B',
            'max_quota' => 20,
            'sessions' => [
                [
                    'material_code' => 'MAT-SYNC-1',
                    'topic' => 'Initial Topic One',
                    'day' => 1,
                    'session_date' => '2026-08-10',
                    'duration_hours' => 4,
                    'trainer_name' => 'Trainer Awal',
                ],
            ],
        ])->assertStatus(201);
        $batch2Id = $resB2->json('class.id');

        // 3. Edit Batch 1: change topic, day=2, trainer, module upload + add MAT-SYNC-2
        $this->putJson("/api/classes/{$batch1Id}", [
            'sessions' => [
                [
                    'id' => $b1SessId,
                    'material_code' => 'MAT-SYNC-1',
                    'topic' => 'Updated Topic From Class',
                    'day' => 2,
                    'session_date' => '2026-08-02',
                    'duration_hours' => 3,
                    'trainer_name' => 'Facilitator Synced',
                    'location_or_url' => 'attachments/classes/modul_synced.pdf',
                    'material_file_name' => 'modul_synced.pdf',
                ],
                [
                    'material_code' => 'MAT-SYNC-2',
                    'topic' => 'Added Material From Class',
                    'day' => 3,
                    'session_date' => '2026-08-03',
                    'duration_hours' => 2,
                    'trainer_name' => 'Facilitator Two',
                ],
            ],
        ])->assertOk();

        // Assert Parent Program synced
        $program = TrainingProgram::findOrFail($programId);
        $this->assertCount(2, $program->materials);
        $this->assertEquals('Updated Topic From Class', $program->materials[0]['material_name']);
        $this->assertEquals(2, $program->materials[0]['day']);
        $this->assertEquals('Facilitator Synced', $program->materials[0]['trainer_name']);
        $this->assertEquals('attachments/classes/modul_synced.pdf', $program->materials[0]['location_or_url']);
        $this->assertEquals('MAT-SYNC-2', $program->materials[1]['material_code']);

        // Assert Sibling Batch 2 synced materials/day/trainer/module while preserving Batch 2's session_date (2026-08-10) & duration_hours (4)
        $resB2Show = $this->getJson("/api/classes/{$batch2Id}")->assertOk();
        $b2Sessions = $resB2Show->json('class.sessions');
        $this->assertCount(2, $b2Sessions);
        $this->assertEquals('Updated Topic From Class', $b2Sessions[0]['topic']);
        $this->assertEquals(2, $b2Sessions[0]['day']);
        $this->assertEquals('Facilitator Synced', $b2Sessions[0]['trainer_name']);
        $this->assertEquals('attachments/classes/modul_synced.pdf', $b2Sessions[0]['location_or_url']);
        $this->assertStringStartsWith('2026-08-10', $b2Sessions[0]['session_date']);
        $this->assertEquals(4.0, (float) $b2Sessions[0]['duration_hours']);
        $this->assertEquals('Added Material From Class', $b2Sessions[1]['topic']);

        // 4. Reverse sync: Edit Program (rename material 1, change day=1, remove material 2) -> propagates to Batch 1 & Batch 2 while preserving each batch's dates & hours
        $this->putJson("/api/programs/{$programId}", [
            'materials' => [
                [
                    'material_code' => 'MAT-SYNC-1',
                    'material_name' => 'Program Master Topic Final',
                    'day' => 1,
                    'trainer_name' => 'Facilitator Final',
                    'location_or_url' => 'attachments/classes/modul_synced.pdf',
                    'material_file_name' => 'modul_synced.pdf',
                ],
            ],
        ])->assertOk();

        $b1Final = $this->getJson("/api/classes/{$batch1Id}")->assertOk()->json('class.sessions');
        $b2Final = $this->getJson("/api/classes/{$batch2Id}")->assertOk()->json('class.sessions');
        $this->assertCount(1, $b1Final);
        $this->assertCount(1, $b2Final);
        $this->assertEquals('Program Master Topic Final', $b1Final[0]['topic']);
        $this->assertEquals(1, $b1Final[0]['day']);
        $this->assertStringStartsWith('2026-08-02', $b1Final[0]['session_date']);
        $this->assertEquals(3.0, (float) $b1Final[0]['duration_hours']);
        $this->assertEquals('Program Master Topic Final', $b2Final[0]['topic']);
        $this->assertEquals('Facilitator Final', $b2Final[0]['trainer_name']);
        $this->assertStringStartsWith('2026-08-10', $b2Final[0]['session_date']);
        $this->assertEquals(4.0, (float) $b2Final[0]['duration_hours']);
    }
}
