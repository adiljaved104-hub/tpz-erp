<?php

namespace Tests\Feature\Inventory;

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationStatus;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Exceptions\InsufficientInventoryException;
use App\Filament\Pages\SalesWorkspace;
use App\Livewire\WorkspaceReservations;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\ProductInventory;
use App\Models\SalesReservation;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\ManualReservationOrderConversion;
use App\Services\Inventory\ManualStockReservationService;
use App\Services\Inventory\SalesReservationService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Orders\OrderReservationReleaseService;
use App\Services\Orders\OrderService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class SalesReservationTest extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    public function test_two_line_reservation_converts_once_and_fulfillment_consumes_original_sources(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $handler = $this->responsibilityUser(EmployeeRole::Staff);
        $first = ProductInventory::factory()->create(['available_quantity' => 5, 'reserved_quantity' => 0, 'damaged_quantity' => 0, 'average_cost' => '100.0000']);
        $second = ProductInventory::factory()->create(['warehouse_id' => $first->warehouse_id, 'available_quantity' => 5, 'reserved_quantity' => 0, 'damaged_quantity' => 0, 'average_cost' => '100.0000']);
        $accountId = $this->allocate($first, $owner, $handler);
        $this->allocate($second, $owner, $owner);
        $platform = MarketplacePlatform::factory()->create();
        $platform->forceFill(['automatic_tax_invoice_enabled' => true])->save();
        $data = new SaveAndReserveOrderData($first->warehouse_id, $platform->id, 'SRV-QA-'.Str::uuid(), '2026-12-23',
            $handler->employee->id, 'Two products for one order', [
                new OrderItemData($first->product_id, 2, '140.00', allocationSources: [$accountId => 2]),
                new OrderItemData($second->product_id, 1, '150.00'),
            ], (string) Str::uuid(), invoiceCustomerName: 'Synthetic buyer', invoiceCustomerTrn: '123456789012345');

        $service = app(SalesReservationService::class);
        $group = $service->create($data, $owner);
        $this->assertSame($group->id, $service->create($data, $owner)->id);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tax_invoices', 0);
        $this->assertSame([2, 1], [$first->fresh()->reserved_quantity, $second->fresh()->reserved_quantity]);
        $this->assertSame([5, 5], [$first->fresh()->available_quantity, $second->fresh()->available_quantity]);
        $hold = $group->holds()->where('sales_reservation_line', 1)->sole();
        $this->assertSame($accountId, $hold->allocationLines()->sole()->account_id);
        $this->assertFalse(app(ManualReservationOrderConversion::class)->eligible($owner, $hold));
        $this->assertFalse(app(ManualStockReservationService::class)->allowsRelease($owner, $hold));
        foreach ([InventoryPermission::View, OrderPermission::View] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($handler->employee, $permission->value, EmployeePermissionEffect::Allow, 'Synthetic scope test', $owner);
        }
        $this->assertFalse($service->visible($handler)->whereKey($group->id)->exists());

        $before = StockMovement::count();
        $duplicate = new SaveAndReserveOrderData(
            $first->warehouse_id, $platform->id, ' '.strtolower($data->externalOrderNumber).' ', $data->orderDate,
            $owner->employee->id, null, [new OrderItemData($second->product_id, 1, '150.00')], (string) Str::uuid(),
        );
        foreach (['saveDraft', 'saveAndReserve', 'saveAsShipped'] as $action) {
            try {
                app(OrderService::class)->{$action}($duplicate, $owner);
                $this->fail('A normal order reused a marketplace number held by a Sales Reservation.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('external_order_number', $exception->errors());
            }
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame($before, StockMovement::count());
        $this->assertSame([2, 1], [$first->fresh()->reserved_quantity, $second->fresh()->reserved_quantity]);

        $order = $service->convert($group->id, $owner);
        $this->assertNull($group->fresh()->open_external_identity_hash);
        $this->assertNotNull($order->external_identity_hash);
        $this->assertSame($order->id, $service->convert($group->id, $owner)->id);
        $this->assertSame(OrderStatus::Reserved, $order->status);
        $this->assertSame($handler->employee->id, $order->handled_by_employee_id);
        $this->assertSame($data->externalOrderNumber, $order->external_order_number);
        $this->assertSame('123456789012345', $order->invoice_customer_trn);
        $this->assertSame($hold->id, $order->items()->where('line_number', 1)->sole()->reservations()->sole()->id);
        $this->assertSame($before, StockMovement::count());
        $this->assertDatabaseCount('inventory_reservations', 2);
        $this->assertDatabaseCount('order_fulfillments', 0);
        $this->assertDatabaseCount('tax_invoices', 0);

        app(OrderService::class)->fulfill($order, (string) Str::uuid(), $owner);
        $this->assertSame(InventoryReservationStatus::Fulfilled, $hold->fresh()->status);
        $this->assertSame([3, 4], [$first->fresh()->available_quantity, $second->fresh()->available_quantity]);
        $this->assertSame([0, 0], [$first->fresh()->reserved_quantity, $second->fresh()->reserved_quantity]);
    }

    public function test_insufficient_second_line_rolls_back_and_release_restores_both_holds(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $first = ProductInventory::factory()->create(['available_quantity' => 4, 'reserved_quantity' => 0, 'damaged_quantity' => 0]);
        $second = ProductInventory::factory()->create(['warehouse_id' => $first->warehouse_id, 'available_quantity' => 1, 'reserved_quantity' => 0, 'damaged_quantity' => 0]);
        $this->allocate($first, $owner, $owner);
        $this->allocate($second, $owner, $owner);
        $service = app(SalesReservationService::class);
        $request = fn (int $quantity): SaveAndReserveOrderData => new SaveAndReserveOrderData(
            $first->warehouse_id, null, null, '2026-12-23', $owner->employee->id, null, [
                new OrderItemData($first->product_id, 1, '140.00'),
                new OrderItemData($second->product_id, $quantity, '150.00'),
            ], (string) Str::uuid(),
        );
        try {
            $service->create($request(2), $owner);
            $this->fail('An unavailable line must roll back the whole reservation.');
        } catch (InsufficientInventoryException) {
            $this->assertDatabaseCount('sales_reservations', 0);
            $this->assertDatabaseCount('inventory_reservations', 0);
            $this->assertSame(0, $first->fresh()->reserved_quantity);
        }

        $group = $service->create($request(1), $owner);
        $service->release($group->id, 'Customer cancelled', $owner);
        $service->release($group->id, 'Customer cancelled', $owner);
        $this->assertNotNull($group->fresh()->released_at);
        $this->assertSame(2, $group->holds()->where('status', InventoryReservationStatus::Released)->count());
        $this->assertSame([4, 1], [$first->fresh()->available_quantity, $second->fresh()->available_quantity]);
        $this->assertSame([0, 0], [$first->fresh()->reserved_quantity, $second->fresh()->reserved_quantity]);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_open_group_is_listed_and_converted_by_the_workspace_action(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $inventory = ProductInventory::factory()->create(['available_quantity' => 5, 'reserved_quantity' => 0, 'damaged_quantity' => 0]);
        $this->allocate($inventory, $owner, $owner);
        $platform = MarketplacePlatform::factory()->create();
        $group = app(SalesReservationService::class)->create(new SaveAndReserveOrderData(
            $inventory->warehouse_id, $platform->id, null, '2026-12-23', $owner->employee->id, null,
            [new OrderItemData($inventory->product_id, 2, '100.00')], (string) Str::uuid(),
        ), $owner);

        $workspace = Livewire::actingAs($owner)->test(WorkspaceReservations::class, ['salesOnly' => true, 'includeIndependentSalesHolds' => true])
            ->assertViewHas('reservationCounts', fn ($counts) => $counts->total === 1 && $counts->active === 1)
            ->assertViewHas('locations', fn ($locations) => $locations->has($inventory->warehouse_id))
            ->assertViewHas('platforms', fn ($platforms) => $platforms->has($platform->id))
            ->call('selectStatus', 'active')
            ->assertSee($group->reference)
            ->call('prepareSalesReservation', $group->id, 'convert')
            ->call('confirmSalesReservation')
            ->assertHasNoErrors()
            ->assertSee($group->reference)
            ->assertSee('Converted')
            ->assertViewHas('reservationCounts', fn ($counts) => $counts->active === 1);
        $this->assertNotNull(SalesReservation::query()->sole()->converted_order_id);
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
        $this->assertDatabaseCount('order_fulfillments', 0);

        app(OrderReservationReleaseService::class)->release(Order::query()->sole(), $owner, 'Synthetic release of converted order', (string) Str::uuid());
        $workspace->call('selectStatus', 'active')->assertDontSee($group->reference)
            ->call('selectStatus', 'released')->assertSee($group->reference)
            ->assertViewHas('reservationCounts', fn ($counts) => $counts->released === 1 && $counts->active === 0);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
    }

    public function test_workspace_reservation_button_submits_the_order_form_without_shipping(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $inventory = ProductInventory::factory()->create(['available_quantity' => 5, 'reserved_quantity' => 0, 'damaged_quantity' => 0]);
        $this->allocate($inventory, $owner, $owner);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);

        Livewire::test(SalesWorkspace::class)
            ->call('setTab', 'orders')
            ->assertSee('Sales Reservation')
            ->mountAction('createSalesReservation')
            ->assertActionMounted('createSalesReservation')
            ->assertMountedActionModalSee(['Reserve From', 'Save Reservation'])
            ->assertMountedActionModalDontSee('I confirm the products physically left')
            ->fillForm([
                'warehouse_id' => $inventory->warehouse_id,
                'order_date' => '2026-12-23',
                'handled_by_employee_id' => $owner->employee->id,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->set('mountedActions.0.data.items', ['reservation-line' => ['product_id' => $inventory->product_id,
                'quantity' => 2, 'selling_price' => '140.00', 'discount_total' => '0.00',
                'vat_rate' => '0.0000', 'allocation_sources' => []]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('activeTab', 'reservations');
        $this->assertDatabaseCount('sales_reservations', 1);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_fulfillments', 0);
        $this->assertSame(5, $inventory->fresh()->available_quantity);
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
    }

    private function allocate(ProductInventory $inventory, User $owner, User $holder): int
    {
        $ledger = app(InventoryAllocationService::class);
        $account = $ledger->employeeAccount($holder->employee->id);
        $ledger->ensureShadowCoverage($inventory, $owner);
        $ledger->reconcile($inventory, $account, $inventory->available_quantity, $owner, 'Synthetic sales reservation fixture');

        return $account->id;
    }
}
