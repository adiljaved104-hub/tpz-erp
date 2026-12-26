<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_reservations', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('marketplace_platform_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('reserved_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('converted_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $table->char('open_external_identity_hash', 64)->nullable()->unique();
            $table->uuid('idempotency_key')->unique();
            $table->char('request_fingerprint', 64);
            $table->json('order_payload');
            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        if (DB::getDriverName() === 'sqlite') {
            // Keep the existing table and its inline SQLite unique constraints intact.
            DB::statement('ALTER TABLE inventory_reservations ADD COLUMN sales_reservation_id INTEGER REFERENCES sales_reservations(id) ON DELETE RESTRICT');
        } else {
            Schema::table('inventory_reservations', function (Blueprint $table): void {
                $table->foreignId('sales_reservation_id')->nullable()->constrained()->restrictOnDelete();
            });
        }

        Schema::table('inventory_reservations', function (Blueprint $table): void {
            $table->unsignedSmallInteger('sales_reservation_line')->nullable();
            // Snapshot the planned recipe row before a formal Order exists.
            $table->unsignedBigInteger('sales_reservation_recipe_line_id')->nullable();
            $table->index(['sales_reservation_id', 'sales_reservation_line'], 'inventory_reservations_sales_group_line_index');
        });
    }

    public function down(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        Schema::table('inventory_reservations', function (Blueprint $table) use ($sqlite): void {
            if (! $sqlite) {
                $table->dropForeign(['sales_reservation_id']);
            }
            $table->dropIndex('inventory_reservations_sales_group_line_index');
        });

        if ($sqlite) {
            DB::statement('ALTER TABLE inventory_reservations DROP COLUMN sales_reservation_recipe_line_id');
            DB::statement('ALTER TABLE inventory_reservations DROP COLUMN sales_reservation_line');
            DB::statement('ALTER TABLE inventory_reservations DROP COLUMN sales_reservation_id');
        } else {
            Schema::table('inventory_reservations', function (Blueprint $table): void {
                $table->dropColumn(['sales_reservation_recipe_line_id', 'sales_reservation_line', 'sales_reservation_id']);
            });
        }
        Schema::dropIfExists('sales_reservations');
    }
};
