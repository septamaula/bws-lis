<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('financial_transactions', 'items')) {
            Schema::table('financial_transactions', function (Blueprint $table) {
                $table->json('items')->nullable()->after('receipt_attachment_url');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('financial_transactions', 'items')) {
            Schema::table('financial_transactions', function (Blueprint $table) {
                $table->dropColumn('items');
            });
        }
    }
};
