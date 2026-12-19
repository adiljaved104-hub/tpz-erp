<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('header_weather_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->boolean('provider_approved')->default(false);
            $table->json('offices');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('header_weather_settings') && DB::table('header_weather_settings')->exists()) {
            throw new RuntimeException('Retain configured weather settings; use forward code recovery.');
        }
        Schema::dropIfExists('header_weather_settings');
    }
};
