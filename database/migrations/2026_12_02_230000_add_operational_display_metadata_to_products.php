<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('internal_display_title')->nullable();
            $table->string('manufacturer_part_number')->nullable();
            $table->string('upc', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn([
            'internal_display_title', 'manufacturer_part_number', 'upc',
        ]));
    }
};
