<?php

namespace Tests\Feature;

use App\Models\ClassEnrollment;
use App\Models\Competency;
use App\Models\EmployeeCompetency;
use App\Models\EmployeeCompetencyHistory;
use App\Models\Karyawan;
use App\Models\PositionCompetency;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompetencyModuleFlowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_dictionary_employee_aggregation_and_training_completion_sync(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // 1. Create test employee with a specific jabatan
        $jabatan = 'Senior Cloud Architect Test';
        $karyawan = Karyawan::create([
            'nik' => '998877',
            'nama' => 'Siti Aminah Test',
            'nama_panggilan' => 'Siti',
            'jk' => 'P',
            'email' => 'siti.architect.test@bws.co.id',
            'departemen' => 'Divisi Teknologi Informasi',
            'jabatan' => $jabatan,
            'kantor_cabang' => 'Kantor Pusat',
            'golongan' => 'Officer',
            'st_kerja' => 'AKTIF',
            'is_active' => true,
        ]);

        // 2. Create 2 active competencies (A & B)
        $compA = Competency::create([
            'code' => 'KMP-TST-A',
            'name' => 'Cloud Resilience',
            'level' => 3,
            'level_label' => 'Level 3 - Lanjutan',
            'cluster' => 'IT',
            'is_active' => true,
        ]);
        $compB = Competency::create([
            'code' => 'KMP-TST-B',
            'name' => 'Zero Trust IAM',
            'level' => 2,
            'level_label' => 'Level 2 - Menengah',
            'cluster' => 'IT',
            'is_active' => true,
        ]);

        // 3. Configure Kamus Kompetensi for jabatan: requires Comp A (Lv.3) & Comp B (Lv.2)
        $this->putJson('/api/competencies/dictionary/sync-position', [
            'jabatan' => $jabatan,
            'items' => [
                ['competency_id' => $compA->id, 'required_level' => 3, 'is_mandatory' => true],
                ['competency_id' => $compB->id, 'required_level' => 2, 'is_mandatory' => true],
            ],
        ])->assertOk();

        // Assign only Comp B at Level 1 manually to Siti -> expect 0% readiness (1 below level, 1 missing)
        $this->postJson("/api/competencies/employees/{$karyawan->karyawan_id}", [
            'competency_id' => $compB->id,
            'current_level' => 1,
            'source' => 'ASSESSMENT',
            'notes' => 'Baseline assessment',
        ])->assertOk();

        $resDash = $this->getJson('/api/competencies/dashboard?jabatan='.urlencode($jabatan))->assertOk();
        $empAgg = collect($resDash->json('employee_aggregations'))->firstWhere('karyawan_id', $karyawan->karyawan_id);

        $this->assertNotNull($empAgg);
        $this->assertSame(2, $empAgg['required_count']);
        $this->assertSame(0, $empAgg['met_count']);
        $this->assertSame(1, $empAgg['below_level_count']);
        $this->assertSame(1, $empAgg['missing_count']);
        $this->assertSame(0.0, (float) $empAgg['readiness_pct']);

        // 4. Create a TrainingProgram mapped to Comp A (Lv.3) & Comp B (Lv.2) + a Class + Enrolled Siti
        $program = TrainingProgram::create([
            'program_code' => 'PRG-TST-SYNC',
            'title' => 'Cloud & Zero Trust Mastery',
            'category' => 'Teknologi Informasi & Keamanan Siber',
            'year' => 2026,
            'competencies' => [
                ['id' => $compA->id, 'code' => $compA->code, 'name' => $compA->name, 'level' => 3],
                ['id' => $compB->id, 'code' => $compB->code, 'name' => $compB->name, 'level' => 2],
            ],
            'status' => 'APPROVED',
            'created_by' => $admin->id,
        ]);

        $class = TrainingClass::create([
            'program_id' => $program->id,
            'class_code' => 'CLS-TST-SYNC-B1',
            'batch_name' => 'Batch 1 Sync',
            'method' => 'In-Classroom',
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-02',
            'location_or_url' => 'BWS LC',
            'max_quota' => 20,
            'passing_grade' => 70,
            'dual_control_status' => 'APPROVED',
            'maker_id' => $admin->id,
        ]);

        $enrollment = ClassEnrollment::create([
            'training_class_id' => $class->id,
            'nik' => $karyawan->nik,
            'participant_name' => $karyawan->nama,
            'position' => $karyawan->jabatan,
            'department' => $karyawan->departemen,
            'attendance_percentage' => 100,
            'completion_status' => 'ENROLLED',
        ]);

        // 5. Save passing scores -> automatically upgrades Siti's Comp A (Lv.3) & Comp B (Lv.2) + records history!
        $this->postJson("/api/classes/{$class->id}/evaluation/scores", [
            'scores' => [
                [
                    'enrollment_id' => $enrollment->id,
                    'pre_test_score' => 60,
                    'post_test_score' => 90,
                    'task_score' => 88,
                ],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('employee_competencies', [
            'karyawan_id' => $karyawan->karyawan_id,
            'competency_id' => $compA->id,
            'current_level' => 3,
            'source' => 'TRAINING',
            'last_training_class_id' => $class->id,
        ]);

        $this->assertDatabaseHas('employee_competencies', [
            'karyawan_id' => $karyawan->karyawan_id,
            'competency_id' => $compB->id,
            'current_level' => 2,
            'source' => 'TRAINING',
        ]);

        $this->assertGreaterThanOrEqual(
            2,
            EmployeeCompetencyHistory::where('karyawan_id', $karyawan->karyawan_id)
                ->where('source', 'TRAINING')
                ->count()
        );

        // Verify Aggregation Dashboard now reports 100% READY
        $resDashAfter = $this->getJson('/api/competencies/dashboard?jabatan='.urlencode($jabatan))->assertOk();
        $empAggAfter = collect($resDashAfter->json('employee_aggregations'))->firstWhere('karyawan_id', $karyawan->karyawan_id);
        $this->assertSame(100.0, (float) $empAggAfter['readiness_pct']);
        $this->assertSame('READY', $empAggAfter['overall_status']);

        // Verify Employee Show endpoint returns training history & competency progression history
        $resEmp = $this->getJson("/api/competencies/employees/{$karyawan->karyawan_id}")->assertOk();
        $this->assertCount(1, $resEmp->json('training_history'));
        $this->assertSame('PASSED', $resEmp->json('training_history.0.completion_status'));
        $this->assertGreaterThanOrEqual(3, count($resEmp->json('competency_histories')));
    }
}
