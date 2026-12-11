<?php

namespace Tests\Feature\Performance;

use App\Actions\Orders\SaveAndReserveOrder;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\EmployeeRole;
use App\Filament\Pages\InventoryWorkspace;
use App\Filament\Pages\SalesWorkspace;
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
use App\Enums\EmployeePermissionEffect;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationStatus;
use App\Enums\OrderStatus;
use App\Models\EmployeePermissionOverride;
use App\Models\Order;
use App\Services\Inventory\ReservationReleaseReadService;
use App\Services\Orders\OrderReservationReleaseService;
use App\Services\Preferences\UserUiPreferenceService;
use App\Livewire\WorkspaceReservations;
use App\Contracts\EmployeePermissionOverrideResolver;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\TaxInvoices\Pages\CreateTaxInvoice;
use App\Filament\Resources\Orders\OrderResource;
use App\Services\Inventory\InventoryAllocationService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class B93Batch3PerformanceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function populatedFixture(): array
    {
        [$owner, $employee, $hidden] = $this->fixture();
        $account = app(InventoryAllocationService::class)->employeeAccount($employee->employee->id);
        foreach (ProductInventory::query()->where('available_quantity', 10)->limit(20)->get() as $inventory) {
            app(SaveAndReserveOrder::class)->handle(new SaveAndReserveOrderData(
                $inventory->warehouse_id, null, null, today()->toDateString(), $owner->employee->id,
                'Disposable B9.3 batch3 fixture',
                [new OrderItemData($inventory->product_id, 1, '105.00', allocationSources: [$account->id => 1])],
                (string) Str::uuid(),
            ), $owner);
        }
        // Existing Access Control grants in disposable fixtures only; production grants are unchanged.
        EmployeePermissionOverride::query()->create([
            'employee_id' => $employee->employee->id, 'permission_key' => InventoryPermission::ReleaseReservation->value,
            'effect' => EmployeePermissionEffect::Allow, 'granted_by_user_id' => $owner->id, 'reason' => 'Synthetic release-scope regression',
        ]);
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($employee->employee->id);

        return [$owner, $employee, $hidden];
    }

    private function measure(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = hrtime(true);
        try {
            $value = $callback();
            $ms = (hrtime(true) - $start) / 1e6;
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        return [$value, ['queries' => count($queries), 'sql_ms' => round(array_sum(array_column($queries, 'time')), 3),
            'wall_ms' => round($ms, 3), 'repeated_queries' => $this->repeatedQueries($queries)]];
    }

    public function test_complete_bundle_display_decisions_match_fresh_authorization_with_constant_queries(): void
    {
        [$owner, $employee] = $this->populatedFixture();
        $before = $this->inventoryState();
        $evidence = [];
        foreach (['owner' => $owner, 'employee' => $employee] as $role => $actor) {
            foreach ([10, 20] as $size) {
                $orders = Order::query()->orderBy('id')->limit($size)->get();
                [$expected, $legacy] = $this->measure(fn () => $orders->mapWithKeys(fn ($order) => [
                    $order->id => app(OrderReservationReleaseService::class)->allows($actor, $order),
                ])->all());
                [$actual, $batch] = $this->measure(fn () => app(ReservationReleaseReadService::class)->decisions($actor, $orders));
                $this->assertSame($expected, $actual);
                $this->assertNotContains(false, $actual);
                $this->assertLessThanOrEqual(8, $batch['queries']);
                $this->assertLessThan($legacy['queries'], $batch['queries']);
                $evidence[$role][$size] = ['before' => $legacy, 'after' => $batch];
            }
            $this->assertSame($evidence[$role][10]['after']['queries'], $evidence[$role][20]['after']['queries']);
        }
        $this->writeEvidence('reservation_release_projection', $evidence);
        $this->assertSame($before, $this->inventoryState());
        $this->assertSame(102, (int) ProductInventory::query()->sum('reserved_quantity'));
        // Exercise the actual workspace entry/render, not just the projection service.
        Livewire::actingAs($employee)->test(WorkspaceReservations::class, ['salesOnly' => true])
            ->assertSuccessful()->assertViewHas('releaseAllowed', fn ($allowed) => count($allowed) === 15 && ! $allowed->contains(false));
    }

    public function test_projection_never_grants_partial_bundles_and_actions_recheck_current_scope(): void
    {
        [$owner, $employee, $hidden] = $this->populatedFixture();
        $orders = Order::query()->orderBy('id')->get();
        $first = $orders->first();
        $service = app(ReservationReleaseReadService::class);
        $this->assertTrue($service->decisions($employee, collect([$first]))[$first->id]);
        $reservation = InventoryReservation::query()->whereHas('orderItem', fn ($q) => $q->where('order_id', $first->id))->firstOrFail();
        // A bundle member outside scope must deny the whole order, even if another visible row exists.
        $reservation->forceFill(['product_inventory_id' => $hidden[0]])->save();
        $this->assertFalse($service->decisions($employee, collect([$first]))[$first->id]);
        $this->assertFalse(app(OrderReservationReleaseService::class)->allows($employee, $first));
        $reservation->forceFill(['status' => InventoryReservationStatus::Fulfilled])->save();
        $this->assertFalse($service->decisions($owner, collect([$first]))[$first->id]);
        $orders[1]->forceFill(['status' => OrderStatus::Draft])->save();
        $this->assertFalse($service->decisions($owner, collect([$orders[1]]))[$orders[1]->id]);
        $active = $orders[2];
        $this->assertTrue($service->decisions($employee, collect([$active]))[$active->id]);
        ResponsibilityAssignment::query()->where('employee_id', $employee->employee->id)->update(['ended_at' => now()]);
        $before = $this->inventoryState();
        $this->assertFalse($service->decisions($employee, collect([$active]))[$active->id]);
        $this->assertFalse(app(OrderReservationReleaseService::class)->allows($employee, $active));
        $id = InventoryReservation::query()->whereHas('orderItem', fn ($q) => $q->where('order_id', $active->id))->value('id');
        Livewire::actingAs($employee)->test(WorkspaceReservations::class, ['salesOnly' => true])
            ->call('prepareRelease', $id)->assertStatus(404);
        $this->assertSame($before, $this->inventoryState());
        $this->assertTrue($service->decisions($owner, collect([$active]))[$active->id]);
        $employee->employee->forceFill(['status' => false])->save();
        $this->assertFalse($service->decisions($employee, collect([$active]))[$active->id]);
    }

    public function test_preference_batch_is_one_fresh_actor_scoped_query_and_preserves_empty_vs_absent(): void
    {
        $one = $this->actor(EmployeeRole::Owner);
        $two = $this->actor(EmployeeRole::Manager);
        $service = app(UserUiPreferenceService::class);
        $keys = [UserUiPreferenceService::NAVIGATION_HIDDEN_ITEMS, UserUiPreferenceService::NAVIGATION_WORKSPACE_HIDDEN_ITEMS];
        $service->put($one, $keys[0], ['legacy']);
        $service->put($one, $keys[1], []);
        [$values, $cost] = $this->measure(fn () => $service->getMany($one, $keys));
        $this->assertSame(1, $cost['queries']);
        $this->assertSame(['legacy'], $values[$keys[0]]);
        $this->assertSame([], $values[$keys[1]]);
        $this->assertSame([], $service->getMany($two, $keys));
        $service->put($one, $keys[1], ['changed']);
        $this->assertSame(['changed'], $service->getMany($one, $keys)[$keys[1]]);
        $service->forget($one, $keys[1]);
        $this->assertArrayNotHasKey($keys[1], $service->getMany($one, $keys));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->getMany($one, ['not-an-allowed-key']);
    }

    public function test_populated_documents_and_interactive_form_reads_preserve_state(): void
    {
        [$owner, $employee] = $this->populatedFixture();
        $before = $this->inventoryState();
        $paths = ['dashboard' => '/admin', 'inventory' => InventoryWorkspace::getUrl(),
            'sales_reservations' => SalesWorkspace::getUrl(['tab' => 'reservations']),
            'sales_orders' => SalesWorkspace::getUrl(['tab' => 'orders']),
            'create_sales_order' => OrderResource::getUrl('create'), 'create_tax_invoice' => TaxInvoiceResource::getUrl('create')];
        foreach (['owner' => $owner, 'employee' => $employee] as $role => $actor) {
            $this->actingAs($actor);
            $evidence = [];
            foreach ($paths as $label => $path) {
                // Manual Tax Invoice creation is Owner-only; assert denial for the restricted reader.
                [$response, $cost] = $this->measure(fn () => $this->get($path));
                $this->assertContains($response->getStatusCode(), $role === 'owner' ? [200] : [200, 403]);
                $evidence[$label] = ['status' => $response->getStatusCode(), ...$cost];
            }
            foreach ([CreateOrder::class => 'sales_order', CreateTaxInvoice::class => 'tax_invoice'] as $class => $label) {
                if ($role === 'employee' && $class === CreateTaxInvoice::class) {
                    continue;
                }
                $page = Livewire::actingAs($actor)->test($class)->assertSuccessful();
                [$unused, $cost] = $this->measure(fn () => $page->set(
                    $class === CreateOrder::class ? 'data.notes' : 'data.customer_address', 'Synthetic interactive profiling',
                )->assertSuccessful());
                $evidence[$label.'_interactive'] = $cost;
            }
            $this->writeEvidence('documents_'.$role, $evidence);
        }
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
        $path = $directory.'/b93-batch3-'.DB::getDriverName().'.json';
        $existing = is_file($path) ? json_decode(file_get_contents($path), true) : [];
        $existing[$key] = $data;
        file_put_contents($path, json_encode($existing, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }
}
