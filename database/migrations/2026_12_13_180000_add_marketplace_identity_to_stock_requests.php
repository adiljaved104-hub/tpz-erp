<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_requests', function (Blueprint $table): void {
            $table->foreignId('marketplace_platform_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('marketplace_order_number')->nullable();
            $table->string('marketplace_identity_hash', 64)->nullable()->index();
            $table->string('order_request_key', 80)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('stock_requests', function (Blueprint $table): void {
            $table->dropForeign(['marketplace_platform_id']);
            $table->dropColumn(['marketplace_platform_id', 'marketplace_order_number', 'marketplace_identity_hash', 'order_request_key']);
        });
    }
};
