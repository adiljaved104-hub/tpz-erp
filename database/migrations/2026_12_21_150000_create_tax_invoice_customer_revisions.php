<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_invoice_customer_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tax_invoice_id')->constrained('tax_invoices')->restrictOnDelete();
            $table->unsignedInteger('revision_number');
            $table->string('origin_kind', 24);
            $table->string('customer_name');
            $table->text('customer_address')->nullable();
            // Match legacy storage; new amendments retain the 15-digit input rule.
            $table->string('customer_trn', 50)->nullable();
            $table->string('customer_phone', 40)->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('recorded_at');
            $table->uuid('idempotency_key');
            $table->char('request_fingerprint', 64)->nullable();
            $table->unique(['tax_invoice_id', 'revision_number'], 'invoice_customer_revision_number_uq');
            $table->unique(['tax_invoice_id', 'idempotency_key'], 'invoice_customer_revision_request_uq');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('tax_invoice_customer_revisions')
            && DB::table('tax_invoice_customer_revisions')->exists()) {
            throw new LogicException('Customer revision history must be retained; use a compatible forward correction.');
        }

        Schema::dropIfExists('tax_invoice_customer_revisions');
    }
};
