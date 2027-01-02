<?php

namespace Tests\Feature\Returns;

use App\Actions\Orders\SaveAsShippedOrder;
use App\Actions\Returns\CreateCustomerReturn;
use App\Actions\Returns\InspectCustomerReturnItem;
use App\Actions\Returns\ReceiveCustomerReturn;
use App\Actions\StockTransfers\CreateStockTransfer;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Returns\CreateCustomerReturnData;
use App\DTOs\Returns\CreateMarketplaceReturnRemovalData;
use App\DTOs\Returns\InspectCustomerReturnItemData;
use App\DTOs\Returns\MarketplaceRemovalItemData;
use App\DTOs\StockTransfers\CreateStockTransferData;
use App\DTOs\StockTransfers\StockTransferItemData;
use App\Enums\CustomerReturnPermission;
use App\Enums\CustomerReturnStatus;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryLocationType;
use App\Enums\MarketplaceRemovalSourceStockType;
use App\Enums\MarketplaceReturnHandlingMode;
use App\Enums\MarketplaceReturnPermission;
use App\Enums\MarketplaceReturnRemovalStatus;
use App\Enums\StockMovementType;
use App\Exceptions\CustomerReturnException;
use App\Exceptions\InventoryInvariantException;
use App\Filament\Pages\ReturnsQcWorkspace;
use App\Filament\Resources\CustomerReturns\CustomerReturnResource;
use App\Filament\Resources\CustomerReturns\Pages\CreateCustomerReturn as CreateCustomerReturnPage;
use App\Filament\Resources\CustomerReturns\Pages\ViewCustomerReturn as ViewCustomerReturnPage;
use App\Filament\Resources\CustomerReturns\Schemas\CustomerReturnForm;
use App\Filament\Resources\MarketplaceReturnRemovals\MarketplaceReturnRemovalResource;
use App\Filament\Resources\MarketplaceReturnRemovals\Pages\CreateMarketplaceReturnRemoval as CreateMarketplaceReturnRemovalPage;
use App\Filament\Resources\MarketplaceReturnRemovals\Pages\ListMarketplaceReturnRemovals;
use App\Filament\Resources\MarketplaceReturnRemovals\Pages\ViewMarketplaceReturnRemoval;
use App\Filament\Resources\QcInspections\QcInspectionResource;
use App\Livewire\OperationalResourceTable;
use App\Livewire\Workspaces\Records\EmbeddedCreateQcInspection;
use App\Livewire\Workspaces\Records\EmbeddedViewCustomerReturn;
use App\Livewire\Workspaces\Records\EmbeddedViewMarketplaceReturnRemoval;
use App\Models\ActivityLog;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnInspection;
use App\Models\DamagedStockEvent;
use App\Models\Employee;
use App\Models\EmployeePermissionOverride;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationEvent;
use App\Models\MarketplacePlatform;
use App\Models\MarketplaceReturnRemoval;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\ResponsibilityAssignmentPlatform;
use App\Models\ResponsibilityAssignmentProduct;
use App\Models\SafetClaim;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActivityLogger;
use App\Services\Authorization\MarketplaceReturnAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\InventoryBalanceService;
use App\Services\Inventory\InventoryLocationOverviewService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\ReferenceSequenceService;
use App\Services\Returns\CustomerReturnEvidenceService;
use App\Services\Returns\CustomerReturnReadService;
use App\Services\Returns\CustomerReturnService;
use App\Services\Returns\CustomerReturnUnifiedWorkflowService;
use App\Services\Returns\MarketplaceReturnService;
use App\Services\Returns\QcPendingQueueService;
use App\Services\Returns\RefundWorkspace;
use App\Services\Returns\ReturnRefundService;
use App\Services\StockTransfers\StockTransferAdvancedService;
use App\Services\UserTimezoneResolver;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

class MarketplaceReturnWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_wrong_item_evidence_blocks_marketplace_removal_qc_inventory_posting(): void
    {
        Storage::fake('local');
        [$owner, $product, , $company, , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id, null,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 1, 'return_reason' => 'other']],
            (string) Str::uuid(),
        ), $owner);
        $service = app(MarketplaceReturnService::class);
        $item = $return->items->sole();
        $service->disposition($item, 0, 1, (string) Str::uuid(), $owner);
        $removal = $service->requestRemoval($item, 1, $company->id, (string) Str::uuid(), $owner);
        $service->dispatch($removal, (string) Str::uuid(), $owner);
        $service->receive($removal->refresh(), (string) Str::uuid(), $owner);
        $technician = User::factory()->create();
        Employee::factory()->for($technician)->role(EmployeeRole::Technician)->create(['email' => $technician->email]);
        $photo = app(CustomerReturnEvidenceService::class)->record($item->refresh(), $technician, [
            'request_id' => (string) Str::uuid(), 'upload_id' => (string) Str::uuid(),
            'problem_type' => 'wrong_item', 'actual_product_name' => 'Unrelated laptop',
        ], UploadedFile::fake()->image('wrong-item.jpg'));
        $movieHeader = pack('N', 24).'ftypisom'.pack('N', 0).'isommp42';
        $mvhd = pack('N', 28).'mvhd'.pack('N', 0).pack('N', 0).pack('N', 0).pack('N', 1000).pack('N', 7000);
        $movie = $movieHeader.pack('N', strlen($mvhd) + 8).'moov'.$mvhd;
        $video = UploadedFile::fake()->createWithContent('wrong-item.mp4', $movie);
        $video->mimeTypeToReport = 'video/mp4';
        $recording = app(CustomerReturnEvidenceService::class)->record($item->refresh(), $technician, [
            'request_id' => (string) Str::uuid(), 'upload_id' => (string) Str::uuid(),
            'problem_type' => 'wrong_item', 'actual_product_name' => 'Unrelated laptop',
            'duration_seconds' => 7,
        ], $video);
        $this->assertSame('photo', $photo->media_type);
        $this->assertSame('video', $recording->media_type);
        $this->assertSame($movie, Storage::disk('local')->get($recording->original_path));
        $movements = StockMovement::query()->count();
        $this->expectException(CustomerReturnException::class);
        try {
            $service->inspectRemovalItem($removal->items()->firstOrFail(), new InspectCustomerReturnItemData(1, 0, (string) Str::uuid()), $owner);
        } finally {
            $this->assertSame($movements, StockMovement::query()->count());
            $this->assertSame(1, ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $company->id)->sole()->qc_pending_quantity);
        }
    }

    public function test_mixed_marketplace_disposition_removal_company_receipt_and_existing_qc_preserve_value(): void
    {
        [$owner, $product, $marketplace, $company, $marketplaceInventory, $order] = $this->marketplaceOrder();
        $marketplace->marketplacePlatform->forceFill(['customer_return_claims_enabled' => true, 'claim_program_name' => 'Safe-T'])->save();
        $cogs = $order->fulfillment->items->sole()->cogs_total;
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id,
            null,
            [[
                'order_fulfillment_item_id' => $order->fulfillment->items->sole()->id,
                'quantity' => 3,
                'return_reason' => 'damaged_by_customer',
            ]],
            (string) Str::uuid(),
        ), $owner);
        $this->assertNull($return->receiving_warehouse_id);
        $this->assertSame($marketplace->id, $return->fulfillment_warehouse_id);

        $service = app(MarketplaceReturnService::class);
        $service->disposition($return->items->sole(), 2, 1, (string) Str::uuid(), $owner);
        $this->assertDatabaseCount('safet_claims', 0);

        $marketplaceInventory->refresh();
        $this->assertSame(4, $marketplaceInventory->available_quantity);
        $this->assertSame(4, (int) $marketplaceInventory->allocationBalances()->sum('allocated_quantity'));
        $this->assertSame(1, $marketplaceInventory->marketplace_non_sellable_quantity);
        $this->assertSame('100.0000', $marketplaceInventory->marketplace_non_sellable_value);
        $this->assertSame('100.0000', $marketplaceInventory->average_cost);
        $this->assertDatabaseMissing('product_inventories', ['product_id' => $product->id, 'warehouse_id' => $company->id]);
        $this->assertSame($cogs, $order->fulfillment->items->sole()->fresh()->cogs_total);

        $beforeOwned = app(InventoryLocationOverviewService::class)->forUser($owner)->sole()['total_owned'];
        $removal = $service->requestRemoval($return->items->sole(), 1, $company->id, (string) Str::uuid(), $owner);
        $this->assertSame(MarketplaceReturnRemovalStatus::Requested, $removal->status);
        $this->assertSame(1, $marketplaceInventory->fresh()->marketplace_non_sellable_quantity);

        $service->dispatch($removal, (string) Str::uuid(), $owner);
        $this->assertSame(0, $marketplaceInventory->fresh()->marketplace_non_sellable_quantity);
        $overview = app(InventoryLocationOverviewService::class)->forUser($owner)->sole();
        $this->assertSame(1, $overview['return_in_transit']);
        $this->assertSame($beforeOwned, $overview['total_owned']);

        $service->receive($removal->refresh(), (string) Str::uuid(), $owner);
        $destination = ProductInventory::query()->whereBelongsTo($product)->whereBelongsTo($company)->sole();
        $this->assertSame(1, $destination->qc_pending_quantity);
        $this->assertSame('100.0000', $destination->qc_pending_value);
        $this->assertSame(0, $destination->available_quantity);
        $this->assertNull($destination->average_cost);
        $this->assertSame(1, app(QcPendingQueueService::class)->summary($owner, [])['units']);

        app(InspectCustomerReturnItem::class)->handle(
            $return->items->sole(),
            new InspectCustomerReturnItemData(0, 1, (string) Str::uuid()),
            $owner,
        );

        $destination->refresh();
        $this->assertSame(0, $destination->qc_pending_quantity);
        $this->assertSame(1, $destination->damaged_quantity);
        $this->assertSame('100.0000', $destination->average_cost);
        $this->assertSame(CustomerReturnStatus::Completed, $return->fresh()->status);
        $claim = SafetClaim::query()->sole();
        $this->assertSame($return->id, $claim->customer_return_id);
        $this->assertSame($marketplace->marketplace_platform_id, $claim->marketplace_platform_id);
        $damage = DamagedStockEvent::query()->sole();
        $this->assertSame($return->id, $damage->customer_return_id);
        $this->assertSame($marketplace->marketplace_platform_id, $damage->marketplace_platform_id);
        $this->assertSame($destination->id, $damage->product_inventory_id);
        $this->assertSame($cogs, $order->fulfillment->items->sole()->fresh()->cogs_total);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => StockMovementType::MarketplaceReturnSellable->value]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => StockMovementType::MarketplaceReturnNonSellable->value]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => StockMovementType::MarketplaceReturnRemovalDispatch->value]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => StockMovementType::MarketplaceReturnCompanyReceipt->value]);
    }

    public function test_partial_removal_dispatch_receive_qc_and_idempotent_retries_reconcile_exact_quantities(): void
    {
        [$owner, $product, $marketplace, $company, $source] = $this->marketplaceOrder();
        $source->forceFill(['available_quantity' => 10, 'reserved_quantity' => 0])->save();
        $service = app(MarketplaceReturnService::class);
        $removal = $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 6)],
            (string) Str::uuid(),
        ), $owner);
        $item = $removal->items()->sole();

        $firstDispatchKey = (string) Str::uuid();
        $service->dispatch($removal, $firstDispatchKey, $owner, [$item->id => 4], 'SHIP-001');
        $this->assertSame(4, $item->fresh()->dispatched_quantity);
        $this->assertSame(6, $source->fresh()->available_quantity);
        $this->assertSame(4, (int) $service->availableRemovalQuantity($marketplace->id, $product->id, MarketplaceRemovalSourceStockType::Sellable));
        $this->assertDatabaseHas('marketplace_return_removal_quantity_events', ['event_type' => 'dispatch', 'quantity' => 4, 'external_reference' => 'SHIP-001']);

        $secondDispatchKey = (string) Str::uuid();
        $service->dispatch($removal->refresh(), $secondDispatchKey, $owner, [$item->id => 2], 'SHIP-002');
        $this->assertSame(6, $item->fresh()->dispatched_quantity);
        $this->assertSame(MarketplaceReturnRemovalStatus::Dispatched, $removal->fresh()->status);

        $receiveKey = (string) Str::uuid();
        $service->receive($removal->refresh(), $receiveKey, $owner, [$item->id => 2]);
        $destination = ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $company->id)->sole();
        $this->assertSame(2, $destination->qc_pending_quantity);
        $this->assertSame(2, $service->pendingRemovalQcQuantity($item->fresh()));
        $this->assertSame(2, app(QcPendingQueueService::class)->summary($owner, [])['units']);

        $movementCount = StockMovement::query()->count();
        $service->receive($removal->refresh(), $receiveKey, $owner, [$item->id => 2]);
        $this->assertSame($movementCount, StockMovement::query()->count());
        $service->receive($removal->refresh(), (string) Str::uuid(), $owner, [$item->id => 4]);
        $this->assertSame(MarketplaceReturnRemovalStatus::Received, $removal->fresh()->status);
        $this->assertSame(6, $destination->fresh()->qc_pending_quantity);

        $service->inspectRemovalItem($item->fresh(), new InspectCustomerReturnItemData(2, 0, (string) Str::uuid()), $owner);
        $this->assertSame(4, $service->pendingRemovalQcQuantity($item->fresh()));
        $this->assertSame(2, (int) $destination->allocationBalances()->sum('allocated_quantity'));
        $this->assertDatabaseHas('inventory_allocation_balances', [
            'product_inventory_id' => $destination->id,
            'account_id' => app(InventoryAllocationService::class)->systemAccount()->id,
            'allocated_quantity' => 2,
        ]);
        $this->assertSame(2, (int) InventoryAllocationEvent::query()->where('event_type', 'marketplace_return_restore')->sum('quantity'));
        $this->assertSame(4, app(QcPendingQueueService::class)->summary($owner, [])['units']);
        $this->assertSame(6, (int) DB::table('marketplace_return_removal_quantity_events')->where('event_type', 'dispatch')->sum('quantity'));
        $this->assertSame(6, (int) DB::table('marketplace_return_removal_quantity_events')->where('event_type', 'receive')->sum('quantity'));
        $this->assertSame(2, InventoryAllocationEvent::query()->where('event_type', 'marketplace_sellable_removal_dispatch')->count());
    }

    public function test_cancelling_undispatched_quantity_releases_only_the_logical_hold(): void
    {
        [$owner, $product, $marketplace, $company, $source] = $this->marketplaceOrder();
        $source->forceFill(['available_quantity' => 10, 'reserved_quantity' => 0])->save();
        $service = app(MarketplaceReturnService::class);
        $removal = $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 6)],
            (string) Str::uuid(),
        ), $owner);
        $item = $removal->items()->sole();
        $movementsBefore = StockMovement::query()->count();
        $service->cancelOutstanding($removal, (string) Str::uuid(), $owner, 'Marketplace order reduced', [$item->id => 2]);

        $this->assertSame(0, $item->fresh()->dispatched_quantity);
        $this->assertSame(2, (int) $item->quantityEvents()->where('event_type', 'cancel')->sum('quantity'));
        $this->assertSame(6, $service->availableRemovalQuantity($marketplace->id, $product->id, MarketplaceRemovalSourceStockType::Sellable));
        $this->assertSame($movementsBefore, StockMovement::query()->count());
        $this->assertSame(MarketplaceReturnRemovalStatus::Requested, $removal->fresh()->status);

        $dispatchKey = (string) Str::uuid();
        $service->dispatch($removal->refresh(), $dispatchKey, $owner, [$item->id => 2]);
        try {
            $service->dispatch($removal->refresh(), (string) Str::uuid(), $owner, [$item->id => 3]);
            $this->fail('Dispatch beyond the remaining two units was accepted.');
        } catch (CustomerReturnException) {
            $this->assertSame(2, $item->fresh()->dispatched_quantity);
        }
        $service->receive($removal->refresh(), (string) Str::uuid(), $owner, [$item->id => 1]);
        try {
            $service->receive($removal->refresh(), (string) Str::uuid(), $owner, [$item->id => 2]);
            $this->fail('Receiving beyond the one in-transit unit was accepted.');
        } catch (CustomerReturnException) {
            $this->assertSame(1, $item->fresh()->received_quantity);
        }
    }

    public function test_returns_workspace_opens_scoped_partial_dispatch_popup_and_keeps_active_tab(): void
    {
        [$owner, $product, $marketplace, $company, $source] = $this->marketplaceOrder();
        $source->forceFill(['available_quantity' => 10, 'reserved_quantity' => 0])->save();
        $removal = app(MarketplaceReturnService::class)->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 6)],
            (string) Str::uuid(),
        ), $owner);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $workspace = Livewire::test(ReturnsQcWorkspace::class)
            ->call('openReturnQuickView', 'removal', $removal->id)
            ->assertActionMounted('quickViewReturn')
            ->call('mountRemovalAction', 'dispatch')
            ->assertActionMounted('processRemovalDispatch')
            ->assertFormFieldExists('quantities');

        $workspace->setActionData([
            'quantities' => [['item_id' => $removal->items()->sole()->id, 'quantity' => 4]],
            'external_reference' => 'SHIP-WORKSPACE-001',
            'idempotency_key' => (string) Str::uuid(),
        ])->callMountedAction();

        $this->assertSame(4, $removal->items()->sole()->fresh()->dispatched_quantity);
        $this->assertDatabaseHas('marketplace_return_removal_quantity_events', ['external_reference' => 'SHIP-WORKSPACE-001', 'quantity' => 4]);
        $this->assertSame('overview', $workspace->get('activeModule'));
        $freshRemoval = $removal->fresh()->load('displayItems');
        $historyHtml = view('filament.pages.partials.returns-quick-view', [
            'record' => $freshRemoval,
            'isCustomer' => false,
            'removalSummary' => app(MarketplaceReturnService::class)->quantitySummary($freshRemoval),
            'canDispatch' => true,
            'canReceive' => false,
            'canCancel' => true,
            'canInspect' => false,
            'actionLabel' => 'Open full record',
            'fullUrl' => '/admin/marketplace-return-removals/'.$removal->id,
        ])->render();
        $this->assertStringContainsString('Quantity movement history', $historyHtml);
        $this->assertStringContainsString('SHIP-WORKSPACE-001', $historyHtml);
    }

    public function test_marketplace_stage_ceilings_prevent_double_disposition_and_over_removal(): void
    {
        [$owner, , , $company, $inventory, $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id,
            null,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 2, 'return_reason' => 'other']],
            (string) Str::uuid(),
        ), $owner);
        $service = app(MarketplaceReturnService::class);
        $service->disposition($return->items->sole(), 1, 1, (string) Str::uuid(), $owner);
        $available = $inventory->fresh()->available_quantity;

        try {
            $service->disposition($return->items->sole(), 1, 0, (string) Str::uuid(), $owner);
            $this->fail('Over-disposition was not rejected.');
        } catch (CustomerReturnException) {
            $this->assertSame($available, $inventory->fresh()->available_quantity);
        }

        $service->requestRemoval($return->items->sole(), 1, $company->id, (string) Str::uuid(), $owner);
        $this->expectException(CustomerReturnException::class);
        $service->requestRemoval($return->items->sole(), 1, $company->id, (string) Str::uuid(), $owner);
    }

    public function test_marketplace_return_create_form_shows_original_location_and_hides_company_destination(): void
    {
        [$owner, , $marketplace, , , $order] = $this->marketplaceOrder();

        Livewire::actingAs($owner)
            ->test(CreateCustomerReturnPage::class)
            ->fillForm(['order_id' => $order->id])
            ->assertSchemaComponentHidden('receiving_warehouse_id')
            ->assertSee("Sales platform: {$order->platform->name}")
            ->assertSee("Original fulfillment warehouse: {$marketplace->name}");
    }

    public function test_staff_override_still_requires_matching_active_product_and_platform_responsibility(): void
    {
        [$owner, $product, , $company, , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id,
            null,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 1, 'return_reason' => 'other']],
            (string) Str::uuid(),
        ), $owner);
        app(MarketplaceReturnService::class)->disposition($return->items->sole(), 0, 1, (string) Str::uuid(), $owner);

        $staff = User::factory()->create();
        $employee = Employee::factory()->for($staff)->role(EmployeeRole::Staff)->create(['email' => $staff->email]);
        EmployeePermissionOverride::query()->create([
            'employee_id' => $employee->id,
            'permission_key' => MarketplaceReturnPermission::RequestRemoval->value,
            'effect' => EmployeePermissionEffect::Allow,
            'granted_by_user_id' => $owner->id,
            'reason' => 'Marketplace Returns test',
        ]);
        $staff->refresh()->load('employee');
        $authorization = app(MarketplaceReturnAuthorization::class);
        $this->assertFalse($authorization->allowsReturnItem($staff, MarketplaceReturnPermission::RequestRemoval, $return->items->sole()));

        $assignment = ResponsibilityAssignment::factory()->create([
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $owner->id,
        ]);
        ResponsibilityAssignmentProduct::query()->create(['assignment_id' => $assignment->id, 'product_id' => $product->id]);
        ResponsibilityAssignmentPlatform::query()->create(['assignment_id' => $assignment->id, 'marketplace_platform_id' => $order->marketplace_platform_id]);

        $this->assertTrue($authorization->allowsReturnItem($staff, MarketplaceReturnPermission::RequestRemoval, $return->items->sole()));
        $assignment->forceFill(['status' => 'inactive', 'ended_at' => now(), 'active_fingerprint' => null])->save();
        $this->assertFalse($authorization->allowsReturnItem($staff, MarketplaceReturnPermission::RequestRemoval, $return->items->sole()));
    }

    public function test_bulk_removal_supports_linked_non_sellable_and_general_sellable_without_consuming_reserved(): void
    {
        [$owner, $product, $marketplace, $company, $inventory, $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id,
            null,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 1, 'return_reason' => 'other']],
            (string) Str::uuid(),
        ), $owner);
        $service = app(MarketplaceReturnService::class);
        $service->disposition($return->items->sole(), 0, 1, (string) Str::uuid(), $owner);
        $generalProduct = Product::factory()->create(['cost_price' => '9999.0000']);
        $generalInventory = ProductInventory::factory()->create([
            'product_id' => $generalProduct->id,
            'warehouse_id' => $marketplace->id,
            'available_quantity' => 5,
            'reserved_quantity' => 2,
            'average_cost' => '200.0000',
        ]);
        $beforeOwned = app(InventoryLocationOverviewService::class)->summaryForUser($owner)['total_company_stock'];
        $removal = $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $order->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [
                new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::NonSellable, 1, $return->items->sole()->id),
                new MarketplaceRemovalItemData($generalProduct->id, MarketplaceRemovalSourceStockType::Sellable, 2),
            ],
            (string) Str::uuid(),
        ), $owner);

        $this->assertCount(2, $removal->items);
        $this->assertNull($removal->items->firstWhere('product_id', $generalProduct->id)->customer_return_item_id);
        $service->dispatch($removal, (string) Str::uuid(), $owner);
        $this->assertSame(0, $inventory->fresh()->marketplace_non_sellable_quantity);
        $generalInventory->refresh();
        $this->assertSame(3, $generalInventory->available_quantity);
        $this->assertSame(2, $generalInventory->reserved_quantity);
        $this->assertSame('200.0000', $generalInventory->average_cost);
        $this->assertSame(3, app(InventoryLocationOverviewService::class)->summaryForUser($owner)['return_in_transit']);
        $this->assertSame($beforeOwned, app(InventoryLocationOverviewService::class)->summaryForUser($owner)['total_company_stock']);

        $service->receive($removal->refresh(), (string) Str::uuid(), $owner);
        $this->assertSame(3, app(QcPendingQueueService::class)->summary($owner, [])['units']);
        $generalLine = $removal->items()->where('product_id', $generalProduct->id)->sole();
        $this->assertSame('400.0000', $generalLine->carried_value);
        $service->inspectRemovalItem($generalLine, new InspectCustomerReturnItemData(2, 0, (string) Str::uuid()), $owner);
        $generalDestination = ProductInventory::query()->where('product_id', $generalProduct->id)->where('warehouse_id', $company->id)->sole();
        $this->assertSame(2, $generalDestination->available_quantity);
        $this->assertSame(0, $generalDestination->qc_pending_quantity);
        $this->assertSame('200.0000', $generalDestination->average_cost);

        $this->expectException(CustomerReturnException::class);
        $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $order->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [new MarketplaceRemovalItemData($generalProduct->id, MarketplaceRemovalSourceStockType::Sellable, 2)],
            (string) Str::uuid(),
        ), $owner);
    }

    public function test_marketplace_removal_reference_is_reserved_before_the_business_transaction(): void
    {
        [$owner, $product, $marketplace, $company] = $this->marketplaceOrder();
        $probe = new class extends ReferenceSequenceService
        {
            public int $transactionLevel = -1;

            public function nextMarketplaceReturnRemovalReference(?int $year = null): string
            {
                $this->transactionLevel = DB::transactionLevel();

                return 'MRV-2026-999999';
            }
        };
        $this->app->instance(ReferenceSequenceService::class, $probe);
        $ambientTestTransactionLevel = DB::transactionLevel();

        $removal = app(MarketplaceReturnService::class)->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 1)],
            (string) Str::uuid(),
        ), $owner);

        $this->assertSame($ambientTestTransactionLevel, $probe->transactionLevel);
        $this->assertSame('MRV-2026-999999', $removal->reference);
        $this->assertCount(1, $removal->items);
    }

    public function test_marketplace_removal_list_renders_each_record_with_its_view_url(): void
    {
        [$owner, $product, $marketplace, $company] = $this->marketplaceOrder();
        $removal = app(MarketplaceReturnService::class)->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 1)],
            (string) Str::uuid(),
        ), $owner);

        Livewire::actingAs($owner)
            ->test(ListMarketplaceReturnRemovals::class)
            ->assertSuccessful()
            ->assertSee($removal->reference)
            ->assertSee(MarketplaceReturnRemovalResource::getUrl('view', ['record' => $removal]), escape: false);
    }

    public function test_sellable_removal_dispatch_consumes_source_allocation_atomically_with_physical_stock(): void
    {
        [$owner, , $marketplace, $company] = $this->marketplaceOrder();
        $product = Product::factory()->create(['cost_price' => '200.0000']);
        $inventory = ProductInventory::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $marketplace->id,
            'available_quantity' => 5,
            'reserved_quantity' => 0,
            'average_cost' => '200.0000',
        ]);
        $service = app(MarketplaceReturnService::class);
        $removal = $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 5)],
            (string) Str::uuid(),
        ), $owner);
        $line = $removal->items()->sole();
        $key = (string) Str::uuid();

        $service->dispatch($removal, $key, $owner);

        $this->assertSame(0, (int) $inventory->refresh()->available_quantity);
        $this->assertSame(0, (int) InventoryAllocationBalance::query()
            ->where('product_inventory_id', $inventory->id)->sum('allocated_quantity'));
        $this->assertSame(5, (int) InventoryAllocationEvent::query()
            ->where('product_inventory_id', $inventory->id)
            ->where('event_type', 'marketplace_sellable_removal_dispatch')
            ->where('source_type', 'marketplace_return_removal_item')
            ->where('source_id', $line->id)->sum('quantity'));
        $this->assertDatabaseHas('stock_movements', [
            'source_type' => 'marketplace_return_removal_item',
            'source_id' => $line->id,
            'available_delta' => -5,
            'movement_type' => StockMovementType::MarketplaceReturnRemovalDispatch->value,
        ]);

        $eventCount = InventoryAllocationEvent::query()->count();
        $service->dispatch($removal->fresh(), $key, $owner);
        $this->assertSame($eventCount, InventoryAllocationEvent::query()->count());
    }

    public function test_sellable_removal_after_transfer_receipt_allows_later_transfer_receipt_without_overallocation(): void
    {
        $owner = User::factory()->create();
        Employee::factory()->for($owner)->role(EmployeeRole::Owner)->create(['email' => $owner->email]);
        $owner->refresh();
        $source = Warehouse::query()->where('code', 'MAIN')->sole();
        $platform = MarketplacePlatform::factory()->create([
            'return_handling_mode' => MarketplaceReturnHandlingMode::HoldNonSellableAtMarketplace,
            'default_return_receiving_warehouse_id' => $source->id,
        ]);
        $destination = Warehouse::factory()->create([
            'location_type' => InventoryLocationType::MarketplaceFulfilment,
            'marketplace_platform_id' => $platform->id,
            'fulfillment_tag' => 'FBA',
        ]);
        $product = Product::factory()->create(['cost_price' => '100.0000']);
        ProductInventory::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $source->id,
            'available_quantity' => 10,
            'reserved_quantity' => 0,
            'average_cost' => '100.0000',
        ]);

        $transferService = app(StockTransferAdvancedService::class);
        $create = fn () => app(CreateStockTransfer::class)->handle(new CreateStockTransferData(
            $source->id, $destination->id, today()->toDateString(),
            [new StockTransferItemData($product->id, 5)],
            (string) Str::uuid(),
        ), $owner);

        $first = $create();
        $firstItem = $first->items()->sole();
        $transferService->ship($first, [$firstItem->id => 5], (string) Str::uuid(), $owner);
        $transferService->receive($first, [$firstItem->id => 5], (string) Str::uuid(), $owner);

        $destinationInventory = ProductInventory::query()->where('product_id', $product->id)
            ->where('warehouse_id', $destination->id)->sole();
        $allocated = fn (): int => (int) InventoryAllocationBalance::query()
            ->where('product_inventory_id', $destinationInventory->id)->sum('allocated_quantity');
        $this->assertSame(5, (int) $destinationInventory->refresh()->available_quantity);
        $this->assertSame(5, $allocated());

        $marketplace = app(MarketplaceReturnService::class);
        $removal = $marketplace->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $platform->id, $destination->id, $source->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 5)],
            (string) Str::uuid(),
        ), $owner);
        $marketplace->dispatch($removal, (string) Str::uuid(), $owner);
        $this->assertSame(0, (int) $destinationInventory->refresh()->available_quantity);
        $this->assertSame(0, $allocated());

        $second = $create();
        $secondItem = $second->items()->sole();
        $transferService->ship($second, [$secondItem->id => 5], (string) Str::uuid(), $owner);
        $transferService->receive($second, [$secondItem->id => 3], (string) Str::uuid(), $owner);
        $this->assertSame(3, (int) $destinationInventory->refresh()->available_quantity);
        $this->assertSame(3, $allocated());
        $transferService->receive($second, [$secondItem->id => 2], (string) Str::uuid(), $owner);
        $this->assertSame(5, (int) $destinationInventory->refresh()->available_quantity);
        $this->assertSame(5, $allocated());
        $this->assertSame(5, (int) $secondItem->refresh()->received_quantity);
    }

    public function test_sellable_removal_refuses_pre_existing_overallocation_without_any_new_movements(): void
    {
        [$owner, , $marketplace, $company] = $this->marketplaceOrder();
        $product = Product::factory()->create(['cost_price' => '200.0000']);
        $inventory = ProductInventory::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $marketplace->id,
            'available_quantity' => 5,
            'reserved_quantity' => 0,
            'average_cost' => '200.0000',
        ]);
        app(InventoryAllocationService::class)->ensureShadowCoverage($inventory, $owner);
        InventoryAllocationBalance::query()->where('product_inventory_id', $inventory->id)->firstOrFail()->increment('allocated_quantity', 1);

        $service = app(MarketplaceReturnService::class);
        $removal = $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 5)],
            (string) Str::uuid(),
        ), $owner);
        $movements = StockMovement::query()->count();
        $events = InventoryAllocationEvent::query()->count();

        $this->expectException(InventoryInvariantException::class);
        try {
            $service->dispatch($removal, (string) Str::uuid(), $owner);
        } finally {
            $this->assertSame(MarketplaceReturnRemovalStatus::Requested, $removal->refresh()->status);
            $this->assertSame(5, (int) $inventory->refresh()->available_quantity);
            $this->assertSame(6, (int) InventoryAllocationBalance::query()
                ->where('product_inventory_id', $inventory->id)->sum('allocated_quantity'));
            $this->assertSame($movements, StockMovement::query()->count());
            $this->assertSame($events, InventoryAllocationEvent::query()->count());
        }
    }

    public function test_bulk_dispatch_reserves_one_movement_reference_per_line_before_transaction(): void
    {
        [$owner, $product, $marketplace, $company] = $this->marketplaceOrder();
        $secondProduct = Product::factory()->create(['cost_price' => '200.0000']);
        ProductInventory::factory()->create([
            'product_id' => $secondProduct->id,
            'warehouse_id' => $marketplace->id,
            'available_quantity' => 2,
            'reserved_quantity' => 1,
            'average_cost' => '200.0000',
        ]);
        $removal = app(MarketplaceReturnService::class)->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [
                new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 1),
                new MarketplaceRemovalItemData($secondProduct->id, MarketplaceRemovalSourceStockType::Sellable, 1),
            ],
            (string) Str::uuid(),
        ), $owner);
        $probe = new class extends ReferenceSequenceService
        {
            /** @var array<int, int> */
            public array $transactionLevels = [];

            public function nextStockMovementReference(): string
            {
                $this->transactionLevels[] = DB::transactionLevel();

                return 'SM-'.str_pad((string) (900000 + count($this->transactionLevels)), 6, '0', STR_PAD_LEFT);
            }
        };
        $this->app->instance(ReferenceSequenceService::class, $probe);
        $ambientTestTransactionLevel = DB::transactionLevel();

        $dispatched = app(MarketplaceReturnService::class)->dispatch($removal, (string) Str::uuid(), $owner);

        $this->assertSame([$ambientTestTransactionLevel, $ambientTestTransactionLevel], $probe->transactionLevels);
        $this->assertSame(MarketplaceReturnRemovalStatus::Dispatched, $dispatched->status);
        $this->assertSame(2, $dispatched->items()->whereColumn('dispatched_quantity', 'quantity')->count());
        $this->assertSame(
            ['SM-900001', 'SM-900002'],
            DB::table('stock_movements')->where('source_type', 'marketplace_return_removal_item')->whereIn('source_id', $removal->items()->pluck('id'))->orderBy('reference')->pluck('reference')->all(),
        );
    }

    public function test_failed_bulk_dispatch_rolls_back_every_line_and_preserves_reserved_stock(): void
    {
        [$owner, $product, $marketplace, $company, $firstInventory] = $this->marketplaceOrder();
        $secondProduct = Product::factory()->create(['cost_price' => '200.0000']);
        $secondInventory = ProductInventory::factory()->create([
            'product_id' => $secondProduct->id,
            'warehouse_id' => $marketplace->id,
            'available_quantity' => 3,
            'reserved_quantity' => 1,
            'average_cost' => '200.0000',
        ]);
        $service = app(MarketplaceReturnService::class);
        $removal = $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [
                new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 1),
                new MarketplaceRemovalItemData($secondProduct->id, MarketplaceRemovalSourceStockType::Sellable, 2),
            ],
            (string) Str::uuid(),
        ), $owner);
        $firstInventory->refresh();
        $firstBefore = $firstInventory->only(['available_quantity', 'reserved_quantity', 'average_cost']);
        $secondInventory->forceFill(['available_quantity' => 1, 'reserved_quantity' => 1])->save();
        $secondBefore = $secondInventory->fresh()->only(['available_quantity', 'reserved_quantity', 'average_cost']);
        $movementCount = DB::table('stock_movements')->count();

        try {
            $service->dispatch($removal, (string) Str::uuid(), $owner);
            $this->fail('Dispatch should fail when one bulk line no longer has sufficient Sellable inventory.');
        } catch (CustomerReturnException $exception) {
            $this->assertSame('Sellable inventory is insufficient for Marketplace Removal dispatch.', $exception->getMessage());
        }

        $this->assertSame(MarketplaceReturnRemovalStatus::Requested, $removal->fresh()->status);
        $this->assertSame([0, 0], $removal->items()->orderBy('id')->pluck('dispatched_quantity')->all());
        $this->assertSame($firstBefore, $firstInventory->fresh()->only(['available_quantity', 'reserved_quantity', 'average_cost']));
        $this->assertSame($secondBefore, $secondInventory->fresh()->only(['available_quantity', 'reserved_quantity', 'average_cost']));
        $this->assertSame($movementCount, DB::table('stock_movements')->count());
    }

    public function test_receive_reserves_references_before_transaction_and_posts_exact_qc_pending_value_once(): void
    {
        [$owner, $product, $marketplace, $company] = $this->marketplaceOrder();
        $service = app(MarketplaceReturnService::class);
        $removal = $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 2)],
            (string) Str::uuid(),
        ), $owner);
        $removal = $service->dispatch($removal, (string) Str::uuid(), $owner);
        $probe = new class extends ReferenceSequenceService
        {
            /** @var array<int, int> */
            public array $transactionLevels = [];

            public function nextStockMovementReference(): string
            {
                $this->transactionLevels[] = DB::transactionLevel();

                return 'SM-910001';
            }
        };
        $this->app->instance(ReferenceSequenceService::class, $probe);
        $ambientTestTransactionLevel = DB::transactionLevel();
        $service = app(MarketplaceReturnService::class);
        $receiveKey = (string) Str::uuid();
        $movementCount = DB::table('stock_movements')->count();
        $bucketCount = DB::table('stock_movement_bucket_changes')->count();

        $received = $service->receive($removal, $receiveKey, $owner);

        $this->assertSame([$ambientTestTransactionLevel], $probe->transactionLevels);
        $this->assertSame(MarketplaceReturnRemovalStatus::Received, $received->status);
        $line = $received->items()->sole();
        $this->assertSame(2, $line->received_quantity);
        $destination = ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $company->id)->sole();
        $this->assertSame(0, $destination->available_quantity);
        $this->assertSame(0, $destination->reserved_quantity);
        $this->assertSame(0, $destination->damaged_quantity);
        $this->assertNull($destination->average_cost);
        $this->assertSame(2, $destination->qc_pending_quantity);
        $this->assertSame('200.0000', $destination->qc_pending_value);
        $this->assertSame($movementCount + 1, DB::table('stock_movements')->count());
        $this->assertSame($bucketCount + 1, DB::table('stock_movement_bucket_changes')->count());
        $this->assertDatabaseHas('stock_movements', [
            'reference' => 'SM-910001',
            'movement_type' => StockMovementType::MarketplaceReturnCompanyReceipt->value,
            'source_type' => 'marketplace_return_removal_item',
            'source_id' => $line->id,
        ]);
        $this->assertSame(2, app(QcPendingQueueService::class)->summary($owner, [])['units']);

        $retried = $service->receive($removal, $receiveKey, $owner);
        $this->assertSame($received->id, $retried->id);
        $this->assertSame([$ambientTestTransactionLevel], $probe->transactionLevels);
        $this->assertSame($movementCount + 1, DB::table('stock_movements')->count());
        $this->assertSame($bucketCount + 1, DB::table('stock_movement_bucket_changes')->count());
        $this->assertSame(2, $destination->fresh()->qc_pending_quantity);
    }

    public function test_marketplace_removal_qc_eligibility_tracks_partial_and_completed_inspections(): void
    {
        [$owner, , $marketplace, $company] = $this->marketplaceOrder();
        $product = Product::factory()->create();
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $marketplace->id,
            'available_quantity' => 4, 'reserved_quantity' => 0, 'average_cost' => '100.0000']);
        $ledger = app(InventoryAllocationService::class);
        $ledger->ensureShadowCoverage($inventory, $owner);
        $holder = $ledger->employeeAccount(Employee::factory()->role(EmployeeRole::Staff)->create()->id);
        $ledger->reconcile($inventory, $holder, 4, $owner, 'Original marketplace stock');
        $service = app(MarketplaceReturnService::class);
        $removal = $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplacePlatform->id,
            $marketplace->id,
            $company->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 4)],
            (string) Str::uuid(),
        ), $owner);
        $removal = $service->dispatch($removal, (string) Str::uuid(), $owner);
        $removal = $service->receive($removal, (string) Str::uuid(), $owner);
        $line = $removal->items()->sole();
        $queue = app(QcPendingQueueService::class);

        $this->assertSame(4, $line->quantity);
        $this->assertSame(4, $line->dispatched_quantity);
        $this->assertSame(4, $line->received_quantity);
        $this->assertSame(4, $service->pendingRemovalQcQuantity($line));
        $this->assertSame(4, (int) $queue->paginate($owner, [])->items()[0]['pending_quantity']);

        $service->inspectRemovalItem($line, new InspectCustomerReturnItemData(2, 0, (string) Str::uuid()), $owner);
        $this->assertSame(2, $service->pendingRemovalQcQuantity($line->fresh()));
        $this->assertDatabaseHas('inventory_allocation_balances', [
            'product_inventory_id' => $line->fresh()->destination_product_inventory_id,
            'account_id' => $holder->id, 'allocated_quantity' => 2,
        ]);
        $this->assertSame(2, (int) $queue->paginate($owner, [])->items()[0]['pending_quantity']);

        $service->inspectRemovalItem($line, new InspectCustomerReturnItemData(0, 2, (string) Str::uuid()), $owner);
        $this->assertSame(0, $service->pendingRemovalQcQuantity($line->fresh()));
        $this->assertSame([], $queue->paginate($owner, [])->items());

        $movementCount = StockMovement::query()->count();
        try {
            $service->inspectRemovalItem($line->fresh(), new InspectCustomerReturnItemData(1, 0, (string) Str::uuid()), $owner);
            $this->fail('QC of a fully inspected removal line was accepted.');
        } catch (CustomerReturnException $exception) {
            $this->assertStringContainsString('remaining QC Pending', $exception->getMessage());
        }
        $this->assertSame($movementCount, StockMovement::query()->count());
    }

    public function test_linked_return_qc_is_not_offered_again_from_the_removal_or_workspace(): void
    {
        [$owner, , , $company, , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id, null, [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id,
                'quantity' => 1, 'return_reason' => 'other']], (string) Str::uuid(),
        ), $owner);
        $service = app(MarketplaceReturnService::class);
        $service->disposition($return->items->sole(), 0, 1, (string) Str::uuid(), $owner);
        $removal = $service->requestRemoval($return->items->sole(), 1, $company->id, (string) Str::uuid(), $owner);
        $service->dispatch($removal, (string) Str::uuid(), $owner);
        $service->receive($removal->refresh(), (string) Str::uuid(), $owner);
        app(InspectCustomerReturnItem::class)->handle($return->items->sole(),
            new InspectCustomerReturnItemData(1, 0, (string) Str::uuid()), $owner);
        $displayItem = $removal->displayItems()->sole();
        $this->assertSame($return->items->sole()->id, $displayItem->customer_return_item_id);
        $this->assertSame(0, $service->pendingRemovalQcQuantity($displayItem));
        $this->assertSame([], app(QcPendingQueueService::class)->paginate($owner, [])->items());
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        foreach ([ViewMarketplaceReturnRemoval::class, EmbeddedViewMarketplaceReturnRemoval::class] as $page) {
            Livewire::test($page, ['record' => $removal->id])->assertActionHidden('inspect');
        }
    }

    public function test_removal_qc_popup_searches_remaining_items_and_rejects_stale_submission_without_stock_changes(): void
    {
        [$owner, , $marketplace, $company] = $this->marketplaceOrder();
        $service = app(MarketplaceReturnService::class);
        $product = Product::factory()->create(['name' => 'Synthetic remaining QC laptop', 'model' => 'QC Model']);
        $completed = Product::factory()->create(['name' => 'Synthetic fully inspected laptop']);
        foreach ([$product, $completed] as $catalog) {
            ProductInventory::factory()->create(['product_id' => $catalog->id, 'warehouse_id' => $marketplace->id,
                'available_quantity' => 4, 'reserved_quantity' => 0, 'average_cost' => '100.0000']);
        }
        $removal = $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id, $marketplace->id, $company->id,
            [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 4),
                new MarketplaceRemovalItemData($completed->id, MarketplaceRemovalSourceStockType::Sellable, 1)],
            (string) Str::uuid(),
        ), $owner);
        $service->dispatch($removal, (string) Str::uuid(), $owner);
        $service->receive($removal->refresh(), (string) Str::uuid(), $owner);
        $line = $removal->items()->where('product_id', $product->id)->sole();
        $service->inspectRemovalItem($line, new InspectCustomerReturnItemData(2, 0, (string) Str::uuid()), $owner);
        $service->inspectRemovalItem($removal->items()->where('product_id', $completed->id)->sole(),
            new InspectCustomerReturnItemData(1, 0, (string) Str::uuid()), $owner);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $stalePages = [];
        foreach ([ViewMarketplaceReturnRemoval::class,
            EmbeddedViewMarketplaceReturnRemoval::class] as $page) {
            $stalePages[] = Livewire::test($page, ['record' => $removal->id])
                ->assertSee('Requested')->assertSee('Dispatched')->assertSee('Received')->assertSee('In Transit')
                ->assertSee('Pending Dispatch')->assertSee('QC Completed')->assertSee('Pending QC')
                ->mountAction('inspect')->assertFormFieldExists('item_id', function (Select $field) use ($line, $product): bool {
                    $options = $field->getOptions();

                    return $field->isSearchable() && count($options) === 1
                        && str_contains($options[$line->id], $product->sku)
                        && str_contains($options[$line->id], 'Pending QC: 2');
                })->setActionData(['item_id' => $line->id, 'sellable_quantity' => 2, 'damaged_quantity' => 0]);
        }
        // Another authorized operator completes QC after both forms were opened.
        $service->inspectRemovalItem($line, new InspectCustomerReturnItemData(2, 0, (string) Str::uuid()), $owner);
        $before = ProductInventory::query()->orderBy('id')->get()->toArray();
        $movements = StockMovement::query()->count();
        $inspections = CustomerReturnInspection::query()->count();
        foreach ($stalePages as $page) {
            $page->callMountedAction();
        }
        $this->assertSame($before, ProductInventory::query()->orderBy('id')->get()->toArray());
        $this->assertSame($movements, StockMovement::query()->count());
        $this->assertSame($inspections, CustomerReturnInspection::query()->count());
        $this->assertSame([], app(QcPendingQueueService::class)->paginate($owner, [])->items());
    }

    public function test_all_marketplace_removal_state_actions_reserve_sequence_values_before_their_transactions(): void
    {
        [$owner, $product, $marketplace, $company, , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id,
            null,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 1, 'return_reason' => 'other']],
            (string) Str::uuid(),
        ), $owner);
        $probe = new class extends ReferenceSequenceService
        {
            /** @var array<int, int> */
            public array $transactionLevels = [];

            private int $movement = 920000;

            public function nextMarketplaceReturnRemovalReference(?int $year = null): string
            {
                $this->transactionLevels[] = DB::transactionLevel();

                return 'MRV-2026-920001';
            }

            public function nextStockMovementReference(): string
            {
                $this->transactionLevels[] = DB::transactionLevel();

                return 'SM-'.str_pad((string) ++$this->movement, 6, '0', STR_PAD_LEFT);
            }
        };
        $this->app->instance(ReferenceSequenceService::class, $probe);
        $ambientTestTransactionLevel = DB::transactionLevel();
        $service = app(MarketplaceReturnService::class);

        $service->disposition($return->items->sole(), 0, 1, (string) Str::uuid(), $owner);
        $removal = $service->requestRemoval($return->items->sole(), 1, $company->id, (string) Str::uuid(), $owner);
        $removal = $service->dispatch($removal, (string) Str::uuid(), $owner);
        $removal = $service->receive($removal, (string) Str::uuid(), $owner);
        $service->inspectRemovalItem(
            $removal->items()->sole(),
            new InspectCustomerReturnItemData(1, 0, (string) Str::uuid()),
            $owner,
        );

        $this->assertCount(5, $probe->transactionLevels);
        $this->assertSame(
            array_fill(0, 5, $ambientTestTransactionLevel),
            $probe->transactionLevels,
        );
        $this->assertSame(CustomerReturnStatus::Completed, $return->fresh()->status);
    }

    public function test_failed_bulk_receive_rolls_back_destination_inventory_movements_and_all_received_quantities(): void
    {
        [$owner, $product, $marketplace, $company] = $this->marketplaceOrder();
        $secondProduct = Product::factory()->create(['cost_price' => '200.0000']);
        ProductInventory::factory()->create([
            'product_id' => $secondProduct->id,
            'warehouse_id' => $marketplace->id,
            'available_quantity' => 2,
            'average_cost' => '200.0000',
        ]);
        $service = app(MarketplaceReturnService::class);
        $removal = $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
            $marketplace->marketplace_platform_id,
            $marketplace->id,
            $company->id,
            [
                new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 1),
                new MarketplaceRemovalItemData($secondProduct->id, MarketplaceRemovalSourceStockType::Sellable, 1),
            ],
            (string) Str::uuid(),
        ), $owner);
        $removal = $service->dispatch($removal, (string) Str::uuid(), $owner);
        $failingBalances = new class extends InventoryBalanceService
        {
            private int $calls = 0;

            public function lockOrCreate(int $productId, int $warehouseId): ProductInventory
            {
                if (++$this->calls === 2) {
                    throw new CustomerReturnException('Simulated second-line receipt failure.');
                }

                return parent::lockOrCreate($productId, $warehouseId);
            }
        };
        $this->app->instance(InventoryBalanceService::class, $failingBalances);
        $movementCount = DB::table('stock_movements')->count();
        $bucketCount = DB::table('stock_movement_bucket_changes')->count();

        try {
            app(MarketplaceReturnService::class)->receive($removal, (string) Str::uuid(), $owner);
            $this->fail('The simulated second-line receipt failure was not propagated.');
        } catch (CustomerReturnException $exception) {
            $this->assertSame('Simulated second-line receipt failure.', $exception->getMessage());
        }

        $this->assertSame(MarketplaceReturnRemovalStatus::Dispatched, $removal->fresh()->status);
        $this->assertSame([0, 0], $removal->items()->orderBy('id')->pluck('received_quantity')->all());
        $this->assertDatabaseMissing('product_inventories', ['product_id' => $product->id, 'warehouse_id' => $company->id]);
        $this->assertDatabaseMissing('product_inventories', ['product_id' => $secondProduct->id, 'warehouse_id' => $company->id]);
        $this->assertSame($movementCount, DB::table('stock_movements')->count());
        $this->assertSame($bucketCount, DB::table('stock_movement_bucket_changes')->count());
    }

    public function test_zero_or_insufficient_sellable_availability_blocks_creation_without_business_side_effects(): void
    {
        [$owner, $product, $marketplace, $company, $inventory] = $this->marketplaceOrder();
        $service = app(MarketplaceReturnService::class);
        $inventory->refresh();
        $inventory->forceFill(['reserved_quantity' => $inventory->available_quantity])->save();

        $this->assertSame(0, $service->availableRemovalQuantity(
            $marketplace->id,
            $product->id,
            MarketplaceRemovalSourceStockType::Sellable,
        ));

        $before = [
            'removals' => MarketplaceReturnRemoval::query()->count(),
            'items' => DB::table('marketplace_return_removal_items')->count(),
            'movements' => DB::table('stock_movements')->count(),
            'inventory' => $inventory->only(['available_quantity', 'reserved_quantity', 'damaged_quantity', 'average_cost']),
        ];

        try {
            $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
                $marketplace->marketplace_platform_id,
                $marketplace->id,
                $company->id,
                [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 1)],
                (string) Str::uuid(),
            ), $owner);
            $this->fail('Zero removable stock was not rejected.');
        } catch (CustomerReturnException $exception) {
            $this->assertSame('Only 0 units are available for removal.', $exception->getMessage());
        }

        $this->assertSame($before['removals'], MarketplaceReturnRemoval::query()->count());
        $this->assertSame($before['items'], DB::table('marketplace_return_removal_items')->count());
        $this->assertSame($before['movements'], DB::table('stock_movements')->count());
        $this->assertSame($before['inventory'], $inventory->fresh()->only(['available_quantity', 'reserved_quantity', 'damaged_quantity', 'average_cost']));

        $inventory->forceFill(['reserved_quantity' => max(0, $inventory->available_quantity - 1)])->save();
        $this->assertSame(1, $service->availableRemovalQuantity(
            $marketplace->id,
            $product->id,
            MarketplaceRemovalSourceStockType::Sellable,
        ));

        try {
            $service->requestBulkRemoval(new CreateMarketplaceReturnRemovalData(
                $marketplace->marketplace_platform_id,
                $marketplace->id,
                $company->id,
                [new MarketplaceRemovalItemData($product->id, MarketplaceRemovalSourceStockType::Sellable, 2)],
                (string) Str::uuid(),
            ), $owner);
            $this->fail('Over-removal was not rejected.');
        } catch (CustomerReturnException $exception) {
            $this->assertSame('Only 1 units are available for removal.', $exception->getMessage());
        }

        $this->assertSame($before['removals'], MarketplaceReturnRemoval::query()->count());
        $this->assertSame($before['items'], DB::table('marketplace_return_removal_items')->count());
        $this->assertSame($before['movements'], DB::table('stock_movements')->count());
    }

    public function test_create_form_reacts_to_zero_sellable_availability_and_blocks_the_quantity_field(): void
    {
        [$owner, $product, $marketplace, $company, $inventory] = $this->marketplaceOrder();
        $inventory->refresh();
        $inventory->forceFill(['reserved_quantity' => $inventory->available_quantity])->save();

        Livewire::actingAs($owner)
            ->test(CreateMarketplaceReturnRemovalPage::class)
            ->fillForm([
                'marketplace_platform_id' => $marketplace->marketplace_platform_id,
                'source_warehouse_id' => $marketplace->id,
                'destination_warehouse_id' => $company->id,
                'items' => [[
                    'product_id' => $product->id,
                    'source_stock_type' => MarketplaceRemovalSourceStockType::Sellable->value,
                ]],
            ])
            ->assertSee("No removable Marketplace Sellable stock is available at {$marketplace->name}.")
            ->assertFormFieldDisabled('items.0.quantity');
    }

    public function test_disposition_uuid_keys_fit_unique_columns_and_retries_preserve_all_posted_records(): void
    {
        [$owner, , , , , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id, null, [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id,
                'quantity' => 3, 'return_reason' => 'other']], (string) Str::uuid(),
        ), $owner);
        $key = (string) Str::uuid();
        $service = app(MarketplaceReturnService::class);
        $service->disposition($return->items->sole(), 2, 1, $key, $owner);
        $keys = DB::table('customer_return_marketplace_dispositions')->pluck('posting_key')->all();
        $this->assertCount(2, array_unique($keys));
        foreach ($keys as $stored) {
            $this->assertSame(36, strlen($stored));
            $this->assertTrue(Uuid::isValid($stored));
        }
        $before = $this->dispositionSnapshot();
        $service->disposition($return->items->sole(), 2, 1, $key, $owner);
        $service->disposition($return->items->sole(), 2, 1, strtoupper($key), $owner);
        $this->assertSame($before, $this->dispositionSnapshot());
        try {
            $service->disposition($return->items->sole(), 1, 1, $key, $owner);
            $this->fail('Changed quantities reused the same disposition key.');
        } catch (CustomerReturnException $exception) {
            $this->assertStringContainsString('different items or quantities', $exception->getMessage());
        }
        $this->assertSame($before, $this->dispositionSnapshot());
    }

    public function test_disposition_recognizes_immutable_legacy_suffixed_keys_including_non_sellable_alias(): void
    {
        foreach (['sellable', 'non_sellable', 'non-sellable'] as $suffix) {
            [$owner, , , , , $order] = $this->marketplaceOrder();
            $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
                $order->id, null, [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id,
                    'quantity' => 1, 'return_reason' => 'other']], (string) Str::uuid(),
            ), $owner);
            $key = Str::random(20);
            $sellable = $suffix === 'sellable' ? 1 : 0;
            $service = app(MarketplaceReturnService::class);
            $service->disposition($return->items->sole(), $sellable, 1 - $sellable, $key, $owner);
            // Synthetic fixture representing an already-issued legacy row.
            DB::table('customer_return_marketplace_dispositions')->where('customer_return_item_id', $return->items->sole()->id)
                ->update(['posting_key' => $key.'-'.$suffix]);
            $before = $this->dispositionSnapshot();
            $service->disposition($return->items->sole(), $sellable, 1 - $sellable, $key, $owner);
            $this->assertSame($before, $this->dispositionSnapshot());
            $this->assertDatabaseHas('customer_return_marketplace_dispositions', ['posting_key' => $key.'-'.$suffix]);
        }
    }

    public function test_disposition_rechecks_idempotency_after_preflight_and_rejects_cross_item_reuse(): void
    {
        [$owner, , , , , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id, null, [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id,
                'quantity' => 2, 'return_reason' => 'other']], (string) Str::uuid(),
        ), $owner);
        $item = $return->items->sole();
        $key = (string) Str::uuid();
        $original = app(MarketplaceReturnService::class);
        $probe = new class extends ReferenceSequenceService
        {
            public ?\Closure $interleave = null;

            public function nextStockMovementReference(?int $year = null): string
            {
                $callback = $this->interleave;
                $this->interleave = null;
                if ($callback) {
                    $callback();
                }

                return parent::nextStockMovementReference($year);
            }
        };
        $probe->interleave = fn () => $original->disposition($item, 1, 1, $key, $owner);
        $this->app->instance(ReferenceSequenceService::class, $probe);
        app(MarketplaceReturnService::class)->disposition($item, 1, 1, $key, $owner);
        $this->assertDatabaseCount('customer_return_marketplace_dispositions', 2);
        $before = $this->dispositionSnapshot();
        $other = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id, null, [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id,
                'quantity' => 1, 'return_reason' => 'other']], (string) Str::uuid(),
        ), $owner);
        try {
            app(MarketplaceReturnService::class)->disposition($other->items->sole(), 1, 1, $key, $owner);
            $this->fail('Another return item reused a disposition key.');
        } catch (CustomerReturnException $exception) {
            $this->assertStringContainsString('different items or quantities', $exception->getMessage());
        }
        // Creation of another return adds its own audit entry, but no posting.
        $after = $this->dispositionSnapshot();
        unset($before['activity'], $after['activity']);
        $this->assertSame($before, $after);
    }

    public function test_disposition_mixed_result_failure_rolls_back_keys_stock_movements_and_audit(): void
    {
        [$owner, , , , , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id, null, [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id,
                'quantity' => 3, 'return_reason' => 'other']], (string) Str::uuid(),
        ), $owner);
        $before = $this->dispositionSnapshot();
        $logger = new class extends ActivityLogger
        {
            public function log(string $event, ?User $actor = null, ?Model $subject = null, array $properties = [], ?string $description = null): ActivityLog
            {
                if ($event === 'customer_return.marketplace_non_sellable') {
                    throw new \RuntimeException('Synthetic second-result posting failure');
                }

                return parent::log($event, $actor, $subject, $properties, $description);
            }
        };
        $this->app->instance(ActivityLogger::class, $logger);
        try {
            app(MarketplaceReturnService::class)->disposition($return->items->sole(), 2, 1, (string) Str::uuid(), $owner);
            $this->fail('Synthetic failure did not propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic second-result posting failure', $exception->getMessage());
        }
        $this->assertSame($before, $this->dispositionSnapshot());
    }

    private function dispositionSnapshot(): array
    {
        $snapshot = [];
        foreach (['product_inventories', 'inventory_allocation_balances', 'inventory_allocation_events',
            'customer_return_marketplace_dispositions', 'stock_movements', 'stock_movement_bucket_changes', 'activity_logs'] as $table) {
            $snapshot[$table === 'activity_logs' ? 'activity' : $table] = DB::table($table)->orderBy('id')->get()
                ->map(fn ($row): array => (array) $row)->all();
        }

        return $snapshot;
    }

    public function test_removal_diagnostic_selects_are_schema_compatible_and_do_not_modify_inventory(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Read-only diagnostic write rejection is verified only against MySQL.');
        }

        $sql = file_get_contents(base_path('scripts/diagnostics/marketplace-removal-reconciliation.sql'));
        $script = file_get_contents(base_path('scripts/diagnostics/Read-TpzUatMarketplaceRemoval.ps1'));
        $this->assertStringContainsString(trim($sql), $script);
        $this->assertStringContainsString('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY', $script);
        $this->assertStringContainsString('HISTORICAL_QUANTITY_6=NOT_ESTABLISHED', $script);
        $before = ProductInventory::query()->orderBy('id')->get()->toArray();
        $count = StockMovement::query()->count();
        $queries = explode(';', preg_replace('/^--.*$/m', '', $sql));
        $executed = 0;
        // Separate disposable connection: do not interfere with this test's
        // rollback transaction, and verify MySQL itself rejects even a no-op write.
        $pdo = (new MySqlConnector)->connect(DB::connection()->getConfig());
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            foreach ($queries as $query) {
                $query = trim($query);
                if ($query === '' || in_array(strtoupper($query), ['SET TRANSACTION READ ONLY', 'START TRANSACTION', 'COMMIT'], true)) {
                    continue;
                }
                $this->assertMatchesRegularExpression('/^SELECT\\b/i', $query);
                $pdo->query($query)->fetchAll();
                $executed++;
            }
            try {
                $pdo->exec('UPDATE products SET name = name WHERE 1 = 0');
                $this->fail('Read-only diagnostic connection accepted a write.');
            } catch (\PDOException $exception) {
                $this->assertSame(1792, $exception->errorInfo[1]);
            }
        } finally {
            $pdo->exec('ROLLBACK');
        }
        $this->assertGreaterThanOrEqual(10, $executed);
        $this->assertSame($before, ProductInventory::query()->orderBy('id')->get()->toArray());
        $this->assertSame($count, StockMovement::query()->count());
    }

    public function test_direct_company_marketplace_return_form_and_mixed_qc_preserve_stock_and_retries(): void
    {
        [$owner, $product, , $company, $fbaInventory, $order] = $this->marketplaceOrder(employeeAllocated: true);
        $order->platform->forceFill(['return_handling_mode' => MarketplaceReturnHandlingMode::ReturnDirectlyToCompany])->save();
        Livewire::actingAs($owner)->test(CreateCustomerReturnPage::class)
            ->fillForm(['order_id' => $order->id])
            ->assertSchemaComponentVisible('receiving_warehouse_id')
            ->assertSchemaComponentVisible('physical_received');
        $input = $this->directReturnInput($order, $company);
        $input['items'][0] += ['qc_outcome' => 'mixed', 'sellable_quantity' => 1, 'damaged_quantity' => 1, 'problem_type' => 'damaged'];
        $input['items'][0]['quantity'] = 2;
        $key = (string) Str::uuid();
        $service = app(CustomerReturnUnifiedWorkflowService::class);
        $return = $service->submit($input, $owner, true, $key);
        $movements = StockMovement::query()->count();
        $this->assertSame($return->id, $service->submit($input, $owner, true, $key)->id);
        $this->assertSame($movements, StockMovement::query()->count());
        $this->assertSame(CustomerReturnStatus::Completed, $return->fresh()->status);
        $this->assertSame(2, $fbaInventory->fresh()->available_quantity);
        $companyInventory = ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $company->id)->sole();
        $this->assertSame(1, $companyInventory->available_quantity);
        $this->assertSame(1, $companyInventory->damaged_quantity);
        $this->assertSame(0, $companyInventory->qc_pending_quantity);
        $this->assertSame('100.0000', $companyInventory->average_cost);
        $holder = app(InventoryAllocationService::class)->employeeAccount($owner->employee->id);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $companyInventory->id, 'account_id' => $holder->id, 'allocated_quantity' => 1, 'reserved_quantity' => 0]);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $fbaInventory->id, 'account_id' => $holder->id, 'allocated_quantity' => 2, 'reserved_quantity' => 0]);
        $this->assertDatabaseCount('customer_return_inspections', 2);
        $this->assertDatabaseCount('customer_return_marketplace_dispositions', 0);
        $this->assertDatabaseCount('marketplace_return_removals', 0);
        $input['items'][0]['quantity'] = 2;
        try {
            $service->submit($input, $owner, true, (string) Str::uuid());
            $this->fail('Cumulative returns cannot exceed the fulfilled quantity.');
        } catch (CustomerReturnException) {
            $this->assertSame($movements, StockMovement::query()->count());
        }
    }

    public function test_direct_company_marketplace_wrong_item_is_quarantined_without_restocking_expected_sku(): void
    {
        [$owner, $product, , $company, $fbaInventory, $order] = $this->marketplaceOrder();
        $order->platform->forceFill(['return_handling_mode' => MarketplaceReturnHandlingMode::ReturnDirectlyToCompany])->save();
        $input = $this->directReturnInput($order, $company);
        $input['items'][0] += ['qc_outcome' => 'quarantine', 'problem_type' => 'wrong_item', 'actual_custody_quantity' => 1, 'actual_product_name' => 'Unrelated returned product'];
        $return = app(CustomerReturnUnifiedWorkflowService::class)->submit($input, $owner, true, (string) Str::uuid());
        $this->assertSame(CustomerReturnStatus::QcPending, $return->status);
        $this->assertNotNull($return->items->sole()->quarantine);
        $this->assertSame(2, $fbaInventory->fresh()->available_quantity);
        $this->assertSame(0, ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $company->id)->sum('available_quantity'));
        $this->assertDatabaseCount('customer_return_inspections', 0);
        Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertActionVisible('reviewIdentityException')
            ->assertDontSee('Received at company, pending QC:')
            ->assertDontSee('Marketplace identity hold')
            ->callAction('reviewIdentityException', ['item_id' => $return->items->sole()->id,
                'disposition' => 'retain_in_quarantine', 'actual_custody_quantity' => 1,
                'review_notes' => 'Owner verified the unrelated returned item remains separately held.'])
            ->assertHasNoActionErrors();
        Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertSee('Identity review completed')->assertDontSee('Marketplace identity hold')
            ->assertDontSee('Received at company, pending QC:');
        $this->assertSame(CustomerReturnStatus::Completed, $return->fresh()->status);
        $this->assertSame(0, ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $company->id)->sum('available_quantity'));
        $this->assertDatabaseCount('customer_return_inspections', 0);
    }

    public function test_marketplace_hold_modes_still_reject_company_receipt_and_direct_mode_rejects_invalid_destination(): void
    {
        [$owner, , $marketplace, $company, $inventory, $order] = $this->marketplaceOrder();
        $service = app(CustomerReturnUnifiedWorkflowService::class);
        $input = $this->directReturnInput($order, $company);
        $input['items'][0]['qc_outcome'] = 'pass';
        foreach ([MarketplaceReturnHandlingMode::HoldNonSellableAtMarketplace, MarketplaceReturnHandlingMode::AutoReturnNonSellableToCompany, null] as $mode) {
            $order->platform->forceFill(['return_handling_mode' => $mode])->save();
            try {
                $service->submit($input, $owner, true, (string) Str::uuid());
                $this->fail('A forged receipt must not bypass marketplace custody.');
            } catch (CustomerReturnException) {
                $this->assertDatabaseCount('customer_returns', 0);
                $this->assertSame(2, $inventory->fresh()->available_quantity);
            }
        }
        $order->platform->forceFill(['return_handling_mode' => MarketplaceReturnHandlingMode::ReturnDirectlyToCompany])->save();
        foreach ([$marketplace, Warehouse::factory()->create(['location_type' => InventoryLocationType::Transit]), Warehouse::factory()->create(['status' => false])] as $destination) {
            $input['receiving_warehouse_id'] = $destination->id;
            try {
                $service->submit($input, $owner, true, (string) Str::uuid());
                $this->fail('Direct returns require an active company warehouse.');
            } catch (CustomerReturnException) {
                $this->assertDatabaseCount('customer_returns', 0);
            }
        }
    }

    public function test_direct_company_receipt_and_marketplace_disposition_cannot_double_credit_the_same_return(): void
    {
        [$owner, , , $company, $inventory, $order] = $this->marketplaceOrder();
        $order->platform->forceFill(['return_handling_mode' => MarketplaceReturnHandlingMode::ReturnDirectlyToCompany])->save();
        $input = $this->directReturnInput($order, $company);
        $input['physical_received'] = false;
        $draft = app(CustomerReturnUnifiedWorkflowService::class)->submit($input, $owner, false, (string) Str::uuid());
        $before = StockMovement::query()->count();
        try {
            app(MarketplaceReturnService::class)->disposition($draft->items->sole(), 1, 0, (string) Str::uuid(), $owner);
            $this->fail('A company receipt must not also credit the marketplace.');
        } catch (CustomerReturnException) {
            $this->assertSame($before, StockMovement::query()->count());
            $this->assertSame(2, $inventory->fresh()->available_quantity);
        }
        // A historical disposition must also prevent later company receipt,
        // even if configuration or a stored receiving destination changed.
        DB::table('customer_return_marketplace_dispositions')->insert([
            'customer_return_item_id' => $draft->items->sole()->id, 'result' => 'sellable', 'quantity' => 1,
            'recorded_by_user_id' => $owner->id, 'disposed_at' => now(), 'posting_key' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            app(CustomerReturnService::class)->receive($draft, $owner);
            $this->fail('An already disposed unit must not be received a second time.');
        } catch (CustomerReturnException) {
            $this->assertSame($before, StockMovement::query()->count());
            $this->assertSame(CustomerReturnStatus::Draft, $draft->fresh()->status);
        }
    }

    public function test_qc_display_combines_partial_removal_inspections_without_counting_marketplace_restock_as_qc(): void
    {
        [$owner, , , $company, , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData($order->id, null,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 3, 'return_reason' => 'other']], (string) Str::uuid()), $owner);
        $item = $return->items->sole();
        $market = app(MarketplaceReturnService::class);
        $reader = app(CustomerReturnReadService::class);
        $this->assertSame('Pending marketplace receipt / disposition', $reader->itemQcSummary($item->fresh())['status']);
        $market->disposition($item, 1, 2, (string) Str::uuid(), $owner);
        $held = $reader->itemQcSummary($item->fresh());
        $this->assertSame(['Marketplace-held non-sellable', 2, 0], [$held['status'], $held['marketplace_held'], $held['pending_qc']]);
        Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertSee('Non-sellable held at marketplace: 2.')
            ->assertDontSee('Received at company, pending QC:');
        $removal = $market->requestRemoval($item, 2, $company->id, (string) Str::uuid(), $owner);
        $line = $removal->items->sole();
        $requested = $reader->itemQcSummary($item->fresh());
        $this->assertSame(['Removal pending dispatch', 2], [$requested['status'], $requested['removal_pending_dispatch']]);
        $market->dispatch($removal, (string) Str::uuid(), $owner, [$line->id => 1]);
        $transit = $reader->itemQcSummary($item->fresh());
        $this->assertSame(['Removal in transit', 1, 1, 0], [$transit['status'], $transit['in_transit'], $transit['marketplace_held'], $transit['pending_qc']]);
        $market->receive($removal->fresh(), (string) Str::uuid(), $owner, [$line->id => 1]);
        $received = $reader->itemQcSummary($item->fresh());
        $this->assertSame(['Pending QC', 1, 0], [$received['status'], $received['pending_qc'], $received['in_transit']]);
        Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertSee('Received at company, pending QC: 1.')
            ->assertSee("Company destination: {$company->name}");
        $market->inspectRemovalItem($line->fresh(), new InspectCustomerReturnItemData(1, 0, (string) Str::uuid()), $owner);
        $partial = $reader->itemQcSummary($item->fresh());
        $this->assertSame([1, 0, 1, 1, 'Removal pending dispatch'], [$partial['passed'], $partial['failed'], $partial['marketplace_sellable'], $partial['pending'], $partial['status']]);
        $this->assertSame(0, $partial['pending_qc']);
        $market->dispatch($removal->fresh(), (string) Str::uuid(), $owner, [$line->id => 1]);
        $market->receive($removal->fresh(), (string) Str::uuid(), $owner, [$line->id => 1]);
        $market->inspectRemovalItem($line->fresh(), new InspectCustomerReturnItemData(0, 1, (string) Str::uuid(), 'Removal damage recorded', 'damaged'), $owner);
        $item = $item->fresh(['inspections', 'removalItems.inspections', 'marketplaceDispositions', 'quarantine']);
        // Older records may expose the same inspection through both links.
        $item->setRelation('inspections', new Collection([$item->removalItems->sole()->inspections->first()]));
        $summary = $reader->itemQcSummary($item);
        $this->assertSame([1, 1, 1, 0, 'Mixed'], [$summary['passed'], $summary['failed'], $summary['marketplace_sellable'], $summary['pending'], $summary['status']]);
        $this->assertCount(2, $summary['inspections']);
        $this->assertSame(CustomerReturnStatus::Completed, $return->fresh()->status);
        Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertSee('Returned 3 · PASS 1 · FAIL 1')
            ->assertSee('Recorded marketplace disposition: Sellable 1 · Non-Sellable 2')
            ->assertDontSee('No QC inspection has been recorded yet.');
    }

    public function test_marketplace_restock_only_display_does_not_fabricate_a_physical_qc_pass(): void
    {
        [$owner, , , , , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData($order->id, null,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 2, 'return_reason' => 'other']], (string) Str::uuid()), $owner);
        app(MarketplaceReturnService::class)->disposition($return->items->sole(), 2, 0, (string) Str::uuid(), $owner);
        $summary = app(CustomerReturnReadService::class)->itemQcSummary($return->items->sole()->fresh());
        $this->assertSame([0, 0, 2, 0], [$summary['passed'], $summary['failed'], $summary['marketplace_sellable'], $summary['pending']]);
        Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertSee('Marketplace restocked - no company QC')
            ->assertSee('Units were restocked at the marketplace; no company QC inspection was required.')
            ->assertDontSee('Financial-only Return');
    }

    public function test_return_heading_location_and_removal_actions_match_actual_eligible_quantities(): void
    {
        [$owner, , $marketplace, $company, , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData($order->id, null,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 2, 'return_reason' => 'other']], (string) Str::uuid()), $owner);
        $page = Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertSee('Marketplace return')->assertSee('white-space:nowrap', false)
            ->assertSee($marketplace->name.'; company destination is selected on return/removal.')
            ->assertSee('Marketplace Disposition &amp; Company QC', false)
            ->assertActionVisible('marketplaceDisposition')->assertActionHidden('requestRemoval');
        $service = app(MarketplaceReturnService::class);
        $service->disposition($return->items->sole(), 1, 1, (string) Str::uuid(), $owner);
        Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertActionHidden('marketplaceDisposition')->assertActionVisible('requestRemoval');
        $service->requestRemoval($return->items->sole(), 1, $company->id, (string) Str::uuid(), $owner);
        Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertActionHidden('marketplaceDisposition')->assertActionHidden('requestRemoval');
    }

    public function test_saved_return_modes_guide_the_form_without_changing_platform_policy_or_stock(): void
    {
        [$owner, , , , $inventory, $order] = $this->marketplaceOrder();
        foreach (MarketplaceReturnHandlingMode::cases() as $mode) {
            $order->platform->forceFill(['return_handling_mode' => $mode])->save();
            $before = StockMovement::query()->count();
            $page = Livewire::actingAs($owner)->test(CreateCustomerReturnPage::class)->fillForm(['order_id' => $order->id])
                ->assertSee('Saved handling: '.$mode->getLabel().'.')
                ->assertSee("Sales platform: {$order->platform->name}")
                ->assertSee("Original fulfillment warehouse: {$order->warehouse->name}");
            if ($mode === MarketplaceReturnHandlingMode::ReturnDirectlyToCompany) {
                $page->assertSchemaComponentVisible('receiving_warehouse_id')->assertSchemaComponentVisible('physical_received');
            } else {
                $page->assertSchemaComponentHidden('receiving_warehouse_id')->assertSchemaComponentHidden('physical_received');
            }
            $this->assertSame($mode, $order->platform->fresh()->return_handling_mode);
            $this->assertSame($before, StockMovement::query()->count());
            $this->assertSame(2, $inventory->fresh()->available_quantity);
        }
    }

    public function test_company_fulfilled_marketplace_channel_keeps_company_context_and_pending_receipt(): void
    {
        [$owner, $product, , $company, , $marketplaceOrder] = $this->marketplaceOrder();
        ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $company->id, 'available_quantity' => 1, 'average_cost' => '100.0000']);
        $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
            $company->id, $marketplaceOrder->marketplace_platform_id, 'COMPANY-FULFILLED-CHANNEL', today()->toDateString(),
            $owner->employee->id, null, [new OrderItemData($product->id, 1, '500.00')], (string) Str::uuid(),
        ), $owner)->load('fulfillment.items');
        Livewire::actingAs($owner)->test(CreateCustomerReturnPage::class)->fillForm(['order_id' => $order->id])
            ->assertSee("Sales platform: {$order->platform->name}")
            ->assertSee("Original fulfillment warehouse: {$company->name}")
            ->assertSee('Company-fulfilled order:')
            ->assertSchemaComponentVisible('receiving_warehouse_id')
            ->assertSchemaComponentVisible('physical_received');
        $input = $this->directReturnInput($order, $company);
        $input['physical_received'] = false;
        $return = app(CustomerReturnUnifiedWorkflowService::class)->submit($input, $owner, false, (string) Str::uuid());
        $reader = app(CustomerReturnReadService::class);
        $before = StockMovement::count();
        $pending = $reader->itemQcSummary($return->items->sole());
        $this->assertSame(['Pending company receipt', 1, 0, 0], [$pending['status'], $pending['pending_receipt'], $pending['pending_qc'], $pending['marketplace_held']]);
        $this->assertSame($before, StockMovement::count());
        app(CustomerReturnService::class)->receive($return, $owner);
        $received = $reader->itemQcSummary($return->items->sole()->fresh());
        $this->assertSame(['Pending QC', 0, 1], [$received['status'], $received['pending_receipt'], $received['pending_qc']]);

        $staff = User::factory()->create();
        Employee::factory()->for($staff)->role(EmployeeRole::Staff)->create(['email' => $staff->email]);
        $this->actingAs($staff);
        $context = new \ReflectionMethod(CustomerReturnForm::class, 'orderContext');
        $this->assertSame('', $context->invoke(null, $order->id));
    }

    public function test_cancelled_removal_quantities_remain_held_without_fake_pending_dispatch_or_qc(): void
    {
        [$owner, , , $company, , $order] = $this->marketplaceOrder();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData($order->id, null,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 2, 'return_reason' => 'other']], (string) Str::uuid()), $owner);
        $service = app(MarketplaceReturnService::class);
        $item = $return->items->sole();
        $service->disposition($item, 0, 2, (string) Str::uuid(), $owner);
        $removal = $service->requestRemoval($item, 2, $company->id, (string) Str::uuid(), $owner);
        $service->cancelOutstanding($removal, (string) Str::uuid(), $owner, 'Customer changed removal plan');
        $before = StockMovement::count();
        $summary = app(CustomerReturnReadService::class)->itemQcSummary($item->fresh());
        $this->assertSame(['Marketplace-held non-sellable', 2, 0, 0], [$summary['status'], $summary['marketplace_held'], $summary['removal_pending_dispatch'], $summary['pending_qc']]);
        $this->assertSame($before, StockMovement::count());
    }

    public function test_sibling_removal_receipt_does_not_receive_undispositioned_marketplace_items(): void
    {
        [$owner, $first, $marketplace, $company, , $existingOrder] = $this->marketplaceOrder();
        $second = Product::factory()->create();
        ProductInventory::factory()->create(['product_id' => $second->id, 'warehouse_id' => $marketplace->id, 'available_quantity' => 1, 'average_cost' => '100.0000']);
        $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
            $marketplace->id, $existingOrder->marketplace_platform_id, 'MULTI-ITEM-MARKETPLACE', today()->toDateString(),
            $owner->employee->id, null, [new OrderItemData($first->id, 1, '500.00'), new OrderItemData($second->id, 1, '500.00')], (string) Str::uuid(),
        ), $owner)->load('fulfillment.items');
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData($order->id, null,
            $order->fulfillment->items->map(fn ($line): array => ['order_fulfillment_item_id' => $line->id, 'quantity' => 1, 'return_reason' => 'other'])->all(), (string) Str::uuid()), $owner);
        $firstItem = $return->items->firstWhere('product_id', $first->id);
        $secondItem = $return->items->firstWhere('product_id', $second->id);
        $service = app(MarketplaceReturnService::class);
        $service->disposition($firstItem, 0, 1, (string) Str::uuid(), $owner);
        $removal = $service->requestRemoval($firstItem, 1, $company->id, (string) Str::uuid(), $owner);
        $service->dispatch($removal, (string) Str::uuid(), $owner);
        $service->receive($removal->fresh(), (string) Str::uuid(), $owner);
        $this->assertSame($company->id, $return->fresh()->receiving_warehouse_id);
        $before = StockMovement::count();
        $reader = app(CustomerReturnReadService::class);
        $sibling = $reader->itemQcSummary($secondItem->fresh());
        $this->assertSame(['Pending marketplace receipt / disposition', 1, 0, 0], [$sibling['status'], $sibling['pending_disposition'], $sibling['pending_qc'], $sibling['pending_receipt']]);
        $this->assertSame(1, $reader->itemQcSummary($firstItem->fresh())['pending_qc']);
        Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertSee('Pending marketplace receipt / disposition: 1.');
        $this->assertSame(0, ProductInventory::where('product_id', $second->id)->where('warehouse_id', $company->id)->sum('qc_pending_quantity'));
        $this->assertSame($before, StockMovement::count());
    }

    public function test_received_empty_package_never_appears_as_expected_sku_pending_qc(): void
    {
        [$owner, $product, , $company, , $order] = $this->marketplaceOrder();
        $order->platform->forceFill(['return_handling_mode' => MarketplaceReturnHandlingMode::ReturnDirectlyToCompany])->save();
        $input = $this->directReturnInput($order, $company);
        $input['items'][0] += ['qc_outcome' => 'quarantine', 'problem_type' => 'empty_package', 'actual_custody_quantity' => 0];
        $return = app(CustomerReturnUnifiedWorkflowService::class)->submit($input, $owner, true, (string) Str::uuid());
        $before = StockMovement::count();
        $summary = app(CustomerReturnReadService::class)->itemQcSummary($return->items->sole()->fresh());
        $this->assertSame(['Wrong / Different Item', 0, 0], [$summary['status'], $summary['pending_qc'], $summary['pending_receipt']]);
        Livewire::actingAs($owner)->test(ViewCustomerReturnPage::class, ['record' => $return->id])
            ->assertSee('Wrong / Different Item')->assertDontSee('Received at company, pending QC:');
        $this->assertSame(0, ProductInventory::where('product_id', $product->id)->where('warehouse_id', $company->id)->sum('qc_pending_quantity'));
        $this->assertSame($before, StockMovement::count());
    }

    public function test_auto_return_non_sellable_keeps_platform_sellable_stock_and_waits_for_actual_company_receipt_and_qc(): void
    {
        [$owner, $product, , $company, $inventory, $order] = $this->marketplaceOrder();
        $order->platform->forceFill(['return_handling_mode' => MarketplaceReturnHandlingMode::AutoReturnNonSellableToCompany])->save();
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData($order->id, null,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 3, 'return_reason' => 'other']], (string) Str::uuid()), $owner);
        $market = app(MarketplaceReturnService::class);
        $market->disposition($return->items->sole(), 1, 2, (string) Str::uuid(), $owner);
        $this->assertSame(3, $inventory->fresh()->available_quantity);
        $this->assertSame(2, $inventory->fresh()->marketplace_non_sellable_quantity);
        $removal = $market->requestRemoval($return->items->sole(), 2, $company->id, (string) Str::uuid(), $owner);
        $market->dispatch($removal, (string) Str::uuid(), $owner);
        $this->assertSame(0, ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $company->id)->sum('available_quantity'));
        $market->receive($removal->fresh(), (string) Str::uuid(), $owner);
        $destination = ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $company->id)->sole();
        $this->assertSame(2, $destination->qc_pending_quantity);
        $this->assertSame(0, $destination->available_quantity);
        $market->inspectRemovalItem($removal->items->sole(), new InspectCustomerReturnItemData(1, 1, (string) Str::uuid(), 'Auto-return mixed QC', 'damaged'), $owner);
        $this->assertSame([1, 1, 0], [$destination->fresh()->available_quantity, $destination->fresh()->damaged_quantity, $destination->fresh()->qc_pending_quantity]);
        $this->assertSame(3, $inventory->fresh()->available_quantity);
        $this->assertSame(CustomerReturnStatus::Completed, $return->fresh()->status);
    }

    public function test_return_dates_preserve_business_days_audit_time_and_exact_retry_stock(): void
    {
        [$owner, $product, $company, $platform, , , $order] = $this->returnDatesFixture();
        $input = $this->directReturnInput($order, $company);
        $input += ['return_date' => '2026-12-28', 'received_date' => '2026-12-29'];
        $input['items'][0]['qc_outcome'] = 'pass';
        $key = (string) Str::uuid();
        $service = app(CustomerReturnUnifiedWorkflowService::class);
        $return = $service->submit($input, $owner, true, $key);
        $this->assertSame('2026-12-27 19:00:00', $return->reported_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-28 19:00:00', $return->received_at->utc()->format('Y-m-d H:i:s'));
        $this->assertTrue($return->created_at->equalTo(now()));
        $movements = StockMovement::query()->count();
        $this->assertSame($return->id, $service->submit($input, $owner, true, $key)->id);
        $this->assertSame($movements, StockMovement::query()->count());
        $returnMovements = StockMovement::query()->where('product_id', $product->id)
            ->whereIn('movement_type', [StockMovementType::CustomerReturnCompanyReceipt, StockMovementType::CustomerReturnQcSellable])->get();
        $this->assertCount(2, $returnMovements);
        $this->assertTrue($returnMovements->every(fn ($movement): bool => $movement->occurred_at->equalTo(now())));
        $this->assertDatabaseHas('product_inventories', ['product_id' => $product->id, 'warehouse_id' => $company->id, 'available_quantity' => 1, 'qc_pending_quantity' => 0]);
        $audit = ActivityLog::query()->where('event', 'customer_return.received')->where('subject_id', $return->id)->sole();
        $this->assertArrayHasKey('received_date', $audit->properties);
        $this->assertTrue($audit->created_at->equalTo(now()));
        $input['return_date'] = '2026-12-27';
        try {
            $service->submit($input, $owner, true, $key);
            $this->fail('Changing dates cannot reuse a completed submission.');
        } catch (CustomerReturnException) {
            $this->assertSame($movements, StockMovement::query()->count());
        }
    }

    public function test_invalid_return_or_received_dates_post_no_return_or_inventory(): void
    {
        [$owner, $product, $company, , , , $order] = $this->returnDatesFixture();
        $base = $this->directReturnInput($order, $company);
        $base['return_date'] = '2026-12-28';
        $base['received_date'] = '2026-12-29';
        $before = StockMovement::query()->count();
        foreach ([
            [['return_date' => '2027-01-01'], 'return_date'],
            [['received_date' => '2027-01-01'], 'received_date'],
            [['received_date' => '2026-12-27'], 'received_date'],
            [['return_date' => '2026-12-25'], 'return_date'],
            [['return_date' => 'not-a-date'], 'return_date'],
            [['physical_received' => false], 'received_date'],
        ] as [$change, $field]) {
            try {
                app(CustomerReturnUnifiedWorkflowService::class)->submit(array_replace($base, $change), $owner, false, (string) Str::uuid());
                $this->fail('Invalid dates must not be accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
            $this->assertSame(0, CustomerReturn::query()->where('order_id', $order->id)->count());
            $this->assertSame($before, StockMovement::query()->count());
        }
    }

    public function test_marketplace_report_date_never_fabricates_company_receipt(): void
    {
        [$owner, $product, , , , , $order] = $this->returnDatesFixture(held: true);
        $input = ['order_id' => $order->id, 'physical_received' => false, 'return_date' => '2026-12-28',
            'items' => [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 1, 'return_reason' => 'other']]];
        $before = StockMovement::query()->count();
        $return = app(CustomerReturnUnifiedWorkflowService::class)->submit($input, $owner, false, (string) Str::uuid());
        $this->assertSame('2026-12-28', app(UserTimezoneResolver::class)->date($return->reported_at, $owner)->toDateString());
        $this->assertNull($return->received_at);
        $this->assertNull($return->receiving_warehouse_id);
        $this->assertSame(CustomerReturnStatus::Draft, $return->status);
        $this->assertSame($before, StockMovement::query()->count());
    }

    public function test_pending_return_receiving_accepts_actual_date_without_rewriting_creation_or_repeat_receipt(): void
    {
        [$owner, $product, $company, , , , $order] = $this->returnDatesFixture();
        $line = ['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 1, 'return_reason' => 'other'];
        $data = new CreateCustomerReturnData($order->id, $company->id, [$line], (string) Str::uuid(), returnDate: '2026-12-28');
        $return = app(CreateCustomerReturn::class)->handle($data, $owner);
        $before = StockMovement::query()->count();
        try {
            app(ReceiveCustomerReturn::class)->handle($return, $owner, '2026-12-27');
            $this->fail('Receipt cannot predate the reported return.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('received_date', $exception->errors());
            $this->assertSame($before, StockMovement::query()->count());
        }
        $received = app(ReceiveCustomerReturn::class)->handle($return->fresh(), $owner, '2026-12-29');
        $this->assertSame('2026-12-29', app(UserTimezoneResolver::class)->date($received->received_at, $owner)->toDateString());
        $this->assertTrue($received->created_at->equalTo(now()));
        $this->assertDatabaseHas('product_inventories', ['product_id' => $product->id, 'warehouse_id' => $company->id, 'qc_pending_quantity' => 1, 'available_quantity' => 0]);
        try {
            app(ReceiveCustomerReturn::class)->handle($received, $owner, '2026-12-30');
            $this->fail('An actual receipt date cannot be edited by repeating receipt.');
        } catch (CustomerReturnException) {
            $this->assertSame($before + 1, StockMovement::query()->count());
        }
        $different = new CreateCustomerReturnData($order->id, $company->id, [$line], $data->idempotencyKey, returnDate: '2026-12-27');
        try {
            app(CreateCustomerReturn::class)->handle($different, $owner);
            $this->fail('A different return date cannot reuse the create key.');
        } catch (CustomerReturnException) {
            $this->assertSame(1, CustomerReturn::query()->where('order_id', $order->id)->count());
        }
    }

    public function test_return_date_fields_are_shared_and_receipt_date_is_visible_only_for_physical_company_receipt(): void
    {
        [$owner, , $company, $platform, , , $order] = $this->returnDatesFixture();
        $this->withoutVite();
        $form = Livewire::test(CreateCustomerReturnPage::class)->fillForm(['order_id' => $order->id, 'receiving_warehouse_id' => $company->id, 'physical_received' => false]);
        $form->assertFormFieldVisible('return_date')->assertFormFieldHidden('received_date');
        $form->set('data.physical_received', true)->assertFormFieldVisible('received_date')->assertSee('Received Date');
        $platform->forceFill(['return_handling_mode' => MarketplaceReturnHandlingMode::HoldNonSellableAtMarketplace])->save();
        Livewire::test(CreateCustomerReturnPage::class)->fillForm(['order_id' => $order->id, 'physical_received' => false])
            ->assertFormFieldVisible('return_date')->assertFormFieldHidden('received_date')->assertFormFieldHidden('physical_received');
    }

    public function test_receive_return_action_captures_the_selected_actual_receipt_date(): void
    {
        [$owner, $product, $company, , , , $order] = $this->returnDatesFixture();
        $input = $this->directReturnInput($order, $company);
        $input['physical_received'] = false;
        $input['return_date'] = '2026-12-28';
        $return = app(CustomerReturnUnifiedWorkflowService::class)->submit($input, $owner, false, (string) Str::uuid());
        $this->withoutVite();
        Livewire::test(ViewCustomerReturnPage::class, ['record' => $return->id])->mountAction('receive')
            ->assertActionMounted('receive')->fillForm(['received_date' => '2026-12-29'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('2026-12-29', app(UserTimezoneResolver::class)->date($return->fresh()->received_at, $owner)->toDateString());
        $this->assertDatabaseHas('product_inventories', ['product_id' => $product->id, 'warehouse_id' => $company->id, 'qc_pending_quantity' => 1]);
    }

    public function test_local_return_dates_remain_consistent_in_qc_filters_presenters_and_existing_api(): void
    {
        [$owner, , $company, , , , $order] = $this->returnDatesFixture();
        $owner->forceFill(['display_timezone' => 'Asia/Dubai', 'email' => 'return-dates-'.$owner->id.'@techpointzone.com'])->save();
        $owner->employee->forceFill(['email' => $owner->email])->save();
        $input = $this->directReturnInput($order, $company);
        $input += ['return_date' => '2026-12-28', 'received_date' => '2026-12-29'];
        $return = app(CustomerReturnUnifiedWorkflowService::class)->submit($input, $owner, false, (string) Str::uuid());
        $queue = app(QcPendingQueueService::class);
        $rows = $queue->paginate($owner, ['received_from' => '2026-12-29'])->items();
        $this->assertCount(1, $rows);
        $this->assertSame($return->id, $rows[0]['customer_return_id']);
        $this->assertSame('29 Dec 2026, 12:00 AM', $rows[0]['received_at_display']);
        $this->assertSame([], $queue->paginate($owner, ['received_from' => '2026-12-30'])->items());
        $this->assertSame(1, $queue->summary($owner, ['received_from' => '2026-12-29'])['units']);
        try {
            $queue->paginate($owner, ['received_from' => 'bad-date']);
            $this->fail('Malformed date filters must be validated.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('received_from', $exception->errors());
        }
        Sanctum::actingAs($owner);
        $this->getJson('/api/mobile/v1/workspace/returns/'.$return->id)->assertOk()->assertJsonPath('data.meta', '2026-12-28');
    }

    public function test_workspace_mixed_disposition_is_atomic_and_replay_safe(): void
    {
        $this->checkMixedDisposition(false);
    }

    public function test_auto_removal_has_an_outstanding_receipt(): void
    {
        $this->checkMixedDisposition(true);
    }

    private function checkMixedDisposition(bool $auto): void
    {
        [$owner,,$company,,,$inventory,$order] = $this->returnDatesFixture(true);
        if ($auto) {
            $order->platform->forceFill(['return_handling_mode' => MarketplaceReturnHandlingMode::AutoReturnNonSellableToCompany, 'default_return_receiving_warehouse_id' => $company->id])->save();
        }
        $d = $this->directReturnInput($order, $company);
        unset($d['receiving_warehouse_id']);
        $d['physical_received'] = false;
        $d['return_date'] = '2026-12-27';
        $d['disposition_date'] = '2026-12-29';
        $d['items'][0] = array_merge($d['items'][0], ['quantity' => 3, 'condition' => 'mixed', 'initial_sellable' => 1]);
        $service = app(CustomerReturnUnifiedWorkflowService::class);
        $key = (string) Str::uuid();
        $before = $inventory->fresh()->available_quantity;
        $r = $service->submit($d, $owner, false, $key);
        $this->assertSame($r->id, $service->submit($d, $owner, false, $key)->id);
        $this->assertSame(2, $r->items->sole()->marketplaceDispositions()->count());
        $this->assertSame($before + 1, $inventory->fresh()->available_quantity);
        $this->assertSame(2, $inventory->fresh()->marketplace_non_sellable_quantity);
        $this->assertNull($r->received_at);
        $refund = app(ReturnRefundService::class);
        $refund->post($r, $owner, ['kind' => 'approve', 'ceiling' => '1', 'basis' => 'Paid by card', 'date' => today()->toDateString(), 'key' => (string) Str::uuid()]);
        $refund->post($r, $owner, ['kind' => 'external', 'verified' => true, 'amount' => '1', 'reference' => 'TEST-888', 'date' => today()->toDateString(), 'key' => (string) Str::uuid()]);
        $this->assertCount($auto ? 1 : 0, app(RefundWorkspace::class)->read($owner, '', 'Awaiting receipt', 0, 1)['rows']);
        if (! $auto) {
            $market = app(MarketplaceReturnService::class);
            $removal = $market->requestRemoval($r->items->sole(), 2, $company->id, (string) Str::uuid(), $owner);
            $line = $removal->items()->sole()->id;
            $market->cancelOutstanding($removal, (string) Str::uuid(), $owner, 'Retain one unit', [$line => 1]);
            $this->assertCount(1, app(RefundWorkspace::class)->read($owner, '', 'Awaiting receipt', 0, 1)['rows']);
            $market->dispatch($removal->refresh(), (string) Str::uuid(), $owner, [$line => 1]);
            $market->receive($removal->refresh(), (string) Str::uuid(), $owner, [$line => 1]);
            $this->assertCount(0, app(RefundWorkspace::class)->read($owner, '', 'Awaiting receipt', 0, 1)['rows']);
        }
    }

    public function test_workspace_pending_and_direct_receipt_are_distinct(): void
    {
        [$owner,,$company,,,,$order] = $this->returnDatesFixture();
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $input = $this->directReturnInput($order, $company);
        $input['items'][0]['condition'] = 'sellable';
        $input['items'][0]['qc_outcome'] = 'pending';
        $input['return_date'] = '2026-12-27';
        $input['received_date'] = '2026-12-29';
        foreach (['pending', 'post'] as $intent) {
            $workspace = Livewire::test(ReturnsQcWorkspace::class)->mountAction('createCustomerReturn')->setActionData($input)->callMountedAction(['intent' => $intent])->assertHasNoErrors()->assertActionMounted('confirmIntake');
            $workspace->callMountedAction()->assertHasNoErrors()->assertActionMounted('returnSaved');
            $r = CustomerReturn::query()->where('order_id', $order->id)->latest('id')->firstOrFail();
            $this->assertSame($intent === 'pending' ? 'draft' : 'qc_pending', $r->status->value);
            $this->assertSame($intent === 'pending', $r->received_at === null);
        }
    }

    public function test_returns_visual_correction_preserves_product_labels_and_drawer_scope(): void
    {
        [$owner,,$company,,,,$order] = $this->returnDatesFixture();
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $options = CustomerReturnForm::eligibleProductOptions($order->id);
        $label = collect($options)->sole();
        $this->assertStringContainsString($order->items->sole()->product_name, $label);
        $this->assertStringContainsString($order->items->sole()->sku, $label);
        $this->assertStringContainsString('returnable 3', $label);
        $r = app(CustomerReturnUnifiedWorkflowService::class)->submit($this->directReturnInput($order, $company) + ['return_date' => '2026-12-27', 'received_date' => '2026-12-29'], $owner, false, (string) Str::uuid());
        Livewire::test(EmbeddedViewCustomerReturn::class, ['record' => $r->id])
            ->assertSee('Return summary')->assertSee('Custody & receipt')->assertSee('Refund journal')->assertSee($order->reference);
        Livewire::test(EmbeddedCreateQcInspection::class)->assertSee('Create QC Inspection')->assertSee('Start QC');
        Livewire::test(ReturnsQcWorkspace::class)->assertSee('Returns Trend')->assertSee('Quality & outcomes')->assertDontSee('Recent Returns & QC Records');
        Livewire::test(OperationalResourceTable::class, ['module' => 'customer-returns'])
            ->assertSee('Fulfillment warehouse')->assertSee('Return date from');
    }

    public function test_qc_only_overview_does_not_label_inspection_metrics_as_returns(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $reviewer = Employee::factory()->role(EmployeeRole::Admin)->create()->user;
        EmployeePermissionOverride::query()->create([
            'employee_id' => $reviewer->employee->id,
            'permission_key' => CustomerReturnPermission::View->value,
            'effect' => EmployeePermissionEffect::Deny,
            'granted_by_user_id' => $owner->id, 'reason' => 'QC review without return access',
        ]);
        $this->actingAs($reviewer);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($reviewer, true);
        $this->assertFalse(CustomerReturnResource::canViewAny());
        $this->assertTrue(QcInspectionResource::canViewAny());
        Livewire::test(ReturnsQcWorkspace::class)->assertOk()
            ->assertSee('QC Inspection Records')->assertSee('QC, claims & repairs')
            ->assertDontSee('Returns Trend')->assertDontSee('Quality & outcomes')
            ->assertDontSee('Return period summary')->assertDontSee('Recent Customer Returns');
    }

    private function returnDatesFixture(bool $held = false): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-26 12:00:00', 'Asia/Karachi')->utc());
        [$owner, $product, $marketplace, $company, $inventory, $order] = $this->marketplaceOrder(employeeAllocated: true);
        $owner->forceFill(['display_timezone' => 'Asia/Karachi'])->save();
        $platform = $order->platform;
        if (! $held) {
            $platform->forceFill(['return_handling_mode' => MarketplaceReturnHandlingMode::ReturnDirectlyToCompany])->save();
        }
        $this->travelTo(CarbonImmutable::parse('2026-12-31 00:30:00', 'Asia/Karachi')->utc());
        $this->actingAs($owner);

        return [$owner, $product, $company, $platform, $marketplace, $inventory, $order];
    }

    private function directReturnInput($order, Warehouse $company): array
    {
        return ['order_id' => $order->id, 'receiving_warehouse_id' => $company->id, 'physical_received' => true,
            'items' => [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 1, 'return_reason' => 'other']]];
    }

    private function marketplaceOrder(bool $employeeAllocated = false): array
    {
        $owner = User::factory()->create();
        Employee::factory()->for($owner)->role(EmployeeRole::Owner)->create(['email' => $owner->email]);
        $company = Warehouse::query()->where('code', 'MAIN')->sole();
        $platform = MarketplacePlatform::factory()->create([
            'return_handling_mode' => MarketplaceReturnHandlingMode::HoldNonSellableAtMarketplace,
            'default_return_receiving_warehouse_id' => $company->id,
        ]);
        $marketplace = Warehouse::factory()->create([
            'location_type' => InventoryLocationType::MarketplaceFulfilment,
            'marketplace_platform_id' => $platform->id,
            'fulfillment_tag' => 'FBA',
        ]);
        $product = Product::factory()->create(['cost_price' => '9999.0000']);
        $inventory = ProductInventory::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $marketplace->id,
            'available_quantity' => 5,
            'average_cost' => '100.0000',
        ]);
        $allocationSources = null;
        if ($employeeAllocated) {
            $ledger = app(InventoryAllocationService::class);
            $ledger->ensureShadowCoverage($inventory, $owner);
            $holder = $ledger->employeeAccount($owner->employee->id);
            $ledger->reconcile($inventory, $holder, 5, $owner, 'Disposable employee-owned FBA fulfillment');
            $allocationSources = [$holder->id => 3];
        }
        $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
            $marketplace->id,
            $platform->id,
            'MARKETPLACE-RETURN-TEST',
            now()->toDateString(),
            $owner->employee->id,
            null,
            [new OrderItemData($product->id, 3, '500.00', allocationSources: $allocationSources)],
            (string) Str::uuid(),
        ), $owner)->load('fulfillment.items');

        return [$owner->refresh(), $product, $marketplace, $company, $inventory, $order];
    }
}
