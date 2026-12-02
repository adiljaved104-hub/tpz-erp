<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_platforms', function (Blueprint $table): void {
            $table->boolean('automatic_tax_invoice_enabled')->default(false);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('invoice_customer_name')->nullable();
            $table->text('invoice_customer_address')->nullable();
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->text('invoice_description')->nullable();
        });
        Schema::create('marketplace_order_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->foreignId('tax_invoice_id')->nullable()->unique()->constrained('tax_invoices')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->string('reserved_invoice_number')->nullable()->unique();
            $table->string('status', 30)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error_code', 80)->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // Initial opt-in uses immutable platform codes, never display-name tests.
        // New platforms (including these codes created later) default OFF.
        // No historical order, invoice, stock, or permission records are changed.
        DB::table('marketplace_platforms')->whereIn('code', ['amazon', 'amazon_uae', 'temu', 'trendyol'])
            ->update(['automatic_tax_invoice_enabled' => true]);
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_order_invoices');
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('invoice_description'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['invoice_customer_name', 'invoice_customer_address']));
        Schema::table('marketplace_platforms', fn (Blueprint $table) => $table->dropColumn('automatic_tax_invoice_enabled'));
    }
};
