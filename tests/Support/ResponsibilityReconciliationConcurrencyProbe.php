<?php

use App\DTOs\Responsibilities\CreateResponsibilityAssignmentData;
use App\Enums\EmployeeRole;
use App\Enums\ResponsibilityAssignmentMode;
use App\Models\Employee;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationEvent;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use App\Services\Responsibilities\ResponsibilityStockReconciliationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'tpz_responsibility_b1_223_test' || ! function_exists('pcntl_fork')) {
    throw new RuntimeException('Requires disposable responsibility MySQL and pcntl.');
}

foreach (['same-key', 'different-key', 'old-snapshot'] as $mode) {
    $users = [];
    foreach ([EmployeeRole::Owner, EmployeeRole::Staff, EmployeeRole::Staff] as $role) {
        $user = User::factory()->create(['email' => 'reconcile-'.Str::uuid().'@techpointzone.com']);
        Employee::factory()->for($user)->role($role)->create(['email' => $user->email]);
        $users[] = $user;
    }
    [$owner, $source, $destination] = $users;
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create(['status' => true, 'marketplace_platform_id' => null]);
    $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 10, 'reserved_quantity' => 0]);
    app(ResponsibilityAssignmentService::class)->create(new CreateResponsibilityAssignmentData(
        employeeId: $destination->employee->id, mode: ResponsibilityAssignmentMode::Scope,
        brandId: null, platformId: null, productId: $product->id, productInventoryId: null, assignedQuantity: null,
        effectiveAt: now()->subMinute()->toDateTimeString(), reason: 'Disposable concurrency authority', notes: null, idempotencyKey: (string) Str::uuid(),
    ), $owner);
    $ledger = app(InventoryAllocationService::class);
    $from = $ledger->employeeAccount($source->employee->id);
    $to = $ledger->employeeAccount($destination->employee->id);
    $balance = InventoryAllocationBalance::query()->create(['account_id' => $from->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 10, 'reserved_quantity' => 0]);
    $plan = app(ResponsibilityStockReconciliationService::class)->preview($source->employee->id, $owner);
    $targets = [$balance->id => $destination->employee->id];
    $key = (string) Str::uuid();
    $ownerId = $owner->id;
    $employeeId = $source->employee->id;
    $directory = sys_get_temp_dir().'/tpz-reconcile-'.Str::uuid();
    mkdir($directory, 0700);
    DB::disconnect();
    $children = [];
    for ($index = 0; $index < ($mode === 'old-snapshot' ? 1 : 2); $index++) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Cannot fork reconciliation worker.');
        }
        if ($pid === 0) {
            try {
                DB::purge();
                touch($directory.'/ready-'.$index);
                $deadline = microtime(true) + 30;
                while (! file_exists($directory.'/go')) {
                    if (microtime(true) > $deadline) {
                        throw new RuntimeException('Reconciliation barrier timeout.');
                    }
                    usleep(10000);
                }
                if ($mode === 'old-snapshot') {
                    // Synthetic committed receipt only in this disposable schema.
                    DB::transaction(function () use ($inventory, $balance): void {
                        ProductInventory::query()->whereKey($inventory->id)->increment('available_quantity');
                        InventoryAllocationBalance::query()->whereKey($balance->id)->increment('allocated_quantity');
                    });
                    $result = ['committed' => true];
                } else {
                    $actor = User::query()->with('employee')->findOrFail($ownerId);
                    $audit = app(ResponsibilityStockReconciliationService::class)->reconcile($employeeId, $targets, $plan, 'Disposable reconciliation race', $mode === 'same-key' ? $key : (string) Str::uuid(), $actor);
                    $result = ['id' => $audit->id];
                }
                file_put_contents($directory.'/result-'.$index, json_encode($result, JSON_THROW_ON_ERROR));
            } catch (ValidationException) {
                file_put_contents($directory.'/result-'.$index, '{"blocked":true}');
            } catch (Throwable $error) {
                fwrite(STDERR, get_class($error).': '.$error->getMessage().PHP_EOL);
                exit(1);
            }
            exit(0);
        }
        $children[] = $pid;
    }
    $deadline = microtime(true) + 30;
    foreach (array_keys($children) as $index) {
        while (! file_exists($directory.'/ready-'.$index)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Reconciliation worker not ready.');
            }
            usleep(10000);
        }
    }
    if ($mode === 'old-snapshot') {
        DB::purge();
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::beginTransaction();
        if ((int) DB::table('inventory_allocation_balances')->where('id', $balance->id)->value('allocated_quantity') !== 10) {
            throw new RuntimeException('Cannot establish old snapshot.');
        }
    }
    touch($directory.'/go');
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        if (! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
            throw new RuntimeException('Reconciliation worker failed.');
        }
    }
    if ($mode === 'old-snapshot') {
        try {
            if ((int) DB::table('inventory_allocation_balances')->where('id', $balance->id)->value('allocated_quantity') !== 10) {
                throw new RuntimeException('Repeatable-read snapshot was not retained.');
            }
            app(ResponsibilityStockReconciliationService::class)->reconcile($employeeId, $targets, $plan, 'Reject committed stock change', $key, $owner);
            throw new RuntimeException('Stale stock snapshot was accepted.');
        } catch (ValidationException) {
            // Expected: the final current locking preview observes 11, not stale 10.
        } finally {
            DB::rollBack();
        }
    }
    DB::purge();
    $results = array_map(fn ($index) => json_decode(file_get_contents($directory.'/result-'.$index), true, 512, JSON_THROW_ON_ERROR), array_keys($children));
    $ids = array_column($results, 'id');
    $events = InventoryAllocationEvent::query()->where('product_inventory_id', $inventory->id)->where('event_type', 'responsibility_stock_reconciliation')->count();
    $sourceQuantity = InventoryAllocationBalance::query()->findOrFail($balance->id)->allocated_quantity;
    $destinationQuantity = (int) $to->balances()->where('product_inventory_id', $inventory->id)->sum('allocated_quantity');
    if (($mode === 'same-key' && (count($ids) !== 2 || $ids[0] !== $ids[1]))
        || ($mode === 'different-key' && count($ids) !== 1)
        || $events !== ($mode === 'old-snapshot' ? 0 : 1)
        || $sourceQuantity !== ($mode === 'old-snapshot' ? 11 : 0)
        || $destinationQuantity !== ($mode === 'old-snapshot' ? 0 : 10)
        || ProductInventory::query()->findOrFail($inventory->id)->available_quantity !== ($mode === 'old-snapshot' ? 11 : 10)) {
        throw new RuntimeException('Concurrent reconciliation violated stock, snapshot or retry integrity.');
    }
    foreach (glob($directory.'/*') as $path) {
        unlink($path);
    }
    rmdir($directory);
    echo 'Reconciliation '.$mode.": PASS\n";
}
