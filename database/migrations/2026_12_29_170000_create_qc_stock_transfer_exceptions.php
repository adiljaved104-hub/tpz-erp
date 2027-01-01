<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qc_stock_transfer_exceptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_transfer_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('destination_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->unsignedInteger('requested_quantity');
            $table->unsignedInteger('quantity');
            $table->text('reason');
            $table->foreignId('approved_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at');
            $table->uuid('idempotency_key')->unique('qc_transfer_exception_key_uq');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('revocation_reason')->nullable();
            $table->index(['stock_transfer_id', 'stock_transfer_item_id', 'revoked_at'], 'qc_transfer_exception_active_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('qc_stock_transfer_exceptions') && DB::table('qc_stock_transfer_exceptions')->exists()) {
            throw new RuntimeException('Rollback refused: QC transfer exception history must be retained.');
        }

        Schema::dropIfExists('qc_stock_transfer_exceptions');
    }
};
