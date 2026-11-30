<?php

namespace Tests\Feature\Inventory;

use App\DTOs\Inventory\ReserveInventoryData;
use App\Enums\EmployeeRole;
use App\Enums\OrderStatus;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\ManualStockReservationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

/** Committed synthetic fixtures only; no schema resets or operational database access. */
class ReservationConversionMysqlConcurrencyTest extends TestCase
{
    use ResponsibilityTestFoundation;

    public function test_two_independent_connections_adopt_one_hold_once_with_production_reference_guard(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('tpz_reservation_conversion_test', DB::connection()->getDatabaseName());
        $this->assertStringStartsWith('8.4.', DB::selectOne('SELECT VERSION() AS version')->version);
        $this->assertSame(0, DB::transactionLevel());
        config(['reference_sequences.enforce_transaction_guard' => true]);
        $actor = $this->responsibilityUser(EmployeeRole::Owner);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create(['status' => true]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 10, 'reserved_quantity' => 0]);
        $account = app(InventoryAllocationService::class)->employeeAccount($actor->employee->id);
        $balance = InventoryAllocationBalance::query()->create(['account_id' => $account->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 10, 'reserved_quantity' => 0]);
        $hold = app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($inventory->id, 2, 'Synthetic concurrent adoption', (string) Str::uuid(), sellingPrice: '150.00'), $actor)->source;
        $movements = StockMovement::query()->where('product_inventory_id', $inventory->id)->count();
        $workers = [];
        for ($index = 0; $index < 2; $index++) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/ReservationConversionWorker.php'), (string) $actor->id, (string) $hold->id], base_path(), null, null, 90);
            $worker->start();
            $workers[] = $worker;
        }
        $ids = [];
        foreach ($workers as $worker) {
            $worker->wait();
            $this->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
            $ids[] = trim($worker->getOutput());
        }
        $this->assertSame($ids[0], $ids[1]);
        $order = Order::query()->findOrFail($ids[0]);
        $this->assertSame(OrderStatus::Reserved, $order->status);
        $this->assertSame(1, Order::query()->where('created_by_user_id', $actor->id)->count());
        $this->assertSame($order->id, $hold->fresh()->converted_order_id);
        $this->assertSame(1, InventoryReservation::query()->where('product_inventory_id', $inventory->id)->count());
        $this->assertSame($movements, StockMovement::query()->where('product_inventory_id', $inventory->id)->count());
        $this->assertSame(10, $inventory->fresh()->available_quantity);
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
        $this->assertSame(10, $balance->fresh()->allocated_quantity);
        $this->assertSame(2, $balance->fresh()->reserved_quantity);
    }
}
