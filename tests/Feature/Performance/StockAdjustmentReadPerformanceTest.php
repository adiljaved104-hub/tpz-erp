<?php

namespace Tests\Feature\Performance;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\ProductCondition;
use App\Filament\Pages\Inventory\StockAdjustments;
use App\Filament\Pages\InventoryWorkspace;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Schemas\OrderForm;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\TaxInvoices\TaxInvoiceResource;
use App\Models\Employee;
use App\Models\EmployeePermissionOverride;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryReservation;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\ResponsibilityAssignmentBrand;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Dashboard\ErpDashboardService;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use App\Services\Inventory\InventoryAdjustmentScopeService;
use App\Services\Inventory\InventoryAllocationService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class StockAdjustmentReadPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_owner_and_employee_rows_have_bounded_queries_and_preserve_inventory(): void
    {
        [$owner, $employee, $hiddenIds] = $this->fixture();
        $before = $this->inventoryState();
        $measurements = [];
        foreach (['owner' => $owner, 'employee' => $employee] as $role => $actor) {
            $this->actingAs($actor->load('employee'));
            StockAdjustments::canAccess();
            foreach ([10, 20] as $size) {
                $page = app(StockAdjustments::class);
                $page->perPage = $size;
                DB::flushQueryLog();
                DB::enableQueryLog();
                $start = hrtime(true);
                try {
                    $rows = $page->rows()->getCollection();
                    $ms = (hrtime(true) - $start) / 1e6;
                    $queries = DB::getQueryLog();
                } finally {
                    DB::disableQueryLog();
                }
                $this->assertCount($size, $rows);
                if ($role === 'employee') {
                    $this->assertSame([], array_values(array_intersect($hiddenIds, $rows->modelKeys())));
                    foreach ($rows as $row) {
                        $this->assertArrayNotHasKey('average_cost', $row->getAttributes());
                        $this->assertSame(6, (int) $row->available_quantity);
                        $this->assertSame(1, (int) $row->reserved_quantity);
                        $this->assertSame(5, $row->sellableQuantity());
                        $this->assertFalse($row->relationLoaded('allocationBalances'));
                        $this->assertSame([$actor->employee->name.' (6)'], $row->holder_labels);
                    }
                }
                $measurements[$role][$size] = [
                    'queries' => count($queries), 'wall_ms' => round($ms, 3),
                    'sql_ms' => round(array_sum(array_column($queries, 'time')), 3),
                ];
            }
        }
        $this->assertSame($before, $this->inventoryState());
        $this->assertSame(82, (int) ProductInventory::query()->sum('reserved_quantity'));
        $this->assertSame(82, (int) InventoryReservation::query()->where('status', 'active')->sum('quantity'));
        $this->writeEvidence('row_reads', $measurements);
        foreach ([10, 20] as $size) {
            $this->assertLessThanOrEqual(10, $measurements['owner'][$size]['queries'], json_encode($measurements));
        }
        foreach (['owner', 'employee'] as $role) {
            $this->assertLessThanOrEqual(1, abs($measurements[$role][20]['queries'] - $measurements[$role][10]['queries']), json_encode($measurements));
        }
    }

    public function test_batch_visibility_preserves_existing_policy_without_cross_user_cache(): void
    {
        [$owner, $employee, $hiddenIds] = $this->fixture();
        $reader = app(EmployeeOwnedInventoryReadService::class);
        $ids = ProductInventory::query()->pluck('id');
        $this->assertEqualsCanonicalizing($ids->all(), $reader->visibleWarehouseStockHolderIds($owner, $ids)->all());
        $visible = $reader->visibleWarehouseStockHolderIds($employee, $ids);
        $this->assertSame([], array_values(array_intersect($hiddenIds, $visible->all())));
        foreach ($ids as $id) {
            $this->assertSame($visible->contains($id), $reader->canViewWarehouseStockHolders($employee, $id));
        }
        $this->assertSame([], $reader->visibleWarehouseStockHolderIds($owner, collect())->all());
    }

    public function test_combined_scope_projection_and_row_status_preserve_own_reserved_stock(): void
    {
        [$owner, $employee] = $this->fixture();
        $before = $this->inventoryState();
        foreach ([$owner, $employee] as $actor) {
            $this->actingAs($actor);
            $page = app(StockAdjustments::class);
            $rows = $page->rows()->getCollection();
            foreach ($rows as $row) {
                $this->assertSame(app(InventoryAdjustmentScopeService::class)->restricted($actor, $row), (bool) $row->adjustment_scope_restricted);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                foreach ($rows as $row) {
                    $this->assertSame('No Change', $page->rowStatus($row));
                }
                $this->assertCount(0, DB::getQueryLog(), 'Unselected row status must not requery scoped quantities per row.');
            } finally {
                DB::disableQueryLog();
            }
        }
        $this->actingAs($employee);
        $page = app(StockAdjustments::class);
        $row = $page->rows()->getCollection()->first();
        $page->drafts[$row->id] = ['selected' => true, 'type' => 'saleable_decrease', 'quantity' => 6, 'reason' => 'Synthetic physical count'];
        // Pass a physical model as saveAll does: selected status must refresh own custody.
        $physical = ProductInventory::query()->findOrFail($row->id);
        $this->assertSame('Permission Denied', $page->rowStatus($physical));
        EmployeePermissionOverride::query()->create([
            'employee_id' => $employee->employee->id, 'permission_key' => InventoryPermission::AdjustStock->value,
            'effect' => 'allow', 'granted_by_user_id' => $owner->id, 'reason' => 'Synthetic combined adjustment permission.',
        ]);
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($employee->employee->id);
        $this->actingAs($employee->fresh()->load('employee'));
        $page->drafts[$row->id]['allocation_account_id'] = app(InventoryAdjustmentScopeService::class)->ownAccountId($employee);
        $this->assertSame('Reserved Stock Involved', $page->rowStatus($physical));
        $page->drafts[$row->id]['quantity'] = 7;
        $this->assertSame('Insufficient Saleable', $page->rowStatus($physical));
        $this->assertSame($before, $this->inventoryState());
    }

    public function test_actual_adjustment_entry_renders_scoped_rows_without_posting(): void
    {
        [$owner, $employee, $hiddenIds] = $this->fixture();
        $before = $this->inventoryState();
        $hiddenSku = ProductInventory::query()->findOrFail($hiddenIds[0])->product->sku;
        Livewire::actingAs($owner)->test(StockAdjustments::class)->assertSuccessful()->assertSee('Reserved');
        Livewire::actingAs($employee)->test(StockAdjustments::class)->assertSuccessful()->assertDontSee($hiddenSku);
        $this->assertSame($before, $this->inventoryState());
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_employee_without_existing_read_permission_remains_forbidden(): void
    {
        $employee = $this->actor(EmployeeRole::Staff);
        $before = $this->inventoryState();
        Livewire::actingAs($employee)->test(StockAdjustments::class)->assertForbidden();
        $this->assertSame($before, $this->inventoryState());
    }

    public function test_blank_order_condition_checks_do_not_query_or_bypass_renewed_detection(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->assertFalse(OrderForm::containsRenewed([]));
            $this->assertFalse(OrderForm::containsRenewed([['product_id' => null], ['product_id' => '']]));
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
        $new = Product::factory()->create(['condition' => ProductCondition::New]);
        $renewed = Product::factory()->create(['condition' => ProductCondition::Renewed]);
        $this->assertFalse(OrderForm::containsRenewed([['product_id' => $new->id]]));
        $this->assertTrue(OrderForm::containsRenewed([['product_id' => $new->id], ['product_id' => $renewed->id]]));
    }

    public function test_seven_initial_documents_and_dashboard_service_preserve_business_state(): void
    {
        [$owner] = $this->fixture();
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('management'));
        $before = $this->inventoryState();
        $paths = [
            'dashboard' => '/management',
            'products' => ProductResource::getUrl(),
            'inventory' => InventoryWorkspace::getUrl(),
            'sales_orders' => SalesWorkspace::getUrl(['tab' => 'orders']),
            'create_sales_order' => OrderResource::getUrl('create'),
            'create_tax_invoice' => TaxInvoiceResource::getUrl('create'),
            'stock_adjustment' => StockAdjustments::getUrl(),
        ];
        $measurements = [];
        foreach ($paths as $name => $url) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $start = hrtime(true);
            try {
                $response = $this->get($url);
                $ms = (hrtime(true) - $start) / 1e6;
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }
            $measurements[$name] = ['status' => $response->getStatusCode(), 'queries' => count($queries), 'wall_ms' => round($ms, 3), 'sql_ms' => round(array_sum(array_column($queries, 'time')), 3), 'repeated_queries' => $this->repeatedQueries($queries)];
            $this->writeEvidence('initial_documents', $measurements);
            $this->assertSame(200, $response->getStatusCode(), $name.' initial document');
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = hrtime(true);
        try {
            app(ErpDashboardService::class)->forUser($owner, 'today');
            $ms = (hrtime(true) - $start) / 1e6;
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->writeEvidence('dashboard_service', ['queries' => count($queries), 'wall_ms' => round($ms, 3), 'sql_ms' => round(array_sum(array_column($queries, 'time')), 3), 'repeated_queries' => $this->repeatedQueries($queries)]);
        $this->assertSame($before, $this->inventoryState());
    }

    private function fixture(): array
    {
        $owner = $this->actor(EmployeeRole::Owner);
        // Manager has existing read permission but remains responsibility-scoped.
        $employee = $this->actor(EmployeeRole::Manager);
        $colleague = $this->actor(EmployeeRole::Staff);
        $brand = ProductBrand::factory()->create();
        $otherBrand = ProductBrand::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $assignment = ResponsibilityAssignment::factory()->create(['employee_id' => $employee->employee->id]);
        ResponsibilityAssignmentBrand::query()->create(['assignment_id' => $assignment->id, 'product_brand_id' => $brand->id]);
        $allocations = app(InventoryAllocationService::class);
        $ownAccount = $allocations->employeeAccount($employee->employee->id);
        $otherAccount = $allocations->employeeAccount($colleague->employee->id);
        for ($i = 0; $i < 41; $i++) {
            $product = Product::factory()->create(['brand_id' => $brand->id, 'brand' => $brand->name]);
            $inventory = ProductInventory::factory()->create([
                'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
                'available_quantity' => 10, 'reserved_quantity' => 2, 'damaged_quantity' => 1, 'average_cost' => '100.0000',
            ]);
            foreach ([$ownAccount->id => 6, $otherAccount->id => 4] as $accountId => $quantity) {
                InventoryAllocationBalance::query()->create(['account_id' => $accountId, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => $quantity, 'reserved_quantity' => 0]);
            }
            $reservation = InventoryReservation::factory()->create(['product_inventory_id' => $inventory->id, 'quantity' => 2, 'reserved_by_user_id' => $owner->id]);
            $allocations->reserveExact($reservation, [$ownAccount->id => 1, $otherAccount->id => 1], $owner);
        }
        $hidden = ProductInventory::factory()->count(3)->create([
            'product_id' => fn () => Product::factory()->create(['brand_id' => $otherBrand->id, 'brand' => $otherBrand->name])->id,
            'warehouse_id' => $warehouse->id,
        ])->modelKeys();

        return [$owner, $employee, $hidden];
    }

    private function actor(EmployeeRole $role): User
    {
        $user = User::factory()->create(['email' => 'b94-'.Str::uuid().'@techpointzone.com']);
        Employee::factory()->for($user)->role($role)->create(['email' => $user->email]);

        return $user->refresh()->load('employee');
    }

    private function inventoryState(): array
    {
        $state = [];
        foreach (['product_inventories', 'inventory_allocation_balances', 'inventory_reservations', 'inventory_allocation_reservation_lines', 'stock_movements', 'inventory_allocation_events', 'inventory_adjustments', 'orders', 'tax_invoices', 'tax_invoice_items'] as $table) {
            $state[$table] = hash('sha256', DB::table($table)->orderBy('id')->get()->toJson());
        }

        return $state;
    }

    private function repeatedQueries(array $queries): array
    {
        // SQL templates only: never collect bindings, record contents or credentials.
        return collect($queries)->groupBy('query')->filter(fn ($group): bool => $group->count() > 1)
            ->map(fn ($group, string $sql): array => ['sql' => $sql, 'count' => $group->count(), 'sql_ms' => round($group->sum('time'), 3)])
            ->sortByDesc('count')->take(8)->values()->all();
    }

    private function writeEvidence(string $key, array $data): void
    {
        $directory = base_path('.codex');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $path = $directory.'/b94a-performance-'.DB::getDriverName().'.json';
        $existing = is_file($path) ? json_decode(file_get_contents($path), true) : [];
        $existing[$key] = $data;
        file_put_contents($path, json_encode($existing, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }
}
