<?php

namespace Tests\Feature\StockTransfers;

use App\Actions\StockTransfers\CancelStockTransfer;
use App\Actions\StockTransfers\CreateStockTransfer;
use App\Actions\StockTransfers\DispatchStockTransfer;
use App\Actions\StockTransfers\ReceiveStockTransfer;
use App\Actions\StockTransfers\ReturnStockTransferToSource;
use App\DTOs\StockTransfers\CreateStockTransferData;
use App\DTOs\StockTransfers\StockTransferItemData;
use App\Enums\EmployeeRole;
use App\Enums\InventoryLocationType;
use App\Enums\ProductCondition;
use App\Enums\StockMovementType;
use App\Enums\StockTransferPermission;
use App\Enums\StockTransferStatus;
use App\Exceptions\InsufficientInventoryException;
use App\Exceptions\InvalidStockTransferTransitionException;
use App\Filament\Resources\StockTransfers\Pages\ViewStockTransfer;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationTransitionLine;
use App\Models\MarketplacePlatform;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\StockTransferAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\InventoryLocationOverviewService;
use App\Services\Qc\QcExceptionSettingsService;
use App\Services\Qc\QcStockTransferAssignmentService;
use App\Services\StockTransfers\StockTransferAdvancedService;
use App\Services\StockTransfers\StockTransferReservationService;
use App\Services\StockTransfers\StockTransferService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class StockTransferWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_r02_transfer_releases_and_moves_only_selected_stock_once(): void
    {
        [$owner, $source, $destination, $product, $inventory] = $this->foundation();
        $ledger = app(InventoryAllocationService::class);
        $ledger->ensureShadowCoverage($inventory, $owner);
        $holder = $ledger->employeeAccount($this->user(EmployeeRole::Staff)->employee->id);
        $ledger->reconcile($inventory, $holder, 5, $owner, 'Selected transfer stock');
        $holds = app(StockTransferReservationService::class);
        $draft = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 4)]);
        $key = (string) Str::uuid();
        $holds->reserve($draft, $key, $owner);
        $holds->reserve($draft, $key, $owner);
        $this->assertSame(4, $inventory->fresh()->reserved_quantity);
        $this->assertDatabaseHas('inventory_allocation_balances', ['account_id' => $ledger->systemAccount()->id, 'reserved_quantity' => 4]);
        app(CancelStockTransfer::class)->handle($draft, 'Cancelled before dispatch', (string) Str::uuid(), $owner);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertSame(0, (int) $inventory->allocationBalances()->sum('reserved_quantity'));

        $unselected = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 6)]);
        try {
            $holds->reserve($unselected, (string) Str::uuid(), $owner);
            $this->fail('A company hold cannot silently use an employee allocation.');
        } catch (ValidationException) {
        }
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertSame(0, (int) $inventory->allocationBalances()->sum('reserved_quantity'));
        $this->assertSame(0, $unselected->reservations()->count());

        $draft = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 4)]);
        $item = $draft->items()->sole();
        $holds->reserve($draft, (string) Str::uuid(), $owner, [$item->id => [$holder->id => 4]]);
        $service = app(StockTransferAdvancedService::class);
        $key = (string) Str::uuid();
        $service->ship($draft, [$item->id => 2], $key, $owner);
        $service->ship($draft, [$item->id => 2], $key, $owner);
        try {
            $service->ship($draft, [$item->id => 1], $key, $owner);
            $this->fail('A changed shipment cannot reuse a posting key.');
        } catch (ValidationException) {
        }
        $this->assertSame(8, $inventory->fresh()->available_quantity);
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
        $this->assertDatabaseHas('inventory_allocation_balances', ['account_id' => $holder->id, 'allocated_quantity' => 3, 'reserved_quantity' => 2]);
        $service->ship($draft, [$item->id => 2], (string) Str::uuid(), $owner);
        $key = (string) Str::uuid();
        $service->receive($draft, [$item->id => 2], $key, $owner);
        $service->receive($draft, [$item->id => 2], $key, $owner);
        $service->receive($draft, [$item->id => 2], (string) Str::uuid(), $owner);
        $to = ProductInventory::query()->where('warehouse_id', $destination->id)->sole();
        $this->assertSame(4, $to->available_quantity);
        $this->assertSame(6, $inventory->fresh()->available_quantity);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertSame(0, (int) $inventory->allocationBalances()->sum('reserved_quantity'));
        $this->assertSame(6, (int) $inventory->allocationBalances()->sum('allocated_quantity'));
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $to->id, 'account_id' => $holder->id, 'allocated_quantity' => 4]);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $inventory->id, 'account_id' => $ledger->systemAccount()->id, 'allocated_quantity' => 5]);
    }

    public function test_r02_historical_partial_shipment_key_without_item_proof_cannot_post_again(): void
    {
        [$owner, $source, $destination, $product, $inventory] = $this->foundation();
        $transfer = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 4)]);
        $item = $transfer->items()->sole();
        $key = (string) Str::uuid();
        $service = app(StockTransferAdvancedService::class);
        $service->ship($transfer, [$item->id => 1], $key, $owner);
        // Legacy partial shipments used an unrelated random movement key.
        DB::table('stock_movements')->where('movement_type', StockMovementType::TransferDispatch->value)->update(['idempotency_key' => (string) Str::uuid()]);
        try {
            $service->ship($transfer->fresh(), [$item->id => 1], $key, $owner);
            $this->fail('A historical request without exact posting proof must stop.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }
        $this->assertSame(9, $inventory->fresh()->available_quantity);
        $this->assertSame(1, $transfer->items()->sole()->dispatched_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_draft_dispatch_and_receive_are_atomic_and_preserve_company_owned_quantity(): void
    {
        [$owner, $source, $destination, $product, $sourceInventory] = $this->foundation(10, 2, '100.0000');
        ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $destination->id, 'available_quantity' => 5, 'reserved_quantity' => 0, 'damaged_quantity' => 0, 'average_cost' => '200.0000']);
        $transfer = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 4)]);
        $beforeOwned = ProductInventory::query()->sum('available_quantity') + ProductInventory::query()->sum('damaged_quantity');

        $transfer = app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $owner);
        $this->assertSame(StockTransferStatus::Dispatched, $transfer->status);
        $this->assertSame(6, $sourceInventory->refresh()->available_quantity);
        $this->assertSame(2, $sourceInventory->reserved_quantity);
        $this->assertSame('100.0000', $sourceInventory->average_cost);
        $this->assertSame(4, $transfer->items->first()->inTransitQuantity());
        $this->assertSame($beforeOwned, ProductInventory::query()->sum('available_quantity') + ProductInventory::query()->sum('damaged_quantity') + $transfer->items->sum->inTransitQuantity());

        $transfer = app(ReceiveStockTransfer::class)->handle($transfer, (string) Str::uuid(), $owner);
        $destinationInventory = ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $destination->id)->firstOrFail();
        $this->assertSame(StockTransferStatus::Received, $transfer->status);
        $this->assertSame(9, $destinationInventory->available_quantity);
        $this->assertSame('155.5556', $destinationInventory->average_cost);
        $this->assertSame(0, $transfer->items->first()->inTransitQuantity());
        $this->assertSame($beforeOwned, ProductInventory::query()->sum('available_quantity') + ProductInventory::query()->sum('damaged_quantity'));
        $this->assertSame([StockMovementType::TransferDispatch, StockMovementType::TransferReceipt], StockMovement::query()->orderBy('id')->pluck('movement_type')->all());
    }

    public function test_dispatch_rejects_reserved_stock_and_rolls_back_every_line(): void
    {
        [$owner, $source, $destination, $first, $firstInventory] = $this->foundation(10, 7, '100.0000');
        $second = Product::factory()->create();
        ProductInventory::factory()->create(['product_id' => $second->id, 'warehouse_id' => $source->id, 'available_quantity' => 1, 'reserved_quantity' => 0, 'average_cost' => '50.0000']);
        $transfer = $this->draft($owner, $source, $destination, [new StockTransferItemData($first->id, 4), new StockTransferItemData($second->id, 2)]);

        try {
            app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $owner);
            $this->fail('Dispatch must reject insufficient Sellable inventory.');
        } catch (InsufficientInventoryException) {
        }

        $this->assertSame(10, $firstInventory->refresh()->available_quantity);
        $this->assertSame(StockTransferStatus::Draft, $transfer->refresh()->status);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame([0, 0], $transfer->items()->orderBy('id')->pluck('dispatched_quantity')->all());
    }

    public function test_dispatch_allows_quantity_below_sellable_stock_when_inventory_has_reservations(): void
    {
        [$owner, $source, $destination, $product, $sourceInventory] = $this->foundation(12, 7, '1217.1428');
        $transfer = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 3)]);

        app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $owner);

        $sourceInventory->refresh();
        $this->assertSame(9, $sourceInventory->available_quantity);
        $this->assertSame(7, $sourceInventory->reserved_quantity);
        $this->assertSame(2, $sourceInventory->sellableQuantity());
        $this->assertSame('1217.1428', $sourceInventory->average_cost);
    }

    public function test_dispatch_allows_quantity_equal_to_sellable_stock_when_inventory_has_reservations(): void
    {
        [$owner, $source, $destination, $product, $sourceInventory] = $this->foundation(12, 7, '1217.1428');
        $transfer = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 5)]);

        app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $owner);

        $sourceInventory->refresh();
        $this->assertSame(7, $sourceInventory->available_quantity);
        $this->assertSame(7, $sourceInventory->reserved_quantity);
        $this->assertSame(0, $sourceInventory->sellableQuantity());
        $this->assertSame('1217.1428', $sourceInventory->average_cost);
    }

    public function test_dispatch_rejects_quantity_above_sellable_stock_when_inventory_has_reservations(): void
    {
        [$owner, $source, $destination, $product, $sourceInventory] = $this->foundation(12, 7, '1217.1428');
        $transfer = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 6)]);

        $this->expectException(InsufficientInventoryException::class);

        try {
            app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $owner);
        } finally {
            $sourceInventory->refresh();
            $this->assertSame(12, $sourceInventory->available_quantity);
            $this->assertSame(7, $sourceInventory->reserved_quantity);
            $this->assertSame(5, $sourceInventory->sellableQuantity());
            $this->assertSame('1217.1428', $sourceInventory->average_cost);
        }
    }

    public function test_receive_creates_missing_destination_inventory_and_double_actions_are_blocked(): void
    {
        [$owner, $source, $destination, $product] = $this->foundation(5, 0, '75.2500');
        $transfer = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 2)]);
        $dispatchKey = (string) Str::uuid();
        app(DispatchStockTransfer::class)->handle($transfer, $dispatchKey, $owner);
        $this->assertSame(1, StockMovement::query()->count());
        app(DispatchStockTransfer::class)->handle($transfer->refresh(), $dispatchKey, $owner);
        $this->assertSame(1, StockMovement::query()->count());

        $receiptKey = (string) Str::uuid();
        app(ReceiveStockTransfer::class)->handle($transfer->refresh(), $receiptKey, $owner);
        $inventory = ProductInventory::query()->where('warehouse_id', $destination->id)->where('product_id', $product->id)->firstOrFail();
        $this->assertSame(2, $inventory->available_quantity);
        $this->assertSame('75.2500', $inventory->average_cost);
        app(ReceiveStockTransfer::class)->handle($transfer->refresh(), $receiptKey, $owner);
        $this->assertSame(2, StockMovement::query()->count());
    }

    public function test_dispatched_transfer_can_only_be_returned_with_a_reason(): void
    {
        [$owner, $source, $destination, $product, $inventory] = $this->foundation(8, 0, '125.0000');
        $transfer = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 3)]);
        app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $owner);
        $transfer = app(ReturnStockTransferToSource::class)->handle($transfer->refresh(), 'Courier returned shipment', (string) Str::uuid(), $owner);

        $this->assertSame(StockTransferStatus::Returned, $transfer->status);
        $this->assertSame(8, $inventory->refresh()->available_quantity);
        $this->assertSame(3, $transfer->items->first()->returned_quantity);
        $this->assertSame(StockMovementType::TransferReturnedToSource, StockMovement::query()->latest('id')->value('movement_type'));
    }

    public function test_cancel_is_draft_only_and_changes_no_inventory(): void
    {
        [$owner, $source, $destination, $product, $inventory] = $this->foundation();
        $transfer = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 1)]);
        $transfer = app(CancelStockTransfer::class)->handle($transfer, 'No longer required', (string) Str::uuid(), $owner);
        $this->assertSame(StockTransferStatus::Cancelled, $transfer->status);
        $this->assertSame(10, $inventory->refresh()->available_quantity);
        $this->expectException(InvalidStockTransferTransitionException::class);
        app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $owner);
    }

    public function test_permission_defaults_and_financial_activity_safety(): void
    {
        $authorization = app(StockTransferAuthorization::class);
        $owner = $this->user(EmployeeRole::Owner);
        $admin = $this->user(EmployeeRole::Admin);
        $manager = $this->user(EmployeeRole::Manager);
        $staff = $this->user(EmployeeRole::Staff);
        $this->assertTrue($authorization->allows($owner, StockTransferPermission::ViewCost));
        $this->assertTrue($authorization->allows($admin, StockTransferPermission::Dispatch));
        $this->assertFalse($authorization->allows($admin, StockTransferPermission::ViewCost));
        $this->assertTrue($authorization->allows($manager, StockTransferPermission::Create));
        $this->assertFalse($authorization->allows($manager, StockTransferPermission::Dispatch));
        $this->assertFalse($authorization->allows($staff, StockTransferPermission::View));

        [$owner2, $source, $destination, $product] = $this->foundation();
        $transfer = $this->draft($owner2, $source, $destination, [new StockTransferItemData($product->id, 1)]);
        app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $owner2);
        $payload = ActivityLog::query()->where('event', 'stock_transfer.dispatched')->value('properties');
        $this->assertStringNotContainsString('cost', strtolower(json_encode($payload)));
        $this->assertStringNotContainsString('average', strtolower(json_encode($payload)));
    }

    public function test_overview_counts_in_transit_without_double_counting(): void
    {
        [$owner, $source, $destination, $product] = $this->foundation(10, 0, '100.0000');
        $transfer = $this->draft($owner, $source, $destination, [new StockTransferItemData($product->id, 4)]);
        app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $owner);
        $row = app(InventoryLocationOverviewService::class)->forUser($owner)->firstWhere(fn (array $row): bool => $row['product']->id === $product->id);
        $this->assertSame(6, $row['total_on_hand']);
        $this->assertSame(4, $row['in_transit']);
        $this->assertSame(10, $row['total_owned']);
        $this->assertSame('400.0000', $row['in_transit_value']);
    }

    private function draft(User $actor, Warehouse $source, Warehouse $destination, array $items): StockTransfer
    {
        return app(CreateStockTransfer::class)->handle(new CreateStockTransferData($source->id, $destination->id, today()->toDateString(), $items, (string) Str::uuid()), $actor);
    }

    private function foundation(int $available = 10, int $reserved = 0, string $average = '100.0000'): array
    {
        $owner = $this->user(EmployeeRole::Owner);
        $source = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $destination = Warehouse::factory()->create(['name' => 'Destination', 'code' => 'DEST', 'location_type' => InventoryLocationType::CompanyWarehouse, 'status' => true]);
        $product = Product::factory()->create();
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $source->id, 'available_quantity' => $available, 'reserved_quantity' => $reserved, 'damaged_quantity' => 0, 'average_cost' => $average]);

        return [$owner, $source, $destination, $product, $inventory];
    }

    private function user(EmployeeRole $role): User
    {
        $user = User::factory()->create();
        Employee::factory()->for($user)->role($role)->create(['email' => $user->email]);

        return $user->refresh();
    }

    public function test_ten_reserved_eight_received_closes_two_at_source_without_physical_credit(): void
    {
        [$owner, $source, $destination, $holder, $transfer] = $this->partialClosureFixture();
        $item = $transfer->items->sole();
        $advanced = app(StockTransferAdvancedService::class);
        $advanced->ship($transfer, [$item->id => 8], (string) Str::uuid(), $owner);
        $advanced->receive($transfer->fresh(), [$item->id => 8], (string) Str::uuid(), $owner);
        $this->assertSame([2, 2], [$source->refresh()->available_quantity, $source->refresh()->reserved_quantity]);
        $before = StockMovement::count();
        $key = (string) Str::uuid();
        $service = app(StockTransferService::class);
        $service->closeUnshippedRemainder($transfer->fresh(), 'Two units physically confirmed at original source.', $key, $owner, true);
        $this->assertSame(StockTransferStatus::Received, $transfer->fresh()->status);
        $this->assertSame([10, 8, 8, 0], [$item->refresh()->quantity, $item->dispatched_quantity, $item->received_quantity, $item->returned_quantity]);
        $this->assertSame([2, 0, '100.0000'], [$source->refresh()->available_quantity, $source->reserved_quantity, $source->average_cost]);
        $this->assertSame(8, ProductInventory::where('warehouse_id', $destination->id)->where('product_id', $source->product_id)->sole()->available_quantity);
        $this->assertSame([2, 0], array_values(InventoryAllocationBalance::where('product_inventory_id', $source->id)->where('account_id', $holder->id)->sole()->only(['allocated_quantity', 'reserved_quantity'])));
        $this->assertSame(0, $transfer->reservations()->where('status', 'active')->count());
        $this->assertSame($before + 1, StockMovement::count());
        $this->assertSame([0, -2], array_values(StockMovement::latest('id')->firstOrFail()->only(['available_delta', 'reserved_delta'])));
        $service->closeUnshippedRemainder($transfer->fresh(), 'Two units physically confirmed at original source.', $key, $owner, true);
        $this->assertSame($before + 1, StockMovement::count());
        $this->assertSame([$item->id => 2], $transfer->fresh()->closedUnshippedQuantities());
    }

    public function test_ten_dispatched_eight_received_returns_only_two_not_all_ten(): void
    {
        [$owner, $source, $destination, $holder, $transfer] = $this->partialClosureFixture();
        $item = $transfer->items->sole();
        $advanced = app(StockTransferAdvancedService::class);
        $advanced->ship($transfer, [$item->id => 10], (string) Str::uuid(), $owner);
        $advanced->receive($transfer->fresh(), [$item->id => 8], (string) Str::uuid(), $owner);
        $key = (string) Str::uuid();
        app(StockTransferService::class)->returnToSource($transfer->fresh(), 'Remaining two physically returned to original source.', $key, $owner);
        $this->assertSame([2, 0], [$source->refresh()->available_quantity, $source->reserved_quantity]);
        $this->assertSame(8, ProductInventory::where('warehouse_id', $destination->id)->where('product_id', $source->product_id)->sole()->available_quantity);
        $this->assertSame(2, InventoryAllocationBalance::where('product_inventory_id', $source->id)->where('account_id', $holder->id)->sole()->allocated_quantity);
        $this->assertSame(0, InventoryAllocationTransitionLine::where('context_type', 'transfer')->where('context_id', $item->id)->sum('remaining_quantity'));
        $this->assertSame([8, 2, 0], [$item->refresh()->received_quantity, $item->returned_quantity, $item->inTransitQuantity()]);
        $before = StockMovement::count();
        app(StockTransferService::class)->returnToSource($transfer->fresh(), 'Remaining two physically returned to original source.', $key, $owner);
        $this->assertSame($before, StockMovement::count());
    }

    public function test_partial_closure_requires_source_confirmation_settled_transit_and_existing_authority(): void
    {
        [$owner, $source, , , $transfer] = $this->partialClosureFixture();
        $item = $transfer->items->sole();
        $advanced = app(StockTransferAdvancedService::class);
        $advanced->ship($transfer, [$item->id => 8], (string) Str::uuid(), $owner);
        $advanced->receive($transfer->fresh(), [$item->id => 7], (string) Str::uuid(), $owner);
        $before = StockMovement::count();
        try {
            app(StockTransferService::class)->closeUnshippedRemainder($transfer->fresh(), 'Two source units confirmed.', (string) Str::uuid(), $owner, true);
            $this->fail('In-transit stock must not be cancelled as unshipped.');
        } catch (InvalidStockTransferTransitionException) {
            $this->assertSame($before, StockMovement::count());
        }
        $advanced->receive($transfer->fresh(), [$item->id => 1], (string) Str::uuid(), $owner);
        $before = StockMovement::count();
        try {
            app(StockTransferService::class)->closeUnshippedRemainder($transfer->fresh(), 'Two source units confirmed.', (string) Str::uuid(), $owner, false);
            $this->fail('Physical source confirmation is required.');
        } catch (ValidationException) {
            $this->assertSame($before, StockMovement::count());
        }
        $staff = $this->user(EmployeeRole::Staff);
        try {
            app(StockTransferService::class)->closeUnshippedRemainder($transfer->fresh(), 'Two source units confirmed.', (string) Str::uuid(), $staff, true);
            $this->fail('Existing cancel permission and transfer scope remain required.');
        } catch (AuthorizationException) {
            $this->assertSame($before, StockMovement::count());
        }
        $this->assertSame([2, 2], [$source->refresh()->available_quantity, $source->reserved_quantity]);
    }

    public function test_legacy_hold_without_allocation_proof_is_not_silently_repaired_by_closure(): void
    {
        [$owner, $source, , , $transfer] = $this->partialClosureFixture();
        $item = $transfer->items->sole();
        $advanced = app(StockTransferAdvancedService::class);
        $advanced->ship($transfer, [$item->id => 8], (string) Str::uuid(), $owner);
        $advanced->receive($transfer->fresh(), [$item->id => 8], (string) Str::uuid(), $owner);
        $hold = $transfer->reservations()->where('status', 'active')->sole();
        // Reproduce legacy missing provenance only inside this disposable test.
        DB::table('inventory_allocation_reservation_lines')->where('inventory_reservation_id', $hold->inventory_reservation_id)->delete();
        $before = StockMovement::count();
        try {
            app(StockTransferService::class)->closeUnshippedRemainder($transfer->fresh(), 'Two source units confirmed.', (string) Str::uuid(), $owner, true);
            $this->fail('Legacy ownership gaps require a separate reviewed correction.');
        } catch (ValidationException) {
            $this->assertSame($before, StockMovement::count());
        }
        $this->assertSame([2, 2], [$source->refresh()->available_quantity, $source->reserved_quantity]);
        $this->assertSame('active', $hold->refresh()->status);
    }

    public function test_partial_close_ui_only_offers_actual_eligible_operations_and_preserves_history(): void
    {
        [$owner, , , , $transfer] = $this->partialClosureFixture();
        $item = $transfer->items->sole();
        $advanced = app(StockTransferAdvancedService::class);
        $advanced->ship($transfer, [$item->id => 8], (string) Str::uuid(), $owner);
        $advanced->receive($transfer->fresh(), [$item->id => 8], (string) Str::uuid(), $owner);
        Livewire::actingAs($owner)->test(ViewStockTransfer::class, ['record' => $transfer->id])
            ->assertActionVisible('closeUnshippedRemainder')->assertActionHidden('receive')->assertActionHidden('partialReceive')->assertActionHidden('return')
            ->callAction('closeUnshippedRemainder', ['confirmed_at_source' => true, 'reason' => 'Two unshipped units physically counted at source.', 'idempotency_key' => (string) Str::uuid()])
            ->assertHasNoActionErrors()->assertActionHidden('closeUnshippedRemainder')->assertSee('Closed at Source');
        $this->assertSame(StockTransferStatus::Received, $transfer->refresh()->status);
        $this->assertSame(10, $item->refresh()->quantity);
    }

    public function test_full_dispatch_refreshes_exact_reserved_source_balance_and_late_replays_cannot_move_stock(): void
    {
        [$owner, $source, , , $transfer] = $this->partialClosureFixture();
        $service = app(StockTransferService::class);
        $key = (string) Str::uuid();
        $service->dispatch($transfer, $key, $owner);
        $this->assertSame([0, 0], [$source->refresh()->available_quantity, $source->reserved_quantity]);
        $service->receive($transfer->fresh(), (string) Str::uuid(), $owner);
        $before = StockMovement::count();
        try {
            $service->closeUnshippedRemainder($transfer->fresh(), 'No source remainder exists.', (string) Str::uuid(), $owner, true);
            $this->fail('A complete transfer has no source remainder.');
        } catch (InvalidStockTransferTransitionException) {
            $this->assertSame($before, StockMovement::count());
        }
    }

    public function test_returned_first_shipment_and_later_partial_receipt_complete_without_extra_stock(): void
    {
        [$owner, $source, $destination, $holder, $transfer] = $this->partialClosureFixture();
        $item = $transfer->items->sole();
        $advanced = app(StockTransferAdvancedService::class);
        $advanced->ship($transfer, [$item->id => 2], (string) Str::uuid(), $owner);
        app(StockTransferService::class)->returnToSource($transfer->fresh(), 'First two units physically returned to source.', (string) Str::uuid(), $owner);
        $this->assertSame(StockTransferStatus::Dispatched, $transfer->fresh()->status);
        $this->assertSame([10, 8], [$source->refresh()->available_quantity, $source->reserved_quantity]);
        $advanced->ship($transfer->fresh(), [$item->id => 8], (string) Str::uuid(), $owner);
        $key = (string) Str::uuid();
        $advanced->receive($transfer->fresh(), [$item->id => 8], $key, $owner);
        $this->assertSame(StockTransferStatus::Received, $transfer->fresh()->status);
        $this->assertSame([10, 10, 8, 2, 0], [$item->refresh()->quantity, $item->dispatched_quantity, $item->received_quantity, $item->returned_quantity, $item->inTransitQuantity()]);
        $this->assertSame([2, 0], [$source->refresh()->available_quantity, $source->reserved_quantity]);
        $this->assertSame(8, ProductInventory::where('warehouse_id', $destination->id)->where('product_id', $source->product_id)->sole()->available_quantity);
        $this->assertSame(2, InventoryAllocationBalance::where('product_inventory_id', $source->id)->where('account_id', $holder->id)->sole()->allocated_quantity);
        $this->assertSame(0, $transfer->reservations()->where('status', 'active')->count());
        $count = StockMovement::count();
        $advanced->receive($transfer->fresh(), [$item->id => 8], $key, $owner);
        $this->assertSame($count, StockMovement::count());
    }

    private function partialClosureFixture(): array
    {
        $owner = User::factory()->create();
        Employee::factory()->for($owner)->role(EmployeeRole::Owner)->create(['email' => $owner->email]);
        $owner->refresh();
        $sourceWarehouse = Warehouse::where('code', 'MAIN')->sole();
        $platform = MarketplacePlatform::factory()->create();
        $destination = Warehouse::factory()->create(['location_type' => InventoryLocationType::MarketplaceFulfilment, 'marketplace_platform_id' => $platform->id]);
        $product = Product::factory()->create(['condition' => ProductCondition::Renewed]);
        $source = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $sourceWarehouse->id, 'available_quantity' => 10, 'reserved_quantity' => 0, 'average_cost' => '100.0000']);
        $ledger = app(InventoryAllocationService::class);
        $ledger->ensureShadowCoverage($source, $owner);
        $holder = $ledger->employeeAccount($owner->employee->id);
        $ledger->reconcile($source, $holder, 10, $owner, 'Disposable partial-transfer test ownership');
        $transfer = app(CreateStockTransfer::class)->handle(new CreateStockTransferData($sourceWarehouse->id, $destination->id, today()->toDateString(), [new StockTransferItemData($product->id, 10)], (string) Str::uuid()), $owner);
        app(QcExceptionSettingsService::class)->save(['enabled' => true, 'duration_mode' => 'one_day'], $owner);
        app(QcStockTransferAssignmentService::class)->approveException($transfer, $transfer->items->sole()->id, 10, 'Owner approved disposable repeat QC exception.', (string) Str::uuid(), $owner);
        app(StockTransferReservationService::class)->reserve($transfer, (string) Str::uuid(), $owner, [$transfer->items->sole()->id => [$holder->id => 10]]);

        return [$owner, $source, $destination, $holder, $transfer];
    }
}
