<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('return_refund_assessments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_return_id')->unique()->constrained()->restrictOnDelete();
            $t->decimal('ceiling', 15, 2)->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('basis')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->boolean('partial_recording')->default(false);
            $t->json('intake')->nullable();
            $t->timestamps();
        });
        Schema::create('return_refund_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_return_id')->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('kind', 24);
            $t->decimal('amount', 15, 2);
            $t->date('effective_date');
            $t->string('method', 32)->nullable();
            $t->string('reference')->nullable();
            $t->string('reference_key', 64)->nullable()->unique();
            $t->uuid('request_key')->unique();
            $t->string('fingerprint', 64);
            $t->foreignId('reverses')->nullable()->unique()->constrained('return_refund_entries')->restrictOnDelete();
            $t->foreignId('resolves')->nullable()->unique()->constrained('return_refund_entries')->restrictOnDelete();
            $t->text('note')->nullable();
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('return_refund_entries')->exists() || DB::table('return_refund_assessments')->exists()) {
            throw new RuntimeException('Retain refund history.');
        }
        Schema::dropIfExists('return_refund_entries');
        Schema::dropIfExists('return_refund_assessments');
    }
};
