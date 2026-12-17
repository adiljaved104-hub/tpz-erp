<?php

namespace Tests\Feature\Responsibilities;

use App\Actions\StockTransfers\CreateStockTransfer;
use App\DTOs\Inventory\ReleaseReservationData;
use App\DTOs\Inventory\ReserveInventoryData;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Responsibilities\TransferResponsibilityAssignmentData;
use App\DTOs\StockRequests\CreateStockRequestData;
use App\DTOs\StockRequests\StockRequestItemData;
use App\DTOs\StockTransfers\CreateStockTransferData;
use App\DTOs\StockTransfers\StockTransferItemData;
use App\Enums\DamagedStockPermission;
use App\Enums\DamagedStockSource;
use App\Enums\DamagedStockStatus;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryPermission;
use App\Enums\ProductCondition;
use App\Enums\StockRequestPurpose;
use App\Enums\StockRequestSourceStatus;
use App\Enums\StockTransferPermission;
use App\Http\Controllers\Api\Mobile\V1\DamagedInventoryController;
use App\Http\Controllers\Api\Mobile\V1\InventoryReservationController;
use App\Livewire\WorkspaceReservations;
use App\Models\DamagedStockEvent;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryReservation;
use App\Models\MarketplacePlatform;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\StockTransferReservation;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStockVisibilityGrant;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Inventory\DamagedItemsQueueService;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\InventoryReadService;
use App\Services\Inventory\ManualStockReservationService;
use App\Services\Inventory\StockRequestApprovalService;
use App\Services\Inventory\StockRequestExecutionService;
use App\Services\Inventory\StockRequestService;
use App\Services\Orders\OrderService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use App\Services\Responsibilities\ResponsibilityObligationReportService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use App\Services\Responsibilities\WarehouseStockActionScopeService;
use App\Services\StockTransfers\StockTransferReadService;
use App\Services\StockTransfers\StockTransferResponsibilityScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ResponsibilityOperationalAccessB2Test extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    private function fixture(): array
    {
        $f = $this->responsibilityFoundation(18);
        $f['successor'] = $this->responsibilityUser(EmployeeRole::Staff);
        foreach ([$f['employee'], $f['successor']->employee] as $employee) {
            foreach ([InventoryPermission::View, InventoryPermission::ViewLocationBalances, InventoryPermission::Reserve,
                InventoryPermission::ReleaseReservation, InventoryPermission::ViewStockRequests, InventoryPermission::CreateStockRequests,
                InventoryPermission::DecideOwnStockRequestSources] as $permission) {
                app(EmployeePermissionOverrideService::class)->change($employee, $permission->value, EmployeePermissionEffect::Allow, 'Synthetic B2 test permission', $f['owner']);
            }
        }
        $f['assignment'] = app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f, overrides: [
            'categoryId' => $f['product']->category_id, 'platformId' => $f['platform']->id,
            'warehouseId' => $f['inventory']->warehouse_id, 'condition' => ProductCondition::New,
        ]), $f['owner']);
        $ledger = app(InventoryAllocationService::class);
        $ledger->ensureShadowCoverage($f['inventory'], $f['owner']);
        $f['account'] = $ledger->employeeAccount($f['employee']->id);
        $ledger->reconcile($f['inventory'], $f['account'], 18, $f['owner'], 'Synthetic B2 initial custody');

        return $f;
    }

    private function handover(array $f, bool $automaticHandover = true): void
    {
        app(ResponsibilityAssignmentService::class)->transfer($f['assignment'], new TransferResponsibilityAssignmentData(
            $f['successor']->employee->id, 'Synthetic B2 responsibility handover', (string) Str::uuid(),
        ), $f['owner'], automaticHandover: $automaticHandover);
    }

    private function request(array $f, $actor = null, int $quantity = 6)
    {
        return app(StockRequestService::class)->create(new CreateStockRequestData(StockRequestPurpose::PermanentTransfer, null,
            [new StockRequestItemData($f['inventory']->id, $quantity)], 'Synthetic B2 request', (string) Str::uuid()), $actor ?? $f['employee']->user);
    }

    public function test_handover_revokes_allocation_based_visibility_without_reallocating_stock(): void
    {
        $f = $this->fixture();
        $reads = app(EmployeeOwnedInventoryReadService::class);
        $this->assertTrue($reads->inventoryIds($f['employee']->user)->exists());
        $before = DB::table('inventory_allocation_balances')->get()->map(fn ($r) => (array) $r)->all();
        $physical = $f['inventory']->getRawOriginal();
        // The existing scope-only mode still has its original strict contract.
        $this->handover($f, automaticHandover: false);
        $this->assertFalse($reads->inventoryIds($f['employee']->user)->exists());
        $this->assertFalse($reads->locationVisibleInventoryIds($f['employee']->user)->exists());
        $this->assertFalse(app(InventoryReadService::class)->inventories($f['employee']->user)->exists());
        $this->assertTrue($reads->locationVisibleInventoryIds($f['successor'])->exists());
        $this->assertFalse($reads->inventoryIds($f['successor'])->exists());
        $this->assertTrue(app(InventoryReadService::class)->inventories($f['successor'])->exists());
        $this->assertSame($before, DB::table('inventory_allocation_balances')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertEquals($physical, $f['inventory']->fresh()->getRawOriginal());
        $this->assertFalse(app(InventoryAllocationService::class)->canConsumeFromAccount($f['employee']->user, $f['account'], $f['inventory']));
        $this->assertFalse(app(InventoryAllocationService::class)->canConsumeFromAccount($f['successor'], $f['account'], $f['inventory']));
    }

    public function test_confirmed_automatic_handover_revokes_former_visibility_and_transfers_eligible_custody(): void
    {
        $f = $this->fixture();
        $reads = app(EmployeeOwnedInventoryReadService::class);
        $physical = $f['inventory']->getRawOriginal();
        $this->handover($f);
        $this->assertFalse($reads->inventoryIds($f['employee']->user)->exists());
        $this->assertFalse($reads->locationVisibleInventoryIds($f['employee']->user)->exists());
        $this->assertFalse(app(InventoryReadService::class)->inventories($f['employee']->user)->exists());
        $this->assertTrue($reads->inventoryIds($f['successor'])->exists());
        $this->assertTrue(app(InventoryReadService::class)->inventories($f['successor'])->exists());
        $this->assertSame(0, (int) $f['account']->balances()->where('product_inventory_id', $f['inventory']->id)->sum('allocated_quantity'));
        $this->assertSame(18, (int) $reads->balances($f['successor'])->where('product_inventory_id', $f['inventory']->id)->sum('allocated_quantity'));
        $this->assertEquals($physical, $f['inventory']->fresh()->getRawOriginal());
        $this->assertFalse(app(InventoryAllocationService::class)->canConsumeFromAccount($f['employee']->user, $f['account'], $f['inventory']));
        $this->assertFalse(app(InventoryAllocationService::class)->canConsumeFromAccount($f['successor'], $f['account'], $f['inventory']));
    }

    public function test_former_holder_cannot_reserve_or_replay_an_old_reservation_key(): void
    {
        $f = $this->fixture();
        $data = new ReserveInventoryData($f['inventory']->id, 2, 'Synthetic manual hold', (string) Str::uuid());
        app(ManualStockReservationService::class)->reserve($data, $f['employee']->user);
        $this->handover($f);
        $this->expectException(AuthorizationException::class);
        app(ManualStockReservationService::class)->reserve($data, $f['employee']->user);
    }

    public function test_successor_can_release_manual_hold_but_original_allocation_ownership_is_preserved(): void
    {
        $f = $this->fixture();
        $service = app(ManualStockReservationService::class);
        $service->reserve(new ReserveInventoryData($f['inventory']->id, 2, 'Synthetic manual hold', (string) Str::uuid()), $f['employee']->user);
        $reservation = InventoryReservation::query()->sole();
        $this->handover($f);
        $this->assertFalse($service->allowsRelease($f['employee']->user, $reservation));
        $this->assertTrue($service->allowsRelease($f['successor'], $reservation));
        $this->assertTrue(app(InventoryReadService::class)->reservations($f['successor'])->whereKey($reservation->id)->exists());
        Livewire::actingAs($f['successor'])->test(WorkspaceReservations::class, ['inventoryId' => $f['inventory']->id, 'manualContext' => true])
            ->assertSee('Synthetic manual hold')->call('prepareRelease', $reservation->id)->assertSet('releaseReservationId', $reservation->id);
        Livewire::actingAs($f['employee']->user)->test(WorkspaceReservations::class, ['inventoryId' => $f['inventory']->id, 'manualContext' => true])
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        $data = new ReleaseReservationData('Synthetic successor release', (string) Str::uuid());
        $service->release($reservation, $data, $f['successor']);
        $service->release($reservation->refresh(), $data, $f['successor']);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $balance = InventoryAllocationBalance::query()->where('account_id', $f['account']->id)->sole();
        $this->assertSame(18, $balance->allocated_quantity);
        $this->assertSame(0, $balance->reserved_quantity);
        $this->assertSame($f['employee']->user_id, $reservation->fresh()->reserved_by_user_id);
        $this->assertFalse(app(EmployeeOwnedInventoryReadService::class)->inventoryIds($f['successor'])->exists());
    }

    public function test_product_listing_does_not_authorize_a_different_marketplace_stock_location(): void
    {
        $f = $this->fixture();
        $noon = MarketplacePlatform::factory()->create();
        $amazonWarehouse = Warehouse::factory()->create(['location_type' => InventoryLocationType::MarketplaceFulfilment, 'marketplace_platform_id' => $f['platform']->id]);
        $noonWarehouse = Warehouse::factory()->create(['location_type' => InventoryLocationType::MarketplaceFulfilment, 'marketplace_platform_id' => $noon->id]);
        app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f, overrides: ['platformId' => $f['platform']->id]), $f['owner']);
        $amazon = ProductInventory::factory()->create(['product_id' => $f['product']->id, 'warehouse_id' => $amazonWarehouse->id]);
        $other = ProductInventory::factory()->create(['product_id' => $f['product']->id, 'warehouse_id' => $noonWarehouse->id]);
        $scope = app(ResponsibilityProductScopeService::class);
        $this->assertTrue($scope->canAccessInventory($f['employee']->user, $f['inventory']->id));
        $this->assertTrue($scope->canAccessInventory($f['employee']->user, $amazon->id));
        $this->assertFalse($scope->canAccessInventory($f['employee']->user, $other->id));
    }

    public function test_all_populated_inventory_dimensions_match_together(): void
    {
        $f = $this->fixture();
        $wrongCategory = Product::factory()->create(['brand_id' => $f['brand']->id, 'category_id' => ProductCategory::factory()->create()->id, 'condition' => ProductCondition::New]);
        $wrongCondition = Product::factory()->create(['brand_id' => $f['brand']->id, 'category_id' => $f['product']->category_id, 'condition' => ProductCondition::Renewed]);
        foreach ([$wrongCategory, $wrongCondition] as $product) {
            $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $f['inventory']->warehouse_id]);
            $this->assertFalse(app(ResponsibilityProductScopeService::class)->canAccessInventory($f['employee']->user, $inventory->id));
        }
        $warehouse = ProductInventory::factory()->create(['product_id' => $f['product']->id]);
        $this->assertFalse(app(ResponsibilityProductScopeService::class)->canAccessInventory($f['employee']->user, $warehouse->id));
    }

    public function test_transfer_list_and_direct_access_share_actual_marketplace_and_all_item_checks(): void
    {
        $f = $this->fixture();
        $amazon = Warehouse::factory()->create(['location_type' => InventoryLocationType::MarketplaceFulfilment, 'marketplace_platform_id' => $f['platform']->id]);
        $noon = Warehouse::factory()->create(['location_type' => InventoryLocationType::MarketplaceFulfilment, 'marketplace_platform_id' => MarketplacePlatform::factory()->create()->id]);
        $create = fn ($destination, $products) => app(CreateStockTransfer::class)->handle(new CreateStockTransferData(
            $f['inventory']->warehouse_id, $destination->id, today()->toDateString(), array_map(fn ($p) => new StockTransferItemData($p->id, 1), $products), (string) Str::uuid(),
        ), $f['owner']);
        $allowed = $create($amazon, [$f['product']]);
        $denied = $create($noon, [$f['product']]);
        $mixed = $create($amazon, [$f['product'], Product::factory()->create(['brand_id' => ProductBrand::factory()->create()->id])]);
        $scope = app(StockTransferResponsibilityScopeService::class);
        $this->assertSame([$allowed->id], app(StockTransferReadService::class)->query($f['employee']->user)->pluck('stock_transfers.id')->all());
        $this->assertTrue($scope->canAccessTransfer($f['employee']->user, $allowed));
        $this->assertFalse($scope->canAccessTransfer($f['employee']->user, $denied));
        $this->assertFalse($scope->canAccessTransfer($f['employee']->user, $mixed));
        $this->handover($f);
        $this->assertFalse($scope->canAccessTransfer($f['employee']->user, $allowed));
        $this->assertSame([$allowed->id], app(StockTransferReadService::class)->query($f['successor'])->pluck('stock_transfers.id')->all());
    }

    public function test_stale_requester_and_source_holder_cannot_approve_or_execute_after_handover(): void
    {
        $f = $this->fixture();
        $request = $this->request($f, $f['owner']);
        $line = $request->sourceLines()->where('inventory_allocation_account_id', $f['account']->id)->sole();
        $this->assertTrue(app(StockRequestApprovalService::class)->canDecide($f['employee']->user, $line));
        $this->handover($f);
        $this->assertFalse(app(StockRequestService::class)->canView($f['employee']->user, $request));
        $this->assertFalse(app(StockRequestApprovalService::class)->canDecide($f['employee']->user, $line));
        $this->assertFalse(app(StockRequestApprovalService::class)->canDecide($f['successor'], $line));
        $visible = app(StockRequestService::class)->visibleItems($f['successor'], $request)->sole();
        $this->assertTrue($visible->sourceLines->isEmpty());
        $this->assertSame([], $visible->proposed_sources);
        $this->assertSame(6, $visible->quantity);
    }

    public function test_owner_cannot_execute_stale_request_and_can_close_without_rewriting_history(): void
    {
        $f = $this->fixture();
        // Requester has no own stock to request; retain custody elsewhere for this fixture.
        $ledger = app(InventoryAllocationService::class);
        DB::transaction(fn () => $ledger->transferExact($f['inventory'], $f['account'], $ledger->systemAccount(), 18, $f['owner'], $f['assignment'], 'test_source'));
        $request = $this->request($f);
        $line = $request->sourceLines()->sole();
        app(StockRequestApprovalService::class)->decide($line, StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $f['owner'], 2);
        app(StockRequestExecutionService::class)->approveAndTransfer($request->refresh(), (string) Str::uuid(), $f['owner']);
        $source = $line->fresh()->getRawOriginal();
        $execution = $request->execution()->sole()->getRawOriginal();
        $physical = $f['inventory']->getRawOriginal();
        $this->handover($f);
        // The completed two-unit receipt follows the eligible successor. The
        // old request is still stale, and closing it must not post stock again.
        $this->assertSame(0, (int) $f['account']->balances()->where('product_inventory_id', $f['inventory']->id)->sum('allocated_quantity'));
        $this->assertSame(2, (int) app(EmployeeOwnedInventoryReadService::class)->balances($f['successor'])->where('product_inventory_id', $f['inventory']->id)->sum('allocated_quantity'));
        $this->assertEquals($physical, $f['inventory']->fresh()->getRawOriginal());
        $before = DB::table('inventory_allocation_balances')->get()->map(fn ($r) => (array) $r)->all();
        try {
            app(StockRequestExecutionService::class)->approveAndTransfer($request->refresh(), (string) Str::uuid(), $f['owner'], [$line->id => 1]);
            $this->fail('Stale requester transfer was accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('no longer', $e->getMessage());
        }
        $requests = app(StockRequestService::class);
        $key = (string) Str::uuid();
        $requests->closeOutstanding($request, 'Close stale remaining request', $key, $f['owner']);
        $requests->closeOutstanding($request->refresh(), 'Close stale remaining request', $key, $f['owner']);
        $this->assertTrue($requests->isClosed($request));
        $this->assertSame($source, $line->fresh()->getRawOriginal());
        $this->assertSame($execution, $request->execution()->sole()->getRawOriginal());
        $this->assertSame($before, DB::table('inventory_allocation_balances')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertDatabaseCount('stock_request_execution_lines', 1);
        $this->assertDatabaseHas('activity_logs', ['event' => 'stock_request.outstanding_closed', 'subject_id' => $request->id]);
        $replacement = $this->request($f, $f['successor'], 4);
        $this->assertSame(0, (int) $replacement->sourceLines()->sum('approved_quantity'));
    }

    public function test_read_only_report_flags_ended_custody_and_leaves_all_tables_unchanged(): void
    {
        $f = $this->fixture();
        app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($f['inventory']->id, 2, 'Synthetic held stock', (string) Str::uuid()), $f['employee']->user);
        $pending = $this->request($f, $f['owner'], 3);
        $this->handover($f);
        $tables = ['product_inventories', 'inventory_allocation_balances', 'inventory_allocation_events', 'inventory_reservations', 'stock_movements', 'stock_requests', 'stock_request_source_lines', 'responsibility_assignments', 'activity_logs'];
        $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->map(fn ($r) => (array) $r)->all()])->all();
        $before = $snapshot();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $report = app(ResponsibilityObligationReportService::class)->forOwner($f['owner'], $f['employee']->id);
        $row = $report['employees'][0];
        $this->assertTrue($report['read_only']);
        $this->assertSame([$f['assignment']->id], $row['ended_assignment_ids']);
        $this->assertSame(18, $row['allocations'][0]['allocated']);
        $this->assertSame(2, $row['allocations'][0]['reserved']);
        $this->assertFalse($row['allocations'][0]['current_responsibility']);
        $this->assertFalse($row['reservations'][0]['currently_readable']);
        $this->assertSame([$pending->id], array_column($row['requests'], 'id'));
        $this->assertCount(1, $row['requests'][0]['pending_approval_line_ids']);
        $this->assertSame($before, $snapshot());
        $this->artisan('responsibilities:obligations', ['--actor' => $f['owner']->id, '--employee' => $f['employee']->id])->assertSuccessful();
        $this->assertSame([], $writes);
    }

    public function test_report_is_owner_only_even_with_inventory_management_grant(): void
    {
        $f = $this->fixture();
        app(EmployeePermissionOverrideService::class)->change($f['employee'], InventoryPermission::ManageAllocations->value, EmployeePermissionEffect::Allow, 'Synthetic explicit grant', $f['owner']);
        $this->expectException(HttpException::class);
        app(ResponsibilityObligationReportService::class)->forOwner($f['employee']->user);
    }

    public function test_order_reservations_apply_actual_marketplace_not_neutral_inventory_alone(): void
    {
        $f = $this->fixture();
        $draft = fn ($platform) => app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, $platform, null, today()->toDateString(), $f['employee']->id, 'Synthetic reservation context',
            [new OrderItemData($f['product']->id, 1, '100.00')], (string) Str::uuid(),
        ), $f['owner']);
        $amazon = $draft($f['platform']->id);
        $noon = $draft(MarketplacePlatform::factory()->create()->id);
        $create = fn ($order) => InventoryReservation::factory()->create([
            'product_inventory_id' => $f['inventory']->id, 'order_item_id' => $order->items()->sole()->id,
            'reserved_by_user_id' => $f['employee']->user_id,
        ]);
        $allowed = $create($amazon);
        $denied = $create($noon);
        $this->handover($f);
        $query = app(InventoryReadService::class)->reservations($f['successor']);
        $this->assertSame([$allowed->id], $query->pluck('id')->all());
        $this->assertTrue($f['successor']->can('view', $allowed));
        $this->assertFalse($f['successor']->can('view', $denied));
        $this->assertFalse($f['employee']->user->can('view', $allowed));
    }

    public function test_transfer_hold_is_visible_to_successor_but_cannot_be_manually_released(): void
    {
        $f = $this->fixture();
        app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($f['inventory']->id, 2, 'Synthetic transfer hold fixture', (string) Str::uuid()), $f['employee']->user);
        $reservation = InventoryReservation::query()->sole();
        $destination = Warehouse::factory()->create(['location_type' => InventoryLocationType::MarketplaceFulfilment, 'marketplace_platform_id' => $f['platform']->id]);
        $transfer = app(CreateStockTransfer::class)->handle(new CreateStockTransferData($f['inventory']->warehouse_id, $destination->id,
            today()->toDateString(), [new StockTransferItemData($f['product']->id, 2)], (string) Str::uuid()), $f['owner']);
        StockTransferReservation::query()->create([
            'stock_transfer_id' => $transfer->id, 'stock_transfer_item_id' => $transfer->items()->sole()->id,
            'inventory_reservation_id' => $reservation->id, 'quantity' => 2, 'status' => 'active',
            'idempotency_key' => (string) Str::uuid(), 'created_by_user_id' => $f['employee']->user_id,
        ]);
        $before = $reservation->fresh()->getRawOriginal();
        $this->handover($f);
        $this->assertTrue(app(InventoryReadService::class)->reservations($f['successor'])->whereKey($reservation->id)->exists());
        $this->assertFalse(app(ManualStockReservationService::class)->allowsRelease($f['successor'], $reservation));
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame($before, $reservation->fresh()->getRawOriginal());
        $report = app(ResponsibilityObligationReportService::class)->forOwner($f['owner'], $f['employee']->id);
        $this->assertSame([$transfer->id], array_column($report['employees'][0]['transfers'], 'id'));
        $this->assertCount(1, $report['employees'][0]['transfers'][0]['active_hold_ids']);
    }

    public function test_independent_current_assignment_survives_while_future_grants_do_not_open_access(): void
    {
        $f = $this->fixture();
        $this->grantInventoryResponsibility($f['employee'], $f['inventory'], $f['owner'], MarketplacePlatform::factory()->create()->id);
        $this->handover($f);
        $this->assertTrue(app(ResponsibilityProductScopeService::class)->canAccessInventory($f['employee']->user, $f['inventory']->id));
        $other = $this->responsibilityUser(EmployeeRole::Staff);
        foreach ([InventoryPermission::View, InventoryPermission::ViewLocationBalances] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($other->employee, $permission->value, EmployeePermissionEffect::Allow, 'Synthetic narrow grant fixture', $f['owner']);
        }
        $grant = WarehouseStockVisibilityGrant::query()->create([
            'employee_id' => $other->employee->id, 'warehouse_id' => $f['inventory']->warehouse_id,
            'product_condition' => ProductCondition::New->value, 'status' => 'active', 'effective_at' => now()->addDay(),
            'active_fingerprint' => hash('sha256', (string) Str::uuid()),
            'view_stock' => true, 'view_employee_stock_holders' => true,
            'adjust_warehouse_stock' => false, 'consume_other_employees_stock' => false,
            'assigned_by_user_id' => $f['owner']->id, 'reason' => 'Synthetic read-only grant', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $reads = app(EmployeeOwnedInventoryReadService::class);
        $this->assertFalse($reads->locationVisibleInventoryIds($other)->exists());
        $grant->update(['effective_at' => now()->subMinute()]);
        $this->assertTrue($reads->locationVisibleInventoryIds($other)->whereKey($f['inventory']->id)->exists());
        $this->assertFalse(app(ResponsibilityProductScopeService::class)->canAccessInventory($other, $f['inventory']->id));
        $this->assertFalse(app(WarehouseStockActionScopeService::class)->allows($other, $f['inventory'], WarehouseStockActionScopeService::CONSUME_OTHER_EMPLOYEES_STOCK));
        $this->assertFalse(app(InventoryAllocationService::class)->canConsumeFromAccount($other, $f['account'], $f['inventory']));
    }

    public function test_mobile_reservation_direct_id_uses_current_responsibility_after_handover(): void
    {
        $f = $this->fixture();
        app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($f['inventory']->id, 1, 'Synthetic mobile hold', (string) Str::uuid()), $f['employee']->user);
        $reservation = InventoryReservation::query()->sole();
        $this->handover($f);
        $successor = Request::create('/api/mobile/v1/inventory-reservations/'.$reservation->id);
        $successor->setUserResolver(fn () => $f['successor']);
        $controller = app(InventoryReservationController::class);
        $response = $controller->show($successor, $reservation->id);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($reservation->id, $response->getData(true)['data']['id']);
        $former = Request::create('/api/mobile/v1/inventory-reservations/'.$reservation->id);
        $former->setUserResolver(fn () => $f['employee']->user);
        $this->expectException(ModelNotFoundException::class);
        $controller->show($former, $reservation->id);
    }

    public function test_transfer_creation_retry_does_not_use_creator_as_a_responsibility_bypass(): void
    {
        $f = $this->fixture();
        $former = $f['employee']->user;
        app(EmployeePermissionOverrideService::class)->change($f['employee'], StockTransferPermission::Create->value, EmployeePermissionEffect::Allow, 'Synthetic transfer creation', $f['owner']);
        $destination = Warehouse::factory()->create(['location_type' => InventoryLocationType::MarketplaceFulfilment, 'marketplace_platform_id' => $f['platform']->id]);
        $data = new CreateStockTransferData($f['inventory']->warehouse_id, $destination->id, today()->toDateString(),
            [new StockTransferItemData($f['product']->id, 1)], (string) Str::uuid());
        $action = app(CreateStockTransfer::class);
        $transfer = $action->handle($data, $former);
        $this->assertSame($transfer->id, $action->handle($data, $former)->id);
        $this->handover($f);
        $this->expectException(AuthorizationException::class);
        $action->handle($data, $former);
    }

    public function test_damaged_queue_category_and_condition_successors_see_events_and_legacy_balances(): void
    {
        $f = $this->responsibilityFoundation();
        $event = $this->recordDamagedScopeRows($f['inventory'], $f['owner']);
        $wrong = Product::factory()->create(['brand_id' => $f['brand']->id,
            'category_id' => ProductCategory::factory()->create()->id, 'condition' => ProductCondition::Renewed]);
        $wrongInventory = ProductInventory::factory()->create(['product_id' => $wrong->id, 'warehouse_id' => $f['inventory']->warehouse_id]);
        $wrongEvent = $this->recordDamagedScopeRows($wrongInventory, $f['owner']);
        $service = app(DamagedItemsQueueService::class);

        foreach (['categories' => $f['product']->category_id, 'conditions' => ProductCondition::New->value] as $dimension => $value) {
            $user = $this->responsibilityUser(EmployeeRole::Staff);
            $this->damagedScopeAssignment($user, [$dimension => $value]);
            $this->assertEqualsCanonicalizing([$event->id, -$f['inventory']->id], $service->query($user)->pluck('id')->map(fn ($id) => (int) $id)->all());
            $this->assertSame(3, $service->summary($user, [])['units']);
            $this->assertNull($service->find($user, $wrongEvent->id));
            $this->assertNull($service->find($user, -$wrongInventory->id));
        }
    }

    public function test_damaged_queue_matches_all_populated_dimensions_on_the_same_assignment(): void
    {
        $f = $this->responsibilityFoundation();
        $event = $this->recordDamagedScopeRows($f['inventory'], $f['owner'], $f['platform']->id);
        $otherPlatform = MarketplacePlatform::factory()->create();
        $otherWarehouse = Warehouse::factory()->create();
        $cases = [
            ['brand_id' => ProductBrand::factory()->create()->id],
            ['category_id' => ProductCategory::factory()->create()->id],
            ['condition' => ProductCondition::Renewed],
            ['warehouse_id' => $otherWarehouse->id],
            ['platform_id' => $otherPlatform->id],
        ];
        foreach ($cases as $case) {
            $product = Product::factory()->create([
                'brand_id' => $case['brand_id'] ?? $f['brand']->id,
                'category_id' => $case['category_id'] ?? $f['product']->category_id,
                'condition' => $case['condition'] ?? ProductCondition::New,
            ]);
            $inventory = ProductInventory::factory()->create(['product_id' => $product->id,
                'warehouse_id' => $case['warehouse_id'] ?? $f['inventory']->warehouse_id]);
            $this->recordDamagedScopeRows($inventory, $f['owner'], $case['platform_id'] ?? $f['platform']->id);
        }
        $user = $f['employee']->user;
        $this->damagedScopeAssignment($user, ['brands' => $f['brand']->id,
            'categories' => $f['product']->category_id, 'conditions' => ProductCondition::New->value,
            'warehouses' => $f['inventory']->warehouse_id, 'platforms' => $f['platform']->id]);
        $service = app(DamagedItemsQueueService::class);
        $this->assertSame([$event->id], $service->query($user)->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertNull($service->find($user, -$f['inventory']->id));
        $this->assertSame([$f['inventory']->warehouse_id], array_keys($service->filterOptions($user)['warehouses']));
        $this->assertSame([$f['platform']->id], array_keys($service->filterOptions($user)['platforms']));
    }

    public function test_damaged_queue_rejects_future_ended_and_inactive_assignments(): void
    {
        $f = $this->responsibilityFoundation();
        $this->recordDamagedScopeRows($f['inventory'], $f['owner']);
        foreach ([['effective_at' => now()->addDay()], ['ended_at' => now()], ['status' => 'inactive', 'active_fingerprint' => null, 'ended_at' => now()]] as $state) {
            $user = $this->responsibilityUser(EmployeeRole::Staff);
            $this->damagedScopeAssignment($user, ['brands' => $f['brand']->id], $state);
            $this->assertFalse(app(DamagedItemsQueueService::class)->query($user)->exists());
        }
        $unassigned = $this->responsibilityUser(EmployeeRole::Staff);
        $this->assertFalse(app(DamagedItemsQueueService::class)->query($unassigned)->exists());
        $this->assertCount(2, app(DamagedItemsQueueService::class)->paginate($f['owner'], [])->items());
    }

    public function test_damaged_queue_does_not_combine_dimensions_from_different_assignments(): void
    {
        $f = $this->responsibilityFoundation();
        $this->recordDamagedScopeRows($f['inventory'], $f['owner']);
        $user = $f['employee']->user;
        $this->damagedScopeAssignment($user, ['brands' => $f['brand']->id,
            'categories' => ProductCategory::factory()->create()->id]);
        $this->damagedScopeAssignment($user, ['brands' => ProductBrand::factory()->create()->id,
            'categories' => $f['product']->category_id]);
        $this->assertFalse(app(DamagedItemsQueueService::class)->query($user)->exists());
    }

    public function test_damaged_queue_handover_changes_visibility_without_rewriting_damage_or_stock(): void
    {
        $f = $this->responsibilityFoundation();
        $event = $this->recordDamagedScopeRows($f['inventory'], $f['owner']);
        $assignment = app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f, overrides: [
            'brandId' => null, 'categoryId' => $f['product']->category_id,
        ]), $f['owner']);
        $successor = $this->responsibilityUser(EmployeeRole::Staff);
        $inventoryBefore = $f['inventory']->fresh()->getRawOriginal();
        $eventBefore = $event->fresh()->getRawOriginal();
        $service = app(DamagedItemsQueueService::class);
        $this->assertCount(2, $service->paginate($f['employee']->user, [])->items());
        $this->assertFalse($service->query($successor)->exists());
        app(ResponsibilityAssignmentService::class)->transfer($assignment, new TransferResponsibilityAssignmentData(
            $successor->employee->id, 'Synthetic damaged scope handover', (string) Str::uuid(),
        ), $f['owner']);
        $this->assertFalse($service->query($f['employee']->user)->exists());
        $this->assertCount(2, $service->paginate($successor, [])->items());
        $this->assertSame($inventoryBefore, $f['inventory']->fresh()->getRawOriginal());
        $this->assertSame($eventBefore, $event->fresh()->getRawOriginal());
    }

    public function test_damaged_mobile_list_uses_the_shared_scope_and_still_requires_permission(): void
    {
        $f = $this->responsibilityFoundation();
        $event = $this->recordDamagedScopeRows($f['inventory'], $f['owner']);
        $user = $f['employee']->user;
        $this->damagedScopeAssignment($user, ['categories' => $f['product']->category_id]);
        $request = Request::create('/api/mobile/v1/damaged-inventory');
        $request->setUserResolver(fn () => $user);
        $controller = app(DamagedInventoryController::class);
        try {
            $controller->index($request);
            $this->fail('Product responsibility must not grant the Damaged Inventory module permission.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        app(EmployeePermissionOverrideService::class)->change($user->employee, DamagedStockPermission::View->value,
            EmployeePermissionEffect::Allow, 'Synthetic damaged view permission', $f['owner']);
        $response = $controller->index($request)->getData(true);
        $this->assertEqualsCanonicalizing([$event->id, -$f['inventory']->id], array_column($response['data'], 'id'));
        $this->assertSame(3, $response['summary']['units']);
    }

    private function damagedScopeAssignment(User $user, array $dimensions, array $state = []): ResponsibilityAssignment
    {
        $assignment = ResponsibilityAssignment::factory()->create(array_merge([
            'employee_id' => $user->employee->id, 'effective_at' => now()->subMinute(),
        ], $state));
        foreach (['brands' => 'product_brand_id', 'categories' => 'product_category_id',
            'conditions' => 'product_condition', 'products' => 'product_id',
            'warehouses' => 'warehouse_id', 'platforms' => 'marketplace_platform_id'] as $dimension => $column) {
            if (array_key_exists($dimension, $dimensions)) {
                DB::table('responsibility_assignment_'.$dimension)->insert([
                    'assignment_id' => $assignment->id, $column => $dimensions[$dimension],
                ]);
            }
        }

        return $assignment;
    }

    private function recordDamagedScopeRows(ProductInventory $inventory, User $owner, ?int $platformId = null): DamagedStockEvent
    {
        $inventory->forceFill(['damaged_quantity' => 3])->save();

        return DamagedStockEvent::query()->create([
            'reference' => 'DMG-SCOPE-'.$inventory->id, 'product_inventory_id' => $inventory->id,
            'product_id' => $inventory->product_id, 'warehouse_id' => $inventory->warehouse_id,
            'marketplace_platform_id' => $platformId, 'quantity' => 1,
            'source' => DamagedStockSource::WarehouseDamage, 'status' => DamagedStockStatus::Damaged,
            'reason' => 'Synthetic damaged scope regression', 'occurred_at' => now(),
            'reported_by_user_id' => $owner->id, 'idempotency_key' => (string) Str::uuid(),
        ]);
    }
}
