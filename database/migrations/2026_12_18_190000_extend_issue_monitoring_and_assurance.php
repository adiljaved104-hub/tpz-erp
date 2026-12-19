<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issue_reports', function (Blueprint $table): void {
            $table->string('issue_category', 40)->default('unexpected_behavior');
            $table->timestamp('due_at')->nullable()->index();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->string('fix_reference', 255)->nullable();
        });
        Schema::create('issue_monitor_settings', function (Blueprint $table): void {
            $table->id();
            $table->json('settings');
            $table->timestamps();
        });
        Schema::create('issue_health_checks', function (Blueprint $table): void {
            $table->id();
            $table->string('check_key', 64);
            $table->string('status', 16);
            $table->string('summary', 255);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('checked_at');
            $table->index(['check_key', 'id']);
            $table->index('checked_at');
        });
        Schema::create('issue_workflow_cursors', function (Blueprint $table): void {
            $table->string('check_key', 64)->primary();
            $table->unsignedBigInteger('last_id')->default(0);
            $table->timestamp('checked_at')->nullable();
        });
        Schema::create('issue_solutions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_report_id')->constrained()->restrictOnDelete();
            $table->foreignId('verified_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('module', 32);
            $table->string('title', 160);
            $table->text('root_cause');
            $table->text('resolution');
            $table->text('validation_reference');
            $table->string('release_reference', 255)->nullable();
            $table->timestamp('verified_at');
            $table->index(['module', 'id']);
            $table->unique('issue_report_id');
        });
        Schema::create('issue_ai_analyses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_report_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('ai_assistant_message_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 32);
            $table->string('evidence_hash', 64);
            $table->text('analysis');
            $table->timestamp('created_at');
            $table->index(['issue_report_id', 'action', 'evidence_hash'], 'issue_ai_evidence_lookup');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Issue evidence must be preserved; use a reviewed recovery migration.');
    }
};
