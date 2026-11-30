<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            // Native nullable additions preserve the legacy table's inline unique
            // constraints/checks. A framework FK rebuild attempts to recreate
            // sqlite_autoindex_* names, which SQLite reserves for internal use.
            DB::statement('ALTER TABLE inventory_reservations ADD COLUMN marketplace_platform_id INTEGER NULL REFERENCES marketplace_platforms(id) ON DELETE RESTRICT');
            DB::statement('ALTER TABLE inventory_reservations ADD COLUMN converted_order_id INTEGER NULL REFERENCES orders(id) ON DELETE RESTRICT');
            DB::statement('ALTER TABLE inventory_reservations ADD COLUMN converted_by_user_id INTEGER NULL REFERENCES users(id) ON DELETE RESTRICT');
            Schema::table('inventory_reservations', function (Blueprint $table): void {
                $table->date('reservation_date')->nullable();
                $table->decimal('selling_price', 15, 2)->nullable();
                $table->string('external_order_number')->nullable();
                $table->timestamp('converted_at')->nullable();
                $table->unique('converted_order_id');
            });

            return;
        }
        Schema::table('inventory_reservations', function (Blueprint $table): void {
            $table->foreignId('marketplace_platform_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('reservation_date')->nullable();
            $table->decimal('selling_price', 15, 2)->nullable();
            $table->string('external_order_number')->nullable();
            $table->foreignId('converted_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $table->timestamp('converted_at')->nullable();
            $table->foreignId('converted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX inventory_reservations_converted_order_id_unique');
            foreach (['converted_by_user_id', 'converted_order_id', 'marketplace_platform_id', 'reservation_date', 'selling_price', 'external_order_number', 'converted_at'] as $column) {
                DB::statement('ALTER TABLE inventory_reservations DROP COLUMN '.$column);
            }

            return;
        }
        Schema::table('inventory_reservations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('converted_by_user_id');
            $table->dropConstrainedForeignId('converted_order_id');
            $table->dropConstrainedForeignId('marketplace_platform_id');
            $table->dropColumn(['reservation_date', 'selling_price', 'external_order_number', 'converted_at']);
        });
    }
};
