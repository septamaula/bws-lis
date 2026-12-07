<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('categories') && ! Schema::hasColumn('categories', 'main_category')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->string('main_category', 100)->nullable()->after('code');
            });

            // Backfill sensible default Main Categories for existing categories
            $defaults = [
                'CAT-OPS' => 'Operasional',
                'CAT-CRD' => 'Kredit',
                'CAT-RSK' => 'Risiko & Kepatuhan',
                'CAT-IT' => 'IT',
                'CAT-LDR' => 'Kepemimpinan',
            ];

            foreach ($defaults as $code => $main) {
                DB::table('categories')->where('code', $code)->update(['main_category' => $main]);
            }

            DB::table('categories')
                ->whereNull('main_category')
                ->where('name', 'like', '%Teknologi%')
                ->update(['main_category' => 'IT']);
            DB::table('categories')
                ->whereNull('main_category')
                ->where('name', 'like', '%Operasional%')
                ->update(['main_category' => 'Operasional']);
            DB::table('categories')
                ->whereNull('main_category')
                ->where('name', 'like', '%Kredit%')
                ->update(['main_category' => 'Kredit']);
            DB::table('categories')
                ->whereNull('main_category')
                ->where('name', 'like', '%Risiko%')
                ->update(['main_category' => 'Risiko & Kepatuhan']);
            DB::table('categories')
                ->whereNull('main_category')
                ->where('name', 'like', '%Kepemimpinan%')
                ->update(['main_category' => 'Kepemimpinan']);
        }

        if (! Schema::hasTable('tna_budget_transfers')) {
            Schema::create('tna_budget_transfers', function (Blueprint $table) {
                $table->id();
                $table->string('transfer_code', 50)->unique();
                $table->foreignId('tna_proposal_id')->constrained('tna_proposals')->cascadeOnDelete();
                $table->foreignId('source_tna_item_id')->constrained('tna_items')->cascadeOnDelete();
                $table->foreignId('destination_tna_item_id')->constrained('tna_items')->cascadeOnDelete();
                $table->string('source_program_name', 255);
                $table->string('destination_program_name', 255);
                $table->decimal('transfer_amount', 15, 2);
                $table->decimal('source_budget_before', 15, 2);
                $table->decimal('source_realization_at_transfer', 15, 2)->default(0);
                $table->decimal('source_remaining_before', 15, 2);
                $table->decimal('source_budget_after', 15, 2);
                $table->decimal('source_remaining_after', 15, 2);
                $table->decimal('dest_budget_before', 15, 2);
                $table->decimal('dest_realization_at_transfer', 15, 2)->default(0);
                $table->decimal('dest_remaining_before', 15, 2);
                $table->decimal('dest_budget_after', 15, 2);
                $table->decimal('dest_remaining_after', 15, 2);
                $table->text('reason')->nullable();
                $table->foreignId('transferred_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('transferred_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tna_budget_transfers');

        if (Schema::hasTable('categories') && Schema::hasColumn('categories', 'main_category')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->dropColumn('main_category');
            });
        }
    }
};
