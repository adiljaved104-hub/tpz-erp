<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_reservations', function (Blueprint $table): void {
            $table->foreignId('marketplace_platform_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('reservation_date')->nullable();
            $table->decimal('selling_price', 15, 2)->nullable();
            $table->foreignId('converted_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $table->timestamp('converted_at')->nullable();
            $table->foreignId('converted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_reservations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('converted_by_user_id');
            $table->dropConstrainedForeignId('converted_order_id');
            $table->dropConstrainedForeignId('marketplace_platform_id');
            $table->dropColumn(['reservation_date', 'selling_price', 'converted_at']);
        });
    }
};
