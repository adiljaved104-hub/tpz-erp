<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issue_reports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('reporter_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 32);
            $table->string('severity', 16)->nullable();
            $table->text('description');
            $table->string('page', 160)->nullable();
            $table->string('release', 80)->nullable();
            $table->string('status', 24)->default('open');
            $table->string('priority', 16)->default('normal');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->index(['reporter_user_id', 'created_at']);
            $table->index(['status', 'priority', 'created_at']);
            $table->index(['assigned_user_id', 'status']);
        });

        Schema::create('issue_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_report_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 24);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->text('body')->nullable();
            $table->timestamp('created_at');
            $table->index(['issue_report_id', 'created_at']);
        });

        Schema::create('issue_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_report_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('path');
            $table->string('mime_type', 32);
            $table->unsignedInteger('size_bytes');
            $table->timestamp('created_at');
            $table->index('issue_report_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_attachments');
        Schema::dropIfExists('issue_events');
        Schema::dropIfExists('issue_reports');
    }
};
