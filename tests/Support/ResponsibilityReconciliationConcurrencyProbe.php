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

foreach (['same-key', 'different-key', 'old-snapshot', 'handover-new-positive', 'handover-new-row'] as $mode) {
    $lateHandover = in_array($mode, ['handover-new-positive', 'handover-new-row'], true);
    $snapshotProbe = $mode === 'old-snapshot' || $lateHandover;
    $initialQuantity = $lateHandover ? 0 : 10;
    $users = [];
    foreach ([EmployeeRole::Owner, EmployeeRole::Staff, EmployeeRole::Staff] as $role) {
        $user = User::factory()->create(['email' => 'reconcile-'.Str::uuid().'@techpointzone.com']);
        Employee::factory()->for($user)->role($role)->create(['email' => $user->email]);
        $users[] = $user;
    }
    [$owner, $source, $destination] = $users;
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create(['status' => true, 'marketplace_platform_id' => null]);
    $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => $initialQuantity, 'reserved_quantity' => 0]);
    app(ResponsibilityAssignmentService::class)->create(new CreateResponsibilityAssignmentData(
        employeeId: $destination->employee->id, mode: ResponsibilityAssignmentMode::Scope,
        brandId: null, platformId: null, productId: $product->id, productInventoryId: null, assignedQuantity: null,
        effectiveAt: now()->subMinute()->toDateTimeString(), reason: 'Disposable concurrency authority', notes: null, idempotencyKey: (string) Str::uuid(),
    ), $owner);
    $ledger = app(InventoryAllocationService::class);
    $from = $ledger->employeeAccount($source->employee->id);
    $to = $ledger->employeeAccount($destination->employee->id);
    $balance = $mode === 'handover-new-row' ? null : InventoryAllocationBalance::query()->create(['account_id' => $from->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => $initialQuantity, 'reserved_quantity' => 0]);
    $plan = app(ResponsibilityStockReconciliationService::class)->preview($source->employee->id, $owner);
    $targets = $balance === null ? [] : [$balance->id => $destination->employee->id];
    $key = (string) Str::uuid();
    $ownerId = $owner->id;
    $employeeId = $source->employee->id;
    $directory = sys_get_temp_dir().'/tpz-reconcile-'.Str::uuid();
    mkdir($directory, 0700);
    DB::disconnect();
    $children = [];
    for ($index = 0; $index < ($snapshotProbe ? 1 : 2); $index++) {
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
                if ($snapshotProbe) {
                    // Synthetic committed receipt only in this disposable schema.
                    DB::transaction(function () use ($inventory, $balance, $from): void {
                        ProductInventory::query()->whereKey($inventory->id)->increment('available_quantity');
                        if ($balance === null) {
                            InventoryAllocationBalance::query()->create(['account_id' => $from->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 1, 'reserved_quantity' => 0]);
                        } else {
                            InventoryAllocationBalance::query()->whereKey($balance->id)->increment('allocated_quantity');
                        }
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
    if ($snapshotProbe) {
        DB::purge();
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::beginTransaction();
        if ((int) DB::table('inventory_allocation_balances')->where('account_id', $from->id)->where('product_inventory_id', $inventory->id)->sum('allocated_quantity') !== $initialQuantity) {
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
    if ($snapshotProbe) {
        try {
            if ((int) DB::table('inventory_allocation_balances')->where('account_id', $from->id)->where('product_inventory_id', $inventory->id)->sum('allocated_quantity') !== $initialQuantity) {
                throw new RuntimeException('Repeatable-read snapshot was not retained.');
            }
            if ($lateHandover) {
                $audit = app(ResponsibilityStockReconciliationService::class)->handover($source->employee, $owner, 'Review newly committed custody', $key);
                $exceptions = $audit?->properties['exceptions'] ?? [];
                if (count($exceptions) !== 1 || ($exceptions[0]['inventory_id'] ?? null) !== $inventory->id
                    || ($exceptions[0]['quantity'] ?? null) !== 1 || ($audit->properties['transferred_rows'] ?? null) !== []) {
                    throw new RuntimeException('Late custody was missed or transferred outside physical lock order.');
                }
                DB::commit();
            } else {
                app(ResponsibilityStockReconciliationService::class)->reconcile($employeeId, $targets, $plan, 'Reject committed stock change', $key, $owner);
                throw new RuntimeException('Stale stock snapshot was accepted.');
            }
        } catch (ValidationException $error) {
            if ($lateHandover) {
                throw $error;
            }
            // Expected: the final current locking preview observes 11, not stale 10.
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }
    DB::purge();
    $results = array_map(fn ($index) => json_decode(file_get_contents($directory.'/result-'.$index), true, 512, JSON_THROW_ON_ERROR), array_keys($children));
    $ids = array_column($results, 'id');
    $events = InventoryAllocationEvent::query()->where('product_inventory_id', $inventory->id)->where('event_type', 'responsibility_stock_reconciliation')->count();
    $sourceQuantity = (int) $from->balances()->where('product_inventory_id', $inventory->id)->sum('allocated_quantity');
    $destinationQuantity = (int) $to->balances()->where('product_inventory_id', $inventory->id)->sum('allocated_quantity');
    if (($mode === 'same-key' && (count($ids) !== 2 || $ids[0] !== $ids[1]))
        || ($mode === 'different-key' && count($ids) !== 1)
        || $events !== ($snapshotProbe ? 0 : 1)
        || $sourceQuantity !== ($snapshotProbe ? $initialQuantity + 1 : 0)
        || $destinationQuantity !== ($snapshotProbe ? 0 : 10)
        || ProductInventory::query()->findOrFail($inventory->id)->available_quantity !== ($snapshotProbe ? $initialQuantity + 1 : 10)) {
        throw new RuntimeException('Concurrent reconciliation violated stock, snapshot or retry integrity.');
    }
    foreach (glob($directory.'/*') as $path) {
        unlink($path);
    }
    rmdir($directory);
    echo 'Reconciliation '.$mode.": PASS\n";
}
