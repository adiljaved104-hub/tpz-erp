<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('header_weather_settings', function (Blueprint $table): void {
            $table->text('api_key_encrypted')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('header_weather_settings')->whereNotNull('api_key_encrypted')->exists()) {
            throw new RuntimeException('Retain saved weather credentials; use forward code recovery.');
        }
        Schema::table('header_weather_settings', function (Blueprint $table): void {
            $table->dropColumn('api_key_encrypted');
        });
    }
};
