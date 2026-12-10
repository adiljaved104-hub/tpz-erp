<?php

// Synthetic, disposable-only evidence generator. Requires locked development dependencies.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $exception): never {
    fwrite(STDERR, 'Disposable benchmark failed: '.get_class($exception).PHP_EOL);
    exit(1);
});

use App\Enums\EmployeeRole;
use App\Models\Employee;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryReservation;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryAnalytics\CaptureGuard;
use App\Services\InventoryAnalytics\InventorySnapshotCapture;
use App\Services\InventoryAnalytics\InventorySnapshotHistory;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

app(CaptureGuard::class)->assertAllowed();
if (! app()->environment('testing') || DB::getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'tpz_b77_h2_test') {
    throw new RuntimeException('Only the disposable tpz_b77_h2_test MySQL schema is supported.');
}
config(['inventory_analytics.read_enabled' => true]);
$worker = $argv[1] ?? null;
if (in_array($worker, ['A', 'B'], true)) {
    CarbonImmutable::setTestNow('2026-12-10 02:00:00 UTC');
    $seen = false;
    DB::listen(function ($event) use ($worker, &$seen): void {
        if (! $seen && str_starts_with(strtolower($event->sql), 'select') && str_contains($event->sql, 'inventory_analytics_captures') && str_contains($event->sql, 'capture_key')) {
            $seen = true;
            file_put_contents(base_path('.codex/h2-worker-'.$worker.'.ready'), 'ready');
            $until = microtime(true) + 20;
            while (! file_exists(base_path('.codex/h2-worker-A.ready')) || ! file_exists(base_path('.codex/h2-worker-B.ready'))) {
                if (microtime(true) > $until) {
                    throw new RuntimeException('Synthetic concurrency barrier timed out.');
                }
                usleep(10000);
            }
        }
    });
    $owner = User::query()->whereHas('employee', fn ($q) => $q->where('role', EmployeeRole::Owner))->firstOrFail();
    echo app(InventorySnapshotCapture::class)->capture($owner).PHP_EOL;
    exit;
}
$resume = $worker === '--measure-existing';
if ($resume && (DB::table('products')->count() !== 42 || DB::table('product_inventories')->count() !== 47 || DB::table('inventory_analytics_captures')->count() !== 13 || DB::table('inventory_allocation_balances')->count() !== 51)) {
    throw new RuntimeException('Resume requires the exact existing 13-capture synthetic fixture.');
}
if (! $resume && (DB::table('products')->exists() || DB::table('inventory_analytics_captures')->exists())) {
    throw new RuntimeException('Requires an empty disposable source and analytics domain. Refusing to clean up existing records.');
}
if (! $resume) {
    CarbonImmutable::setTestNow('2026-12-09 00:00:00 UTC');
    $owner = User::factory()->create();
    Employee::factory()->for($owner)->role(EmployeeRole::Owner)->create();
    $owner->refresh();
    $employees = [];
    for ($i = 0; $i < 2; $i++) {
        $u = User::factory()->create();
        $employees[] = Employee::factory()->for($u)->role(EmployeeRole::Staff)->create();
    }
    $system = InventoryAllocationAccount::query()->where('is_system', true)->first();
    if (! $system) {
        $system = InventoryAllocationAccount::query()->create(['identity_key' => 'system:unallocated', 'type' => 'system', 'name' => 'Synthetic unallocated', 'is_system' => true, 'status' => true]);
    }
    $accounts = [];
    foreach ($employees as $employee) {
        $accounts[] = InventoryAllocationAccount::query()->create(['identity_key' => 'employee:'.$employee->id, 'type' => 'employee', 'employee_id' => $employee->id, 'name' => 'Synthetic employee', 'is_system' => false, 'status' => true]);
    }
    $main = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
    $other = Warehouse::factory()->create(['code' => 'H2_BENCH']);
    $products = Product::factory()->count(42)->create();
    for ($i = 0; $i < 47; $i++) {
        $inventory = ProductInventory::factory()->create(['product_id' => $products[$i % 42]->id, 'warehouse_id' => $i < 42 ? $main->id : $other->id,
            'available_quantity' => 100, 'reserved_quantity' => $i === 0 ? 82 : 0, 'damaged_quantity' => 0, 'qc_pending_quantity' => 0, 'marketplace_non_sellable_quantity' => 0,
            'average_cost' => '123.4567', 'qc_pending_value' => '0.0000', 'marketplace_non_sellable_value' => '0.0000']);
        InventoryAllocationBalance::query()->create(['product_inventory_id' => $inventory->id, 'account_id' => $system->id, 'allocated_quantity' => $i >= 1 && $i <= 4 ? 50 : 100, 'reserved_quantity' => $i === 0 ? 82 : 0]);
        if ($i >= 1 && $i <= 4) {
            InventoryAllocationBalance::query()->create(['product_inventory_id' => $inventory->id, 'account_id' => $accounts[$i % 2]->id, 'allocated_quantity' => 50, 'reserved_quantity' => 0]);
        }
        if ($i === 0) {
            InventoryReservation::factory()->create(['product_inventory_id' => $inventory->id, 'quantity' => 82, 'reserved_by_user_id' => $owner->id]);
        }
    }
}
$owner = User::query()->whereHas('employee', fn ($q) => $q->where('role', EmployeeRole::Owner))->firstOrFail();
$previousCaptures = DB::table('inventory_analytics_captures')->count();
$directory = DB::selectOne('SELECT @@datadir AS directory')->directory.'/tpz_b77_h2_test/';
$bytes = fn () => array_sum(array_map('filesize', glob($directory.'inventory_analytics_*.ibd')));
$before = $bytes();
$times = [];
$first = null;
for ($hour = $previousCaptures; $hour < $previousCaptures + 13; $hour++) {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 00:00:00 UTC')->addHours($hour));
    $began = hrtime(true);
    app(InventorySnapshotCapture::class)->capture($owner);
    $times[] = (hrtime(true) - $began) / 1e6;
    if ($hour === $previousCaptures) {
        clearstatcache();
        $first = $bytes();
    }
}
$latencies = [];
$sql = [];
$counts = [];
for ($sample = 0; $sample < 20; $sample++) {
    DB::enableQueryLog();
    DB::flushQueryLog();
    $began = hrtime(true);
    $history = app(InventorySnapshotHistory::class)->forUser($owner, CarbonImmutable::parse('2026-12-09 00:00:00 UTC'), CarbonImmutable::now('UTC'));
    $latencies[] = (hrtime(true) - $began) / 1e6;
    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();
    $sql[] = $queries->sum('time');
    $counts[] = $queries->filter(fn ($q) => str_contains($q['query'], 'inventory_analytics_'))->count();
}
sort($latencies);
sort($sql);
clearstatcache();
$rows = [];
foreach (['captures', 'products', 'warehouses', 'positions', 'position_values', 'transit_positions', 'transit_values', 'accounts', 'allocations', 'source_watermarks'] as $name) {
    $rows[$name] = DB::table('inventory_analytics_'.$name)->count();
}
$report = ['engine' => DB::selectOne('SELECT VERSION() AS version')->version, 'source' => ['products' => 42, 'positions' => 47, 'allocations' => 51, 'accounts' => InventoryAllocationAccount::query()->count(), 'populated_locations' => 2],
    'captures' => $previousCaptures + 13, 'previous_captures' => $previousCaptures, 'rows' => $rows, 'reserved_units_unchanged' => (int) DB::table('inventory_reservations')->where('status', 'active')->sum('quantity'),
    'allocated_ibd_bytes' => ['before_thirteen_additional' => $before, 'after_first_additional' => $first, 'after_thirteen_additional' => $bytes(), 'growth_for_thirteen_more' => $bytes() - $before],
    'capture_ms' => ['min' => min($times), 'max' => max($times)],
    'history_ms' => ['samples' => 20, 'p50' => $latencies[9], 'p95' => $latencies[18], 'sql_p50' => $sql[9], 'sql_p95' => $sql[18], 'max_analytics_queries' => max($counts)],
    'units' => $history['inventory_units']['value'], 'valuation' => $history['inventory_value']['value'],
    'limitations' => 'Allocated .ibd pages include indexes and minimum table overhead; this small synthetic pilot is not a production latency measurement or a long-term linear storage guarantee.'];
file_put_contents(base_path('.codex/h2-benchmark.json'), json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
