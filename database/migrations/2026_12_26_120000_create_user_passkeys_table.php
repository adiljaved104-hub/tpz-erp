<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_passkeys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('credential_digest', 64)->unique();
            $table->text('record');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('user_passkeys')->exists()) {
            throw new RuntimeException('Keep enrolled credentials; use a forward recovery release.');
        }
        Schema::drop('user_passkeys');
    }
};
