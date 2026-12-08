<?php

namespace Tests\Feature\StockTransfers;

use App\Enums\EmployeeRole;
use App\Enums\InventoryLocationType;
use App\Filament\Resources\StockTransfers\Pages\CreateStockTransfer;
use App\Models\EmployeePermissionOverride;
use App\Models\MarketplacePlatform;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\Warehouse;
use App\Services\StockTransfers\StockTransferResponsibilityScopeService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class StockTransferRestrictedConfirmationTest extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    public function test_restricted_employee_can_open_confirmation_without_creating_or_shipping(): void
    {
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        foreach (['stock_transfer.view', 'stock_transfer.create', 'stock_transfer.dispatch', 'inventory.view'] as $key) {
            EmployeePermissionOverride::query()->create(['employee_id' => $staff->employee->id, 'permission_key' => $key, 'effect' => 'allow', 'granted_by_user_id' => $staff->id]);
        }
        $source = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $platform = MarketplacePlatform::factory()->create();
        $destination = Warehouse::factory()->create(['location_type' => InventoryLocationType::MarketplaceFulfilment, 'marketplace_platform_id' => $platform->id, 'status' => true]);
        $one = Product::factory()->create(['condition' => 'new']);
        $two = Product::factory()->create(['condition' => 'new']);
        $inventoryOne = ProductInventory::factory()->create(['product_id' => $one->id, 'warehouse_id' => $source->id, 'available_quantity' => 1, 'reserved_quantity' => 0]);
        $inventoryTwo = ProductInventory::factory()->create(['product_id' => $two->id, 'warehouse_id' => $source->id, 'available_quantity' => 16, 'reserved_quantity' => 0]);
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->grantInventoryResponsibility($staff->employee, $inventoryOne, $owner, $platform->id);
        $this->grantInventoryResponsibility($staff->employee, $inventoryTwo, $owner, $platform->id);
        $action = TestAction::make('createAndShip')->schemaComponent('form-actions', 'content');
        $component = Livewire::actingAs($staff)->test(CreateStockTransfer::class)
            ->fillForm(['source_warehouse_id' => $source->id, 'destination_warehouse_id' => $destination->id, 'transfer_date' => now()->toDateString(), 'handled_by_employee_id' => $staff->employee->id, 'notes' => 'FBO', 'items' => [['product_id' => $one->id, 'quantity' => 1], ['product_id' => $two->id, 'quantity' => 4]]])
            ->mountAction($action)->assertActionMounted($action)->assertNoRedirect()
            ->unmountAction()->assertActionNotMounted($action)->assertNoRedirect();
        $this->assertDatabaseCount('stock_transfers', 0);
        $this->assertDatabaseCount('stock_transfer_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $component->mountAction($action)->assertActionMounted($action);
        ResponsibilityAssignment::query()->where('employee_id', $staff->employee->id)->update(['ended_at' => now()->subSecond()]);
        $component->callMountedAction()->assertHasFormErrors([], 'form')->assertNoRedirect();
        $this->assertContains('This product is outside your current responsibility for the selected transfer locations.', $component->instance()->getErrorBag()->all());
        $this->assertDatabaseCount('stock_transfers', 0);
        $this->assertDatabaseCount('stock_transfer_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);

    }

    public function test_product_options_reuse_current_responsibility_without_granting_access_from_stock(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        foreach (['stock_transfer.view', 'stock_transfer.create', 'stock_transfer.dispatch', 'inventory.view'] as $key) {
            EmployeePermissionOverride::query()->create(['employee_id' => $staff->employee->id, 'permission_key' => $key, 'effect' => 'allow', 'granted_by_user_id' => $owner->id]);
        }
        $source = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $platform = MarketplacePlatform::factory()->create();
        $destination = Warehouse::factory()->create(['location_type' => InventoryLocationType::MarketplaceFulfilment, 'marketplace_platform_id' => $platform->id, 'status' => true]);
        $allowed = Product::factory()->create(['condition' => 'new']);
        $denied = Product::factory()->create(['condition' => 'new']);
        $inventory = ProductInventory::factory()->create(['product_id' => $allowed->id, 'warehouse_id' => $source->id, 'available_quantity' => 5, 'reserved_quantity' => 0]);
        ProductInventory::factory()->create(['product_id' => $denied->id, 'warehouse_id' => $source->id, 'available_quantity' => 5, 'reserved_quantity' => 0]);
        $this->grantInventoryResponsibility($staff->employee, $inventory, $owner, $platform->id);
        $scope = app(StockTransferResponsibilityScopeService::class);
        Livewire::actingAs($staff)->test(CreateStockTransfer::class)
            ->fillForm(['source_warehouse_id' => $source->id, 'destination_warehouse_id' => $destination->id])
            ->assertSee($allowed->sku)->assertDontSee($denied->sku);
        $this->assertTrue($scope->canAccessProducts($staff, [$allowed->id], $source, $destination));
        $this->assertFalse($scope->canAccessProducts($staff, [$denied->id], $source, $destination));
        Livewire::actingAs($owner)->test(CreateStockTransfer::class)
            ->fillForm(['source_warehouse_id' => $source->id, 'destination_warehouse_id' => $destination->id])
            ->assertSee($allowed->sku)->assertSee($denied->sku);
        $destination->update(['marketplace_platform_id' => MarketplacePlatform::factory()->create()->id]);
        Livewire::actingAs($staff)->test(CreateStockTransfer::class)
            ->fillForm(['source_warehouse_id' => $source->id, 'destination_warehouse_id' => $destination->id])
            ->assertDontSee($allowed->sku)->assertDontSee($denied->sku);
        $destination->update(['marketplace_platform_id' => $platform->id]);
        $inventory->update(['available_quantity' => 0]);
        Livewire::actingAs($staff)->test(CreateStockTransfer::class)
            ->fillForm(['source_warehouse_id' => $source->id, 'destination_warehouse_id' => $destination->id, 'transfer_date' => today()->toDateString(), 'items' => [['product_id' => $allowed->id, 'quantity' => 1]]])
            ->call('create')->assertHasFormErrors([], 'form')->assertNoRedirect()
            ->assertSee('This product is no longer available at the selected source. Select an available product.');
        $this->assertDatabaseCount('stock_transfers', 0);

    }

    public function test_out_of_scope_submission_returns_form_error_without_creating_transfer(): void
    {
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        foreach (['stock_transfer.view', 'stock_transfer.create', 'stock_transfer.dispatch', 'inventory.view'] as $key) {
            EmployeePermissionOverride::query()->create(['employee_id' => $staff->employee->id, 'permission_key' => $key, 'effect' => 'allow', 'granted_by_user_id' => $staff->id]);
        }
        $source = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $destination = Warehouse::factory()->create(['location_type' => InventoryLocationType::MarketplaceFulfilment, 'marketplace_platform_id' => MarketplacePlatform::factory()->create()->id, 'status' => true]);
        $product = Product::factory()->create(['condition' => 'new']);
        ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $source->id, 'available_quantity' => 5, 'reserved_quantity' => 0]);
        foreach (['createAndShip', 'createAndReserve', null] as $actionName) {
            $component = Livewire::actingAs($staff)->test(CreateStockTransfer::class)
                ->fillForm(['source_warehouse_id' => $source->id, 'destination_warehouse_id' => $destination->id, 'transfer_date' => now()->toDateString(), 'handled_by_employee_id' => $staff->employee->id, 'notes' => 'FBO', 'items' => [['product_id' => $product->id, 'quantity' => 4]]]);
            if ($actionName) {
                $action = TestAction::make($actionName)->schemaComponent('form-actions', 'content');
                $component->mountAction($action)->assertActionNotMounted($action);
            } else {
                $component->call('create');
            }
            $component->assertHasFormErrors([], 'form')->assertNoRedirect()
                ->assertSee('This product is outside your current responsibility for the selected transfer locations.');
        }
        $this->assertDatabaseCount('stock_transfers', 0);
        $this->assertDatabaseCount('stock_transfer_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
