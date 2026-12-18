<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issue_reports', function (Blueprint $table): void {
            $table->unsignedBigInteger('reporter_user_id')->nullable()->change();
            $table->string('source', 16)->default('manual')->index();
            $table->string('fingerprint', 64)->nullable()->unique();
            $table->unsignedBigInteger('occurrence_count')->default(1);
            $table->timestamp('first_occurred_at')->nullable();
            $table->timestamp('last_occurred_at')->nullable()->index();
        });
        Schema::create('issue_occurrences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_report_id')->constrained()->restrictOnDelete();
            $table->uuid('correlation_reference')->unique();
            $table->string('classification', 48);
            $table->string('operation', 64);
            $table->string('environment', 32);
            $table->string('release', 80)->nullable();
            $table->timestamp('created_at');
            $table->index(['issue_report_id', 'created_at']);
        });
    }

    public function down(): void
    {
        // Preserve evidence and the nullable system reporter on rollback.
        throw new RuntimeException('Automatic issue evidence requires an explicitly reviewed recovery migration.');
    }
};
