<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_level') || ! Schema::hasTable('user_access')) {
            return;
        }

        $now = now();
        $roleGrantMap = [
            'HC Learning Head (Checker)' => [
                'approvals/manage',
                'approvals/tna_budget_transfer',
                'approvals/payment_l1',
                'approvals/payment_final',
                'approvals/voucher_claim',
            ],
            'HC Training (Maker)' => [
                'approvals/payment_l1',
            ],
            'Executive' => [
                'approvals/payment_final',
                'approvals/tna_budget_transfer',
            ],
            'HCBP' => [
                'approvals/tna_budget_transfer',
            ],
        ];

        foreach ($roleGrantMap as $levelName => $keys) {
            $lvl = DB::table('user_level')->where('level', $levelName)->first();
            if (! $lvl) {
                continue;
            }
            foreach ($keys as $key) {
                $exists = DB::table('user_access')
                    ->where('level_id', $lvl->level_id)
                    ->where('controller_key', $key)
                    ->exists();
                if (! $exists) {
                    DB::table('user_access')->insert([
                        'level_id' => $lvl->level_id,
                        'controller_key' => $key,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('user_access')) {
            DB::table('user_access')->whereIn('controller_key', [
                'approvals/manage',
                'approvals/tna_budget_transfer',
                'approvals/payment_l1',
                'approvals/payment_final',
                'approvals/voucher_claim',
            ])->delete();
        }
    }
};
