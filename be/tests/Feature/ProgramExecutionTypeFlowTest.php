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

    public function test_open_for_all_program_auto_creates_single_unlimited_class_and_syncs_materials(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // 1. Create Open for All program with 2 materials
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
            'end_date' => '2026-06-11',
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

        $singleClassId = $classes[0]['id'];
        $this->assertTrue((bool) $classes[0]['is_unlimited']);
        $this->assertNull($classes[0]['max_quota']);
        $this->assertSame(2, $classes[0]['sessions_count']);

        // 2. Attempting to create a 2nd class for the Open for All program must be rejected
        $resSecondClass = $this->postJson('/api/classes', [
            'program_id' => $programId,
            'batch_name' => 'Gelombang Tambahan',
            'method' => 'Virtual',
            'start_date' => '2026-06-12',
            'end_date' => '2026-06-12',
            'location_or_url' => 'Zoom BWS',
        ]);
        $resSecondClass->assertStatus(422);

        // 3. Updating program materials must auto-sync to the single class sessions
        $resUpdate = $this->putJson("/api/programs/{$programId}", [
            'execution_type' => 'OPEN_FOR_ALL',
            'materials' => [
                [
                    'material_code' => 'MAT-OFA-1',
                    'material_name' => 'Regulasi APU-PPT Terbaru',
                    'day' => 1,
                ],
                [
                    'material_code' => 'MAT-OFA-3',
                    'material_name' => 'Studi Kasus Pelaporan PPATK',
                    'day' => 2,
                ],
                [
                    'material_code' => 'MAT-OFA-4',
                    'material_name' => 'Kuis Evaluasi Kepatuhan',
                    'day' => 2,
                ],
            ],
        ]);
        $resUpdate->assertOk();

        $singleClass = TrainingClass::with('sessions')->findOrFail($singleClassId);
        $this->assertCount(3, $singleClass->sessions);
        $this->assertSame('Studi Kasus Pelaporan PPATK', $singleClass->sessions[1]->topic);

        // 4. Bulk enrollment works without quota cap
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

        $resEnroll = $this->postJson("/api/classes/{$singleClassId}/enroll", [
            'participants' => $bulkParticipants,
        ]);
        $resEnroll->assertOk()
            ->assertJsonPath('enrolled_count', 5);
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
            'end_date' => '2026-07-03',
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
