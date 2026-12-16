<?php

namespace Tests\Feature;

use App\Models\TrainingClass;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProgramExecutionTypeFlowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_open_for_all_program_allows_multiple_classes_unlocked_participants_and_per_class_materials(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // 1. Create Open for All program with 2 default template materials
        $resCreate = $this->postJson('/api/programs', [
            'program_code' => 'D26_OFA_001',
            'title' => 'Sosialisasi APU-PPT & Anti-Fraud Nasional',
            'category' => 'Kepatuhan & Risiko',
            'execution_type' => 'OPEN_FOR_ALL',
            'program_type' => 'In-House Training',
            'method' => 'Virtual',
            'location' => 'Zoom Corporate BWS',
            'facilitator' => 'Tim Kepatuhan BWS',
            'start_date' => '2026-06-10',
            'end_date' => '2026-06-20',
            'duration_days' => 2,
            'duration_hours' => 6,
            'materials' => [
                [
                    'material_code' => 'MAT-OFA-1',
                    'material_name' => 'Regulasi APU-PPT Terbaru',
                    'day' => 1,
                ],
                [
                    'material_code' => 'MAT-OFA-2',
                    'material_name' => 'Deteksi Dini Transaksi Mencurigakan',
                    'day' => 2,
                ],
            ],
        ]);

        $resCreate->assertStatus(201)
            ->assertJsonPath('program.execution_type', 'OPEN_FOR_ALL');

        $programId = $resCreate->json('program.id');
        $classes = $resCreate->json('program.classes');
        $this->assertCount(1, $classes);

        $firstClassId = $classes[0]['id'];
        $this->assertTrue((bool) $classes[0]['is_unlimited']);
        $this->assertNull($classes[0]['max_quota']);
        $this->assertSame(2, $classes[0]['sessions_count']);

        // 2. User can manually create additional classes under Open for All with custom materials
        $resSecondClass = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Kelas Khusus Cabang & Custom Materi',
            'method' => 'Virtual',
            'start_date' => '2026-06-12',
            'end_date' => '2026-06-12',
            'location_or_url' => 'Zoom BWS 2',
            'sessions' => [
                [
                    'material_code' => 'MAT-OFA-CUSTOM',
                    'session_name' => 'Studi Kasus Anti-Fraud Cabang',
                    'topic' => 'Studi Kasus Anti-Fraud Cabang',
                    'day' => 1,
                    'duration_hours' => 3,
                ],
            ],
        ]);
        $resSecondClass->assertStatus(201)
            ->assertJsonPath('class.is_unlimited', true)
            ->assertJsonPath('class.max_quota', null);

        $secondClassId = $resSecondClass->json('class.id');

        // Verify Class 1 keeps its 2 original materials while Class 2 has its own custom material
        $class1 = TrainingClass::with('sessions')->findOrFail($firstClassId);
        $class2 = TrainingClass::with('sessions')->findOrFail($secondClassId);
        $this->assertCount(2, $class1->sessions);
        $this->assertSame('Regulasi APU-PPT Terbaru', $class1->sessions[0]->topic);
        $this->assertCount(1, $class2->sessions);
        $this->assertSame('Studi Kasus Anti-Fraud Cabang', $class2->sessions[0]->topic);

        // 3. Updating program template materials must NOT overwrite Class 1 or Class 2 custom sessions
        $resUpdate = $this->putJson("/api/programs/{$programId}", [
            'execution_type' => 'OPEN_FOR_ALL',
            'materials' => [
                [
                    'material_code' => 'MAT-OFA-NEW',
                    'material_name' => 'Template Baru Program',
                    'day' => 1,
                ],
            ],
        ]);
        $resUpdate->assertOk();

        $this->assertCount(2, TrainingClass::with('sessions')->findOrFail($firstClassId)->sessions);
        $this->assertCount(1, TrainingClass::with('sessions')->findOrFail($secondClassId)->sessions);

        // 4. Bulk enrollment works without quota cap AND same participant is NOT locked across classes
        $bulkParticipants = [];
        for ($i = 1; $i <= 5; $i++) {
            $bulkParticipants[] = [
                'nik' => "OFA900{$i}",
                'name' => "Peserta OFA {$i}",
                'department' => 'Cabang Jakarta',
                'branch' => 'KCU Sudirman',
                'position' => 'Staff',
            ];
        }

        $this->postJson("/api/classes/{$firstClassId}/enroll", [
            'participants' => $bulkParticipants,
        ])->assertOk()->assertJsonPath('enrolled_count', 5);

        $this->postJson("/api/classes/{$secondClassId}/enroll", [
            'participants' => [$bulkParticipants[0]],
        ])->assertOk()->assertJsonPath('enrolled_count', 1);

        // 5. GET /api/programs/{id} returns classes eager-loaded with each class's own sessions (split per class)
        $resDetail = $this->getJson("/api/programs/{$programId}");
        $resDetail->assertOk();
        $detailClasses = collect($resDetail->json('program.classes'))->keyBy('id');
        $this->assertCount(2, $detailClasses[$firstClassId]['sessions']);
        $this->assertCount(1, $detailClasses[$secondClassId]['sessions']);
        $this->assertSame('Studi Kasus Anti-Fraud Cabang', $detailClasses[$secondClassId]['sessions'][0]['topic']);
    }

    public function test_batch_program_allows_multiple_classes_with_quotas(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $resCreate = $this->postJson('/api/programs', [
            'program_code' => 'D26_BTH_001',
            'title' => 'Pelatihan Analis Kredit Perbankan',
            'category' => 'Perkreditan',
            'execution_type' => 'BATCH',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-15',
        ]);

        $resCreate->assertStatus(201)
            ->assertJsonPath('program.execution_type', 'BATCH');
        $this->assertCount(0, $resCreate->json('program.classes'));

        $programId = $resCreate->json('program.id');

        $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 1',
            'method' => 'In-Classroom',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-03',
            'location_or_url' => 'Ruang 101',
            'max_quota' => 25,
        ])->assertStatus(201)
            ->assertJsonPath('class.is_unlimited', false)
            ->assertJsonPath('class.max_quota', 25);

        $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Batch 2',
            'method' => 'In-Classroom',
            'start_date' => '2026-07-08',
            'end_date' => '2026-07-10',
            'location_or_url' => 'Ruang 102',
            'max_quota' => 30,
        ])->assertStatus(201)
            ->assertJsonPath('class.is_unlimited', false)
            ->assertJsonPath('class.max_quota', 30);
    }
}
