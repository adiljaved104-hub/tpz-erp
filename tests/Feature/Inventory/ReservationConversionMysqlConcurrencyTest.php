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
use App\Services\ActivityLogger;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\ManualReservationOrderConversion;
use App\Services\Inventory\ManualStockReservationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

/** Committed synthetic fixtures only; no schema resets or operational database access. */
class ReservationConversionMysqlConcurrencyTest extends TestCase
{
    use ResponsibilityTestFoundation;

    public static function conversionModes(): array
    {
        return ['reserved only' => [false], 'convert and ship' => [true]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('tpz_reservation_conversion_test', DB::connection()->getDatabaseName());
        $this->assertStringStartsWith('8.4.', DB::selectOne('SELECT VERSION() AS version')->version);
        $this->assertSame(0, DB::transactionLevel());
        config(['reference_sequences.enforce_transaction_guard' => true]);
    }

    public function test_failed_shipment_rolls_back_stock_without_reusing_durable_reference_values(): void
    {
        $actor = $this->responsibilityUser(EmployeeRole::Owner);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create(['status' => true]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 10, 'reserved_quantity' => 0, 'average_cost' => '125.0000']);
        $account = app(InventoryAllocationService::class)->employeeAccount($actor->employee->id);
        $balance = InventoryAllocationBalance::query()->create(['account_id' => $account->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 10, 'reserved_quantity' => 0]);
        $hold = app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($inventory->id, 2, 'Synthetic rollback reference safety', (string) Str::uuid(), sellingPrice: '150.00'), $actor)->source;
        $movements = StockMovement::query()->where('product_inventory_id', $inventory->id)->count();
        $before = DB::table('reference_sequences')->pluck('next_value', 'key');
        $logger = app(ActivityLogger::class);
        $failedReference = null;
        $this->partialMock(ActivityLogger::class, function ($mock) use ($logger, &$failedReference): void {
            $mock->shouldReceive('log')->andReturnUsing(function (...$args) use ($logger, &$failedReference) {
                if ($args[0] === 'inventory.reservation_converted_and_shipped') {
                    $failedReference = $args[3]['order_reference'];
                    throw new \RuntimeException('Synthetic production-guard rollback');
                }

                return $logger->log(...$args);
            });
        });
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $actor, ship: true);
            $this->fail('Expected post-shipment rollback.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic production-guard rollback', $exception->getMessage());
        }
        $this->assertNotNull($failedReference);
        $this->assertNull($hold->fresh()->converted_order_id);
        $this->assertSame(0, Order::query()->where('created_by_user_id', $actor->id)->count());
        $this->assertSame(10, $inventory->fresh()->available_quantity);
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
        $this->assertSame(10, $balance->fresh()->allocated_quantity);
        $this->assertSame(2, $balance->fresh()->reserved_quantity);
        $this->assertSame($movements, StockMovement::query()->where('product_inventory_id', $inventory->id)->count());
        $after = DB::table('reference_sequences')->pluck('next_value', 'key');
        $this->assertGreaterThanOrEqual(2, $after->filter(fn ($value, $key) => $value > ($before[$key] ?? 0))->count());
        $this->app->instance(ActivityLogger::class, $logger);
        $order = app(ManualReservationOrderConversion::class)->convert($hold->id, $actor, ship: true);
        $this->assertNotSame($failedReference, $order->reference);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
    }

    #[DataProvider('conversionModes')]
    public function test_two_independent_connections_adopt_one_hold_once_with_production_reference_guard(bool $ship): void
    {
        $actor = $this->responsibilityUser(EmployeeRole::Owner);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create(['status' => true]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 10, 'reserved_quantity' => 0, 'average_cost' => '125.0000']);
        $account = app(InventoryAllocationService::class)->employeeAccount($actor->employee->id);
        $balance = InventoryAllocationBalance::query()->create(['account_id' => $account->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 10, 'reserved_quantity' => 0]);
        $hold = app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($inventory->id, 2, 'Synthetic concurrent adoption', (string) Str::uuid(), sellingPrice: '150.00'), $actor)->source;
        $movements = StockMovement::query()->where('product_inventory_id', $inventory->id)->count();
        $workers = [];
        for ($index = 0; $index < 2; $index++) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/ReservationConversionWorker.php'), (string) $actor->id, (string) $hold->id, $ship ? 'ship' : 'convert'], base_path(), null, null, 90);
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
        $this->assertSame($ship ? OrderStatus::Fulfilled : OrderStatus::Reserved, $order->status);
        $this->assertSame(1, Order::query()->where('created_by_user_id', $actor->id)->count());
        $this->assertSame($order->id, $hold->fresh()->converted_order_id);
        $this->assertSame(1, InventoryReservation::query()->where('product_inventory_id', $inventory->id)->count());
        $this->assertSame($movements + ($ship ? 1 : 0), StockMovement::query()->where('product_inventory_id', $inventory->id)->count());
        $this->assertSame($ship ? 8 : 10, $inventory->fresh()->available_quantity);
        $this->assertSame($ship ? 0 : 2, $inventory->fresh()->reserved_quantity);
        $this->assertSame($ship ? 8 : 10, $balance->fresh()->allocated_quantity);
        $this->assertSame($ship ? 0 : 2, $balance->fresh()->reserved_quantity);
        $this->assertSame($ship ? 1 : 0, $order->fulfillment()->count());
    }
}
