<?php

namespace Tests\Feature;

use App\Models\Competency;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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

        $enrollIds = \App\Models\ClassEnrollment::where('training_class_id', $resClass->json('class.id'))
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
}
