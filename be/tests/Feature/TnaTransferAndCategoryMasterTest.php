<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FiscalYear;
use App\Models\TnaItem;
use App\Models\TnaProposal;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TnaTransferAndCategoryMasterTest extends TestCase
{
    use DatabaseTransactions;

    public function test_tna_budget_transfer_succeeds_within_remaining_and_blocks_negative_or_closed(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // Create an open & approved TNA with two items
        $proposal = TnaProposal::create([
            'proposal_code' => 'TNA-2099-BWS',
            'department' => 'Human Capital & Corporate Academy',
            'year' => 2099,
            'proposed_by' => $admin->id,
            'priority' => 'High',
            'total_budget_requested' => 185000000,
            'total_budget_approved' => 185000000,
            'status' => 'APPROVED',
            'tna_status' => 'Aktif',
        ]);

        $source = TnaItem::create([
            'tna_proposal_id' => $proposal->id,
            'category_name' => 'Teknologi Informasi & Keamanan Siber',
            'recommended_program' => 'PRG-CYBER-01 - Cyber Security Defense & Anti-Phishing in Core Banking',
            'competency_gap' => 'Cyber Security Defense',
            'target_audience' => 'IT & Security',
            'budget' => 85000000,
            'estimated_cost' => 85000000,
            'realization_amount' => 78500000,
        ]);

        $dest = TnaItem::create([
            'tna_proposal_id' => $proposal->id,
            'category_name' => 'Teknologi Informasi & Keamanan Siber',
            'recommended_program' => 'Cloud Native Banking Migration & Container Architecture',
            'competency_gap' => 'Cloud Architecture',
            'target_audience' => 'IT Engineering',
            'budget' => 100000000,
            'estimated_cost' => 100000000,
            'realization_amount' => 95000000,
        ]);

        // 1. Attempt to transfer MORE than remaining budget (6,500,000) -> must fail 422 (anti-minus)
        $overResp = $this->postJson('/api/tna/budget-transfers', [
            'tna_proposal_id' => $proposal->id,
            'source_tna_item_id' => $source->id,
            'destination_tna_item_id' => $dest->id,
            'transfer_amount' => 7000000,
            'reason' => 'Test melebihi sisa',
        ]);
        $overResp->assertStatus(422);

        // 2. Valid transfer of Rp 4.000.000
        $okResp = $this->postJson('/api/tna/budget-transfers', [
            'tna_proposal_id' => $proposal->id,
            'source_tna_item_id' => $source->id,
            'destination_tna_item_id' => $dest->id,
            'transfer_amount' => 4000000,
            'reason' => 'Optimalisasi sisa anggaran CYBER-01',
        ]);
        $okResp->assertStatus(201)
            ->assertJsonPath('transfer.source_budget_before', '85000000.00')
            ->assertJsonPath('transfer.source_budget_after', '81000000.00')
            ->assertJsonPath('transfer.source_remaining_after', '2500000.00')
            ->assertJsonPath('transfer.dest_budget_before', '100000000.00')
            ->assertJsonPath('transfer.dest_budget_after', '104000000.00');

        $source->refresh();
        $dest->refresh();
        $this->assertEquals(81000000.0, (float) $source->estimated_cost);
        $this->assertEquals(104000000.0, (float) $dest->estimated_cost);

        // 3. Closed TNA cannot transfer budget
        $proposal->update(['tna_status' => 'Closed']);
        $closedResp = $this->postJson('/api/tna/budget-transfers', [
            'tna_proposal_id' => $proposal->id,
            'source_tna_item_id' => $source->id,
            'destination_tna_item_id' => $dest->id,
            'transfer_amount' => 1000000,
        ]);
        $closedResp->assertStatus(422);
    }

    public function test_category_main_category_and_active_toggle_blocks_inactive_category_in_tna(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // 1. Create category with Main Category
        $createResp = $this->postJson('/api/categories', [
            'code' => 'CAT-CLOUD-TEST',
            'main_category' => 'IT',
            'name' => 'Cloud Infrastructure Test',
            'is_active' => true,
        ]);
        $createResp->assertStatus(201)
            ->assertJsonPath('category.main_category', 'IT');

        $catId = $createResp->json('category.id');

        // 2. Toggle inactive
        $toggleResp = $this->patchJson("/api/categories/{$catId}/toggle-status");
        $toggleResp->assertStatus(200)
            ->assertJsonPath('category.is_active', false);

        // 3. active_only=1 excludes inactive category
        $activeList = $this->getJson('/api/categories?active_only=1')
            ->assertStatus(200)
            ->json('categories');
        $this->assertFalse(collect($activeList)->contains('id', $catId));

        // 4. Attempting to create TNA referencing the inactive category must fail 422
        $tnaResp = $this->postJson('/api/tna', [
            'year' => 2098,
            'department' => 'IT Division',
            'items' => [
                [
                    'category_id' => $catId,
                    'category_name' => 'Cloud Infrastructure Test',
                    'recommended_program' => 'Cloud Security Bootcamp',
                    'budget' => 50000000,
                ],
            ],
        ]);
        $tnaResp->assertStatus(422);
    }

    public function test_fiscal_year_toggle_status_blocks_inactive_year_in_tna(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $fy = FiscalYear::create([
            'year' => 2097,
            'name' => 'Tahun Anggaran 2097',
            'start_date' => '2097-01-01',
            'end_date' => '2097-12-31',
            'total_budget_cap' => 2000000000,
            'status' => 'AKTIF',
            'is_active' => false,
        ]);

        // Toggle inactive (TUTUP_BUKU)
        $this->patchJson("/api/fiscal-years/{$fy->id}/toggle-status")
            ->assertStatus(200)
            ->assertJsonPath('fiscalYear.status', 'TUTUP_BUKU');

        $activeCat = Category::where('is_active', true)->firstOrFail();

        $tnaResp = $this->postJson('/api/tna', [
            'year' => 2097,
            'department' => 'Human Capital',
            'items' => [
                [
                    'category_id' => $activeCat->id,
                    'category_name' => $activeCat->name,
                    'recommended_program' => 'Program Uji Tahun Tutup',
                    'budget' => 25000000,
                ],
            ],
        ]);
        $tnaResp->assertStatus(422);
    }

    public function test_main_category_master_crud_and_inactive_main_blocks_tna(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        // 1. Create Main Category
        $mainResp = $this->postJson('/api/main-categories', [
            'code' => 'MAIN-DATA-TEST',
            'name' => 'Data & Analytics',
            'description' => 'Big Data, BI & AI',
            'is_active' => true,
        ]);
        $mainResp->assertStatus(201)
            ->assertJsonPath('main_category.name', 'Data & Analytics');

        $mainId = $mainResp->json('main_category.id');

        // 2. Link a Category to this Main Category
        $catResp = $this->postJson('/api/categories', [
            'code' => 'CAT-DA-01',
            'main_category_id' => $mainId,
            'name' => 'Enterprise Data Engineering',
            'is_active' => true,
        ]);
        $catResp->assertStatus(201)
            ->assertJsonPath('category.main_category', 'Data & Analytics')
            ->assertJsonPath('category.main_category_id', $mainId);

        $catId = $catResp->json('category.id');

        // 3. Rename Main Category syncs category string
        $this->putJson("/api/main-categories/{$mainId}", [
            'code' => 'MAIN-DATA-TEST',
            'name' => 'Data & AI',
        ])->assertStatus(200);

        $this->assertEquals('Data & AI', Category::find($catId)->main_category);

        // 4. Cannot delete Main Category while linked categories exist
        $this->deleteJson("/api/main-categories/{$mainId}")->assertStatus(422);

        // 5. Deactivating Main Category hides linked Category from active_only and blocks TNA
        $this->patchJson("/api/main-categories/{$mainId}/toggle-status")
            ->assertStatus(200)
            ->assertJsonPath('main_category.is_active', false);

        $activeList = $this->getJson('/api/categories?active_only=1')
            ->assertStatus(200)
            ->json('categories');
        $this->assertFalse(collect($activeList)->contains('id', $catId));

        $this->postJson('/api/tna', [
            'year' => 2096,
            'department' => 'Data Division',
            'items' => [
                [
                    'category_id' => $catId,
                    'category_name' => 'Enterprise Data Engineering',
                    'recommended_program' => 'Lakehouse Training',
                    'budget' => 30000000,
                ],
            ],
        ])->assertStatus(422);
    }

    public function test_tna_saves_and_updates_minimum_regulator_investment(): void
    {
        $admin = User::where('email', 'admin@bws.co.id')->firstOrFail();
        Sanctum::actingAs($admin);

        $cat = \App\Models\Category::firstOrFail();

        $resCreate = $this->postJson('/api/tna', [
            'year' => 2038,
            'tna_status' => 'Aktif',
            'minimum_regulator_investment' => 500000000,
            'department' => 'Human Capital',
            'items' => [
                [
                    'category_id' => $cat->id,
                    'category_name' => $cat->name,
                    'recommended_program' => 'Mandatory AML Training',
                    'budget' => 600000000,
                ],
            ],
        ])->assertStatus(201);

        $proposalId = $resCreate->json('proposal.id');
        $this->assertEquals(500000000.0, (float) $resCreate->json('proposal.minimum_regulator_investment'));

        $resUpdate = $this->putJson("/api/tna/{$proposalId}", [
            'year' => 2038,
            'tna_status' => 'Aktif',
            'minimum_regulator_investment' => 1250000000,
            'items' => [
                [
                    'category_id' => $cat->id,
                    'category_name' => $cat->name,
                    'recommended_program' => 'Mandatory AML Training',
                    'budget' => 1300000000,
                ],
            ],
        ])->assertOk();

        $this->assertEquals(1250000000.0, (float) $resUpdate->json('proposal.minimum_regulator_investment'));
    }
}
