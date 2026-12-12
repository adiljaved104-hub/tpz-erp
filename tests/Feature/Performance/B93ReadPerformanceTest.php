<?php

namespace Tests\Feature\Performance;

use App\Actions\Orders\SaveAndReserveOrder;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\EmployeeRole;
use App\Enums\ProductPermission;
use App\Enums\TaskStatus;
use App\Filament\Pages\InventoryWorkspace;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\TaxInvoices\TaxInvoiceResource;
use App\Models\Employee;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryReservation;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\ResponsibilityAssignmentBrand;
use App\Models\Task;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\ProductAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Products\ProductListingReadBatch;
use App\Services\Products\ProductListingRenderHook;
use App\Services\Tasks\TaskQueryService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Livewire;
use Tests\TestCase;

class B93ReadPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_populated_initial_documents_preserve_operational_state(): void
    {
        [$owner, $employee] = $this->fixture();
        $this->actingAs($owner);
        $account = app(InventoryAllocationService::class)->employeeAccount($employee->employee->id);
        foreach (ProductInventory::query()->where('available_quantity', 10)->limit(20)->get() as $inventory) {
            app(SaveAndReserveOrder::class)->handle(new SaveAndReserveOrderData(
                $inventory->warehouse_id, null, null, today()->toDateString(), $owner->employee->id,
                'Disposable B9.3 read profile',
                [new OrderItemData($inventory->product_id, 1, '105.00', allocationSources: [$account->id => 1])],
                (string) Str::uuid(),
            ), $owner);
        }
        $this->assertDatabaseCount('orders', 20);
        $this->assertDatabaseCount('order_items', 20);
        $before = $this->inventoryState();
        $reserved = (int) ProductInventory::query()->sum('reserved_quantity');
        $paths = [
            'dashboard' => '/admin',
            'products' => ProductResource::getUrl(),
            'inventory' => InventoryWorkspace::getUrl(),
            'sales_orders_populated' => SalesWorkspace::getUrl(['tab' => 'orders']),
            'sales_reservations_populated' => SalesWorkspace::getUrl(['tab' => 'reservations']),
            'create_tax_invoice' => TaxInvoiceResource::getUrl('create'),
        ];
        $evidence = [];
        foreach ($paths as $label => $path) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $started = hrtime(true);
            try {
                $response = $this->get($path);
                $elapsed = (hrtime(true) - $started) / 1e6;
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }
            $evidence[$label] = [
                'status' => $response->getStatusCode(), 'queries' => count($queries),
                'sql_ms' => round(array_sum(array_column($queries, 'time')), 3),
                'wall_ms' => round($elapsed, 3), 'repeated_queries' => $this->repeatedQueries($queries),
            ];
            $this->writeEvidence('populated_documents', $evidence);
            $this->assertSame(200, $response->getStatusCode(), $label);
        }
        $this->assertSame($before, $this->inventoryState());
        $this->assertSame($reserved, (int) ProductInventory::query()->sum('reserved_quantity'));
        $this->assertSame($reserved, (int) InventoryReservation::query()->where('status', 'active')->sum('quantity'));
    }

    public function test_product_render_queries_are_bounded_for_owner_and_scoped_employee(): void
    {
        [$owner, $employee, $hidden] = $this->fixture();
        $before = $this->inventoryState();
        $evidence = [];
        foreach (['owner' => $owner, 'employee' => $employee] as $role => $actor) {
            $page = Livewire::actingAs($actor)->test(ListProducts::class)->assertSuccessful();
            foreach ([10, 20] as $size) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $started = hrtime(true);
                try {
                    $page->set('tableRecordsPerPage', $size)->assertSuccessful();
                    $elapsed = (hrtime(true) - $started) / 1e6;
                    $queries = DB::getQueryLog();
                } finally {
                    DB::disableQueryLog();
                }
                $records = $page->instance()->getTableRecords()->getCollection();
                $this->assertCount($size, $records);
                if ($role === 'employee') {
                    foreach ($hidden as $id) {
                        $sku = ProductInventory::query()->findOrFail($id)->product->sku;
                        $page->assertDontSee($sku);
                    }
                    foreach ($records as $record) {
                        $this->assertArrayNotHasKey('cost_price', $record->getAttributes());
                    }
                }
                $evidence[$role][$size] = [
                    'queries' => count($queries), 'sql_ms' => round(array_sum(array_column($queries, 'time')), 3),
                    'wall_ms' => round($elapsed, 3), 'repeated_queries' => $this->repeatedQueries($queries),
                ];
            }
        }
        $this->writeEvidence('product_renders', $evidence);
        $this->assertSame($before, $this->inventoryState());
        foreach (['owner', 'employee'] as $role) {
            $this->assertLessThanOrEqual(3, abs($evidence[$role][20]['queries'] - $evidence[$role][10]['queries']), json_encode($evidence));
            foreach ([10, 20] as $size) {
                $this->assertLessThanOrEqual(45, $evidence[$role][$size]['queries'], json_encode($evidence));
            }
        }
    }

    public function test_read_batch_matches_canonical_permissions_and_does_not_cache_writes_or_other_users(): void
    {
        [$owner, $employee, $hidden] = $this->fixture();
        $auth = app(ProductAuthorization::class);
        $batch = app(ProductListingReadBatch::class);
        $ids = ProductInventory::query()->whereNotIn('id', $hidden)->limit(2)->pluck('product_id')
            ->push(ProductInventory::query()->findOrFail($hidden[0])->product_id);
        $products = Product::query()->whereKey($ids)->get();
        foreach ([$owner, $employee] as $actor) {
            $batch->begin($actor, $products);
            try {
                foreach ($products as $product) {
                    foreach (ProductPermission::cases() as $permission) {
                        $this->assertSame($auth->allows($actor, $permission, $product), $batch->allows($actor, $permission, $product));
                        $other = $actor->is($owner) ? $employee : $owner;
                        $this->assertSame($auth->allows($other, $permission, $product), $batch->allows($other, $permission, $product));
                    }
                }
            } finally {
                $batch->end();
            }
        }
        $own = $products->firstWhere('id', $ids->first());
        $batch->begin($employee, $products);
        ResponsibilityAssignment::query()->where('employee_id', $employee->employee->id)->update([
            'status' => 'inactive', 'active_fingerprint' => null, 'ended_at' => now(), 'ended_by_user_id' => $owner->id,
        ]);
        try {
            $auth->authorize($employee, ProductPermission::View, $own);
            $this->fail('A prior display decision must never authorize after responsibility revocation.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        } finally {
            $batch->end();
        }
        $this->assertFalse($batch->allows($employee, ProductPermission::View, $own));
        $this->actingAs($owner);
        $batch->begin($owner, $products);
        app(ProductListingRenderHook::class)->exception(new \RuntimeException('Synthetic render failure'), fn () => null);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->assertTrue($batch->allows($owner, ProductPermission::View, $own));
            $this->assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
        // Cleanup returns to fresh policy rather than retaining the previous Owner batch.
        $owner->employee->status = false;
        $this->assertFalse($batch->allows($owner, ProductPermission::View, $own));
    }

    public function test_client_cannot_start_a_render_authorization_batch_as_an_action(): void
    {
        [$owner] = $this->fixture();
        try {
            Livewire::actingAs($owner)->test(ListProducts::class)->call('rendering');
            $this->fail('Lifecycle hooks must not be callable as client actions.');
        } catch (\Throwable $exception) {
            $this->assertInstanceOf(MethodNotFoundException::class, $exception);
        }
    }

    public function test_task_aggregate_preserves_each_status_scope_and_time_bucket(): void
    {
        [$owner, $employee] = $this->fixture();
        foreach (TaskStatus::cases() as $status) {
            Task::query()->create([
                'reference' => 'B93-'.Str::random(10), 'title' => 'Synthetic '.$status->value,
                'status' => $status, 'priority' => 'normal', 'created_by_user_id' => $owner->id,
                'assigned_employee_id' => $employee->employee->id, 'due_at' => now()->subHour(),
                'completed_at' => $status === TaskStatus::Completed ? now() : null,
                'cancelled_at' => $status === TaskStatus::Cancelled ? now() : null,
                'idempotency_key' => (string) Str::uuid(),
            ]);
        }
        $service = app(TaskQueryService::class);
        foreach ([$owner, $employee] as $actor) {
            foreach ([null, TaskStatus::Waiting, TaskStatus::Completed] as $status) {
                $query = $service->visible($actor);
                if ($status !== null) {
                    $query->where('status', $status);
                }
                $active = (clone $query)->active();
                $expected = [
                    'pending' => (clone $active)->whereIn('status', ['pending', 'assigned'])->count(),
                    'in_progress' => (clone $active)->where('status', 'in_progress')->count(),
                    'waiting' => (clone $active)->where('status', 'waiting')->count(),
                    'awaiting_confirmation' => (clone $query)->whereHas('completionSubmissions', fn ($q) => $q->where('status', 'pending'))->count(),
                    'overdue' => (clone $active)->whereDoesntHave('completionSubmissions', fn ($q) => $q->where('status', 'pending'))->whereNotNull('due_at')->where('due_at', '<', now())->count(),
                    'due_soon' => (clone $active)->whereBetween('due_at', [now(), now()->addHours(24)])->count(),
                    'completed' => (clone $query)->where('status', 'completed')->count(),
                ];
                DB::flushQueryLog();
                DB::enableQueryLog();
                try {
                    $actual = $service->summary($query);
                    $queries = DB::getQueryLog();
                } finally {
                    DB::disableQueryLog();
                }
                $this->assertSame($expected, $actual);
                $this->assertLessThanOrEqual(5, count($queries));
            }
        }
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
        foreach (['product_inventories', 'inventory_allocation_balances', 'inventory_reservations', 'inventory_allocation_reservation_lines', 'stock_movements', 'inventory_allocation_events', 'inventory_adjustments', 'orders', 'order_items', 'order_fulfillment_items', 'tax_invoices', 'tax_invoice_items'] as $table) {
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
        $path = $directory.'/b93-performance-'.DB::getDriverName().'.json';
        $existing = is_file($path) ? json_decode(file_get_contents($path), true) : [];
        $existing[$key] = $data;
        file_put_contents($path, json_encode($existing, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }
}
