<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TABLE marketplace_return_removal_quantity_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                marketplace_return_removal_item_id INTEGER NOT NULL,
                event_type VARCHAR NOT NULL CHECK(event_type IN ('dispatch','receive','cancel')),
                quantity INTEGER NOT NULL CHECK(quantity > 0),
                idempotency_key VARCHAR NOT NULL UNIQUE,
                actor_user_id INTEGER NOT NULL,
                stock_movement_id INTEGER NULL UNIQUE,
                external_reference VARCHAR NULL,
                reason TEXT NULL,
                occurred_at DATETIME NOT NULL,
                created_at DATETIME NULL,
                FOREIGN KEY(marketplace_return_removal_item_id) REFERENCES marketplace_return_removal_items(id) ON DELETE RESTRICT,
                FOREIGN KEY(actor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
                FOREIGN KEY(stock_movement_id) REFERENCES stock_movements(id) ON DELETE RESTRICT,
                CHECK((event_type = 'cancel' AND reason IS NOT NULL) OR event_type != 'cancel')
            )");
            DB::statement('CREATE INDEX mrr_quantity_events_item_type_idx ON marketplace_return_removal_quantity_events(marketplace_return_removal_item_id,event_type,occurred_at)');

            return;
        }

        Schema::create('marketplace_return_removal_quantity_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('marketplace_return_removal_item_id')->constrained('marketplace_return_removal_items', 'id', 'mrr_qty_events_item_fk')->restrictOnDelete();
            $table->string('event_type', 16);
            $table->unsignedInteger('quantity');
            $table->uuid('idempotency_key');
            $table->foreignId('actor_user_id')->constrained('users', 'id', 'mrr_qty_events_actor_fk')->restrictOnDelete();
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements', 'id', 'mrr_qty_events_movement_fk')->restrictOnDelete();
            $table->string('external_reference')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();
            $table->unique('idempotency_key', 'mrr_qty_events_idempotency_uq');
            $table->unique('stock_movement_id', 'mrr_qty_events_movement_uq');
            $table->index(['marketplace_return_removal_item_id', 'event_type', 'occurred_at'], 'mrr_quantity_events_item_type_idx');
        });
        DB::statement("ALTER TABLE marketplace_return_removal_quantity_events ADD CONSTRAINT mrr_quantity_event_values_check CHECK(event_type IN ('dispatch','receive','cancel') AND quantity > 0 AND (event_type <> 'cancel' OR reason IS NOT NULL))");
    }

    public function down(): void
    {
        if (DB::table('marketplace_return_removal_quantity_events')->exists()) {
            throw new RuntimeException('Rollback refused: Marketplace Removal quantity-event history exists.');
        }

        Schema::dropIfExists('marketplace_return_removal_quantity_events');
    }
};
