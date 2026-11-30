<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_settings', function (Blueprint $table): void {
            $table->string('company_stamp_path')->nullable();
            $table->boolean('show_stamp_by_default')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_settings', function (Blueprint $table): void {
            $table->dropColumn(['company_stamp_path', 'show_stamp_by_default']);
        });
    }
};
