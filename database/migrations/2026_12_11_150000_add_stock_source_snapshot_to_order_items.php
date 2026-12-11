<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->json('stock_source_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('order_items')->whereNotNull('stock_source_snapshot')->exists()) {
            throw new RuntimeException('Rollback refused: recorded Web Sales stock sources must be preserved.');
        }
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('stock_source_snapshot');
        });
    }
};
