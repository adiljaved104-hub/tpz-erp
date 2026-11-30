<?php

namespace Tests\Feature\Responsibilities;

use App\Actions\Orders\SaveAsShippedOrder;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Responsibilities\TransferResponsibilityAssignmentData;
use App\DTOs\Returns\CreateCustomerReturnData;
use App\DTOs\Returns\InspectCustomerReturnItemData;
use App\Enums\CustomerReturnPermission;
use App\Enums\DamagedStockPermission;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\MarketplaceOperationsPermission;
use App\Enums\ProductCondition;
use App\Enums\PurchasePermission;
use App\Enums\QcPermission;
use App\Enums\SafetClaimPermission;
use App\Enums\WarrantyRepairPermission;
use App\Filament\Resources\PurchaseReceipts\PurchaseReceiptResource;
use App\Models\DamagedStockEvent;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationEvent;
use App\Models\MarketplacePlatform;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductInventory;
use App\Models\ProductMarketplaceListing;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\QcRecordedStockIntake;
use App\Models\SafetClaim;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarrantyRepair;
use App\Policies\PurchaseReceiptPolicy;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Authorization\PurchaseAuthorization;
use App\Services\Authorization\QcAuthorization;
use App\Services\Authorization\SafetClaimAuthorization;
use App\Services\Authorization\WarrantyRepairAuthorization;
use App\Services\Claims\SafetClaimService;
use App\Services\Inventory\DamagedItemsQueueService;
use App\Services\Inventory\InventoryAllocationPolicyService;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Marketplace\MarketplaceIncidentAcknowledgementService;
use App\Services\Marketplace\MarketplaceIncidentService;
use App\Services\Mobile\NotificationTarget;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Purchases\PurchaseProductContextService;
use App\Services\Purchases\PurchaseReadService;
use App\Services\Qc\QcInspectionService;
use App\Services\Qc\QcRecordedRenewedStockIntakeService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use App\Services\Returns\CustomerReturnReadService;
use App\Services\Returns\CustomerReturnService;
use App\Services\ServiceCases\WarrantyRepairService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ResponsibilityOperationalAccessB3Test extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    public function test_default_receipt_holder_must_have_an_effective_assignment(): void
    {
        $f = $this->fixture(['assignStockByDefault' => true]);
        $policy = app(InventoryAllocationPolicyService::class);
        $this->assertSame($f['employee']->id, $policy->receiptAccount($f['inventory'], null)[0]->employee_id);
        $stock = $f['inventory']->fresh()->getRawOriginal();
        $this->travel(-2)->minutes();
        try {
            $policy->receiptAccount($f['inventory']->fresh(), null);
            $this->fail('A future-effective assignment cannot receive new stock ownership.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }
        $this->assertSame($stock, $f['inventory']->fresh()->getRawOriginal());
        $this->assertDatabaseCount('inventory_allocation_events', 0);
    }

    public function test_receiving_preview_requires_current_scope_and_never_hands_successor_the_former_holders_balance(): void
    {
        $f = $this->fixture(completeScope: true);
        $this->grant($f, PurchasePermission::QuickReceive->value);
        $f['inventory']->warehouse->update(['marketplace_platform_id' => MarketplacePlatform::factory()->create()->id]);
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($f['inventory'], $f['owner']);
        $account = $allocations->employeeAccount($f['employee']->id);
        $allocations->reconcile($f['inventory'], $account, 5, $f['owner'], 'Synthetic receiving custody');
        $context = app(PurchaseProductContextService::class);
        $this->assertSame(5, $context->forQuickStockPurchase($f['employee']->user, $f['inventory']->warehouse_id, [$f['product']->id])[$f['product']->id]->sellableQuantity());
        $stock = $f['inventory']->fresh()->getRawOriginal();
        $balances = InventoryAllocationBalance::query()->orderBy('id')->get()->map->getRawOriginal()->all();
        $events = InventoryAllocationEvent::query()->count();
        $this->handover($f);
        $this->assertSame([], $context->forQuickStockPurchase($f['employee']->user, $f['inventory']->warehouse_id, [$f['product']->id]));
        $this->assertSame(0, $context->forQuickStockPurchase($f['successor'], $f['inventory']->warehouse_id, [$f['product']->id])[$f['product']->id]->sellableQuantity());
        $this->assertSame($stock, $f['inventory']->fresh()->getRawOriginal());
        $this->assertSame($balances, InventoryAllocationBalance::query()->orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertDatabaseCount('inventory_allocation_events', $events);
    }

    private function fixture(array $assignmentOverrides = [], bool $completeScope = false): array
    {
        $f = $this->responsibilityFoundation();
        $f['successor'] = $this->responsibilityUser(EmployeeRole::Staff);
        foreach ([$f['employee'], $f['successor']->employee] as $employee) {
            app(EmployeePermissionOverrideService::class)->change($employee, PurchasePermission::View->value, EmployeePermissionEffect::Allow, 'Synthetic B3 module grant', $f['owner']);
        }
        $dimensions = $completeScope ? ['productId' => $f['product']->id, 'categoryId' => $f['product']->category_id, 'condition' => $f['product']->condition, 'warehouseId' => $f['inventory']->warehouse_id] : [];
        $f['assignment'] = app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f, overrides: array_merge(['platformId' => $f['platform']->id], $dimensions, $assignmentOverrides)), $f['owner']);
        $f['purchase'] = Purchase::factory()->create(['warehouse_id' => $f['inventory']->warehouse_id, 'created_by_user_id' => $f['employee']->user_id]);
        PurchaseItem::factory()->create(['purchase_id' => $f['purchase']->id, 'product_id' => $f['product']->id]);

        return $f;
    }

    public function test_purchase_lists_and_direct_access_follow_current_responsibility_not_creator(): void
    {
        $f = $this->fixture();
        $auth = app(PurchaseAuthorization::class);
        $former = $f['employee']->user;
        $before = $f['inventory']->fresh()->getRawOriginal();
        $this->assertTrue($auth->allows($former, PurchasePermission::View, $f['purchase']));
        app(ResponsibilityAssignmentService::class)->transfer($f['assignment'], new TransferResponsibilityAssignmentData($f['successor']->employee->id, 'Synthetic B3 transition', (string) Str::uuid()), $f['owner']);
        $this->assertFalse($auth->allows($former, PurchasePermission::View, $f['purchase']));
        $this->assertSame([], app(PurchaseReadService::class)->purchases($former)->pluck('id')->all());
        $this->assertTrue($auth->allows($f['successor'], PurchasePermission::View, $f['purchase']));
        $this->assertSame([$f['purchase']->id], app(PurchaseReadService::class)->purchases($f['successor'])->pluck('id')->all());
        $this->assertSame($before, $f['inventory']->fresh()->getRawOriginal());
        $this->assertSame($former->id, $f['purchase']->fresh()->created_by_user_id);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_mixed_purchase_is_hidden_as_a_whole_and_future_assignment_is_not_authority(): void
    {
        $f = $this->fixture();
        $scope = app(OrderResponsibilityScopeService::class);
        $actor = $f['employee']->user;
        $this->assertTrue($scope->applyPurchases(Purchase::query(), $actor)->exists());
        PurchaseItem::factory()->create(['purchase_id' => $f['purchase']->id, 'product_id' => Product::factory()->create(['brand_id' => ProductBrand::factory()->create()->id])->id]);
        $this->assertFalse($scope->applyPurchases(Purchase::query(), $actor)->exists());
        $this->assertFalse(app(PurchaseAuthorization::class)->allows($actor, PurchasePermission::View, $f['purchase']));
        $this->assertTrue($scope->applyPurchases(Purchase::query(), $f['owner'])->exists());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_marketplace_procurement_cannot_use_another_marketplace_assignment(): void
    {
        $f = $this->fixture();
        $warehouse = Warehouse::factory()->create(['location_type' => 'marketplace_fulfilment', 'marketplace_platform_id' => MarketplacePlatform::factory()->create()->id]);
        $f['purchase']->update(['warehouse_id' => $warehouse->id]);
        $this->assertFalse(app(PurchaseAuthorization::class)->allows($f['employee']->user, PurchasePermission::View, $f['purchase']));
    }

    public function test_future_assignments_do_not_grant_procurement_access(): void
    {
        $f = $this->fixture();
        $this->travel(-2)->minutes();
        $this->assertFalse(app(PurchaseAuthorization::class)->allows($f['employee']->user, PurchasePermission::View, $f['purchase']));
    }

    private function grant(array $f, string ...$permissions): void
    {
        foreach ([$f['employee'], $f['successor']->employee] as $employee) {
            foreach ($permissions as $permission) {
                app(EmployeePermissionOverrideService::class)->change($employee, $permission, EmployeePermissionEffect::Allow, 'Synthetic B3 action grant', $f['owner']);
            }
        }
    }

    public function test_b3_context_requires_every_populated_dimension_without_technician_role_bypass(): void
    {
        $f = $this->fixture(completeScope: true);
        $scope = app(OrderResponsibilityScopeService::class);
        $actor = $f['employee']->user;
        $this->assertTrue($scope->canAccessOperationalProduct($actor, $f['product']->id, $f['platform']->id, $f['inventory']->warehouse_id));
        $this->assertFalse($scope->canAccessOperationalProduct($actor, $f['product']->id, MarketplacePlatform::factory()->create()->id, $f['inventory']->warehouse_id));
        $this->assertFalse($scope->canAccessOperationalProduct($actor, $f['product']->id, $f['platform']->id, Warehouse::factory()->create()->id));
        $other = Product::factory()->create(['brand_id' => $f['brand']->id, 'category_id' => $f['product']->category_id, 'condition' => $f['product']->condition]);
        $this->assertFalse($scope->canAccessOperationalProduct($actor, $other->id, $f['platform']->id, $f['inventory']->warehouse_id));
        foreach (['brand_id' => ProductBrand::factory()->create()->id, 'category_id' => ProductCategory::factory()->create()->id, 'condition' => ProductCondition::Renewed] as $field => $value) {
            $original = $f['product']->getAttribute($field);
            $f['product']->update([$field => $value]);
            $this->assertFalse($scope->canAccessOperationalProduct($actor, $f['product']->id, $f['platform']->id, $f['inventory']->warehouse_id), $field.' mismatch must not be overridden by the matching Product dimension.');
            $f['product']->update([$field => $original]);
        }
        $technician = $this->responsibilityUser(EmployeeRole::Technician);
        $this->assertFalse($scope->canAccessOperationalProduct($technician, $f['product']->id, $f['platform']->id, $f['inventory']->warehouse_id));
        $this->assertDatabaseCount('stock_movements', 0);
    }

    private function handover(array $f): void
    {
        app(ResponsibilityAssignmentService::class)->transfer($f['assignment'], new TransferResponsibilityAssignmentData($f['successor']->employee->id, 'Synthetic B3 handover', (string) Str::uuid()), $f['owner']);
    }

    public function test_receipt_lists_and_direct_policy_require_parent_and_actual_receipt_coverage(): void
    {
        $f = $this->fixture();
        $this->grant($f, PurchasePermission::ViewReceipts->value);
        $receipt = PurchaseReceipt::factory()->create(['purchase_id' => $f['purchase']->id, 'warehouse_id' => $f['inventory']->warehouse_id]);
        PurchaseReceiptItem::factory()->create(['purchase_receipt_id' => $receipt->id, 'purchase_item_id' => $f['purchase']->items()->sole()->id, 'product_id' => $f['product']->id]);
        $policy = app(PurchaseReceiptPolicy::class);
        $this->assertTrue($policy->view($f['employee']->user, $receipt));
        $this->handover($f);
        $this->assertFalse($policy->view($f['employee']->user, $receipt));
        $this->assertTrue($policy->view($f['successor'], $receipt));
        $this->actingAs($f['employee']->user);
        $this->assertFalse(PurchaseReceiptResource::getEloquentQuery()->exists());
        $this->actingAs($f['successor']);
        $this->assertTrue(PurchaseReceiptResource::getEloquentQuery()->exists());
        app('auth')->forgetGuards();
        $this->withToken($f['employee']->user->createToken('Synthetic B3 stale GRN')->plainTextToken)->getJson('/api/mobile/v1/workspace/purchase-receipts/'.$receipt->id)->assertForbidden();
        app('auth')->forgetGuards();
        $this->withToken($f['successor']->createToken('Synthetic B3 current GRN')->plainTextToken)->getJson('/api/mobile/v1/workspace/purchase-receipts/'.$receipt->id)->assertOk();
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_return_predecessor_denied_and_successor_can_receive_without_rewriting_history(): void
    {
        $f = $this->fixture();
        $this->grant($f, CustomerReturnPermission::View->value, CustomerReturnPermission::Receive->value);
        $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, $f['platform']->id, null, now()->toDateString(), $f['owner']->employee->id, null,
            [new OrderItemData($f['product']->id, 1, '500.00')], (string) Str::uuid()), $f['owner'])->load('fulfillment.items');
        $return = app(CustomerReturnService::class)->create(new CreateCustomerReturnData($order->id, $f['inventory']->warehouse_id,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 1, 'return_reason' => 'other']], (string) Str::uuid()), $f['owner']);
        $history = $return->fresh()->getRawOriginal();
        $balance = $f['inventory']->fresh()->getRawOriginal();
        $movementCount = StockMovement::query()->count();
        $this->handover($f);
        $auth = app(CustomerReturnAuthorization::class);
        $this->assertFalse($auth->allows($f['employee']->user, CustomerReturnPermission::View, $return));
        $this->assertTrue($auth->allows($f['successor'], CustomerReturnPermission::Receive, $return));
        $this->assertFalse(app(CustomerReturnReadService::class)->query($f['employee']->user)->exists());
        $this->assertTrue(app(CustomerReturnReadService::class)->query($f['successor'])->exists());
        try {
            app(CustomerReturnService::class)->receive($return, $f['employee']->user);
            $this->fail('Ended responsibility must not receive stock.');
        } catch (AuthorizationException) {
        }
        $this->assertSame($history, $return->fresh()->getRawOriginal());
        $this->assertSame($balance, $f['inventory']->fresh()->getRawOriginal());
        $this->assertDatabaseCount('stock_movements', $movementCount);
        app('auth')->forgetGuards();
        $this->withToken($f['employee']->user->createToken('Synthetic B3 stale return')->plainTextToken)->getJson('/api/mobile/v1/workspace/returns/'.$return->id)->assertForbidden();
        app('auth')->forgetGuards();
        $this->withToken($f['successor']->createToken('Synthetic B3 current return')->plainTextToken)->getJson('/api/mobile/v1/workspace/returns/'.$return->id)->assertOk();
    }

    public function test_qc_view_all_does_not_bypass_responsibility_but_assigned_technician_remains_independent(): void
    {
        $f = $this->fixture(['platformId' => null]);
        $this->grant($f, QcPermission::View->value, QcPermission::ViewAll->value);
        $inspection = app(QcInspectionService::class)->start([
            'product_id' => $f['product']->id, 'warehouse_id' => $f['inventory']->warehouse_id,
            'serial' => 'B3-SYNTHETIC-QC', 'idempotency_key' => (string) Str::uuid(),
        ], $f['owner']);
        $auth = app(QcAuthorization::class);
        $this->assertTrue($auth->allows($f['employee']->user, QcPermission::View, $inspection));
        $this->handover($f);
        app(EmployeePermissionOverrideService::class)->change($f['successor']->employee, QcPermission::ViewAll->value, EmployeePermissionEffect::Deny, 'Synthetic B3 successor uses current scope, not unrestricted QC access', $f['owner']);
        $this->assertFalse($auth->allows($f['employee']->user, QcPermission::View, $inspection));
        $this->assertTrue($auth->allows($f['successor'], QcPermission::View, $inspection));
        $this->assertFalse(app(QcInspectionService::class)->visible($f['employee']->user)->exists());
        $this->assertTrue(app(QcInspectionService::class)->visible($f['successor'])->whereKey($inspection->id)->exists());
        $technician = $this->responsibilityUser(EmployeeRole::Technician);
        $inspection->update(['technician_user_id' => $technician->id]);
        $this->assertTrue($auth->allows($technician, QcPermission::View, $inspection));
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_warranty_and_internal_repair_history_does_not_authorize_ended_employee(): void
    {
        $f = $this->fixture();
        $this->grant($f, WarrantyRepairPermission::View->value, WarrantyRepairPermission::UpdateStatus->value);
        $case = app(WarrantyRepairService::class)->create([
            'product_id' => $f['product']->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'marketplace_platform_id' => $f['platform']->id,
            'quantity' => 1, 'source' => 'manual', 'issue_description' => 'Synthetic B3 case', 'received_at' => now(), 'idempotency_key' => (string) Str::uuid(),
        ], $f['owner']);
        $snapshot = $case->getRawOriginal();
        $this->handover($f);
        $auth = app(WarrantyRepairAuthorization::class);
        $this->assertFalse($auth->allows($f['employee']->user, WarrantyRepairPermission::View, $case));
        $this->assertTrue($auth->allows($f['successor'], WarrantyRepairPermission::View, $case));
        $this->assertFalse($auth->scopeQuery(WarrantyRepair::query(), $f['employee']->user)->exists());
        try {
            app(WarrantyRepairService::class)->updateOperationalDetails($case, ['notes' => 'Denied change'], $f['employee']->user);
            $this->fail('Historical assignee must not update the case.');
        } catch (AuthorizationException) {
        }
        $this->assertSame($snapshot, $case->fresh()->getRawOriginal());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_damaged_stock_and_safet_claims_follow_handover_without_stock_or_claim_mutations(): void
    {
        $f = $this->fixture();
        $f['platform']->update(['customer_return_claims_enabled' => true]);
        $this->grant($f, DamagedStockPermission::View->value, SafetClaimPermission::View->value, SafetClaimPermission::File->value);
        $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, $f['platform']->id, null, now()->toDateString(), $f['owner']->employee->id, null,
            [new OrderItemData($f['product']->id, 1, '500.00')], (string) Str::uuid()), $f['owner'])->load('fulfillment.items');
        $returns = app(CustomerReturnService::class);
        $return = $returns->create(new CreateCustomerReturnData($order->id, $f['inventory']->warehouse_id,
            [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id, 'quantity' => 1, 'return_reason' => 'damaged_by_customer']], (string) Str::uuid()), $f['owner']);
        $returns->receive($return, $f['owner']);
        $returns->inspect($return->items()->sole(), new InspectCustomerReturnItemData(0, 1, (string) Str::uuid()), $f['owner']);
        $damage = DamagedStockEvent::query()->sole();
        $claim = SafetClaim::query()->sole();
        $balance = $f['inventory']->fresh()->getRawOriginal();
        $history = $claim->getRawOriginal();
        $movementCount = StockMovement::query()->count();
        $this->assertNotNull(app(DamagedItemsQueueService::class)->find($f['employee']->user, $damage->id));
        $this->handover($f);
        $queue = app(DamagedItemsQueueService::class);
        $this->assertNull($queue->find($f['employee']->user, $damage->id));
        $this->assertNotNull($queue->find($f['successor'], $damage->id));
        $auth = app(SafetClaimAuthorization::class);
        $this->assertFalse($auth->allows($f['employee']->user, SafetClaimPermission::View, $claim));
        $this->assertTrue($auth->allows($f['successor'], SafetClaimPermission::View, $claim));
        $this->assertTrue($auth->scopeQuery(SafetClaim::query(), $f['successor'])->exists());
        try {
            app(SafetClaimService::class)->updateExternalReference($claim, 'DENIED-CHANGE', $f['employee']->user);
            $this->fail('Historical claim access must not survive responsibility handover.');
        } catch (AuthorizationException) {
        }
        $this->assertSame($balance, $f['inventory']->fresh()->getRawOriginal());
        $this->assertSame($history, $claim->fresh()->getRawOriginal());
        $this->assertDatabaseCount('stock_movements', $movementCount);
    }

    public function test_incident_successor_access_and_acknowledgement_preserve_historical_recipients(): void
    {
        $f = $this->fixture(completeScope: true);
        $this->grant($f, MarketplaceOperationsPermission::View->value);
        $listing = ProductMarketplaceListing::query()->create([
            'product_id' => $f['product']->id, 'marketplace_platform_id' => $f['platform']->id,
            'marketplace_identifier' => 'SYNTHETIC-B3', 'listing_sku' => 'B3-ONLY', 'listing_title' => $f['product']->name,
        ]);
        $incident = app(MarketplaceIncidentService::class)->openFeaturedOfferLost($listing);
        $former = $f['employee']->user;
        $historical = $incident->fresh()->getRawOriginal();
        $recipient = $incident->recipients()->where('user_id', $former->id)->sole();
        $recipientHistory = $recipient->getRawOriginal();
        $service = app(MarketplaceIncidentAcknowledgementService::class);
        $this->assertTrue($service->visible($former)->whereKey($incident->id)->exists());
        $this->handover($f);
        $this->assertFalse($service->visible($former)->whereKey($incident->id)->exists());
        $this->assertTrue($service->visible($f['successor'])->whereKey($incident->id)->exists());
        app('auth')->forgetGuards();
        $this->withToken($former->createToken('Synthetic B3 stale incident')->plainTextToken)->getJson('/api/mobile/v1/workspace/marketplace-operations/incidents/'.$incident->id)->assertNotFound();
        app('auth')->forgetGuards();
        $this->withToken($f['successor']->createToken('Synthetic B3 current incident')->plainTextToken)->getJson('/api/mobile/v1/workspace/marketplace-operations/incidents/'.$incident->id)->assertOk();
        $this->assertNull(app(NotificationTarget::class)->resolve($former, ['target_type' => 'marketplace_operation_incident', 'target_id' => $incident->id]));
        $this->assertNotNull(app(NotificationTarget::class)->resolve($f['successor'], ['target_type' => 'marketplace_operation_incident', 'target_id' => $incident->id]));
        try {
            $service->acknowledgeIncident($former, $incident);
            $this->fail('Historical recipient must not acknowledge a reassigned incident.');
        } catch (ModelNotFoundException) {
        }
        $this->assertTrue($service->acknowledgeIncident($f['successor'], $incident)['acknowledged']);
        $this->assertTrue($service->acknowledgeIncident($f['successor'], $incident)['acknowledged']);
        $this->assertSame(1, $incident->recipients()->where('user_id', $f['successor']->id)->count());
        $this->assertSame($recipientHistory, $recipient->fresh()->getRawOriginal());
        $this->assertSame($historical, $incident->fresh()->getRawOriginal());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_mixed_return_document_is_not_partially_exposed_or_received(): void
    {
        $f = $this->fixture();
        $this->grant($f, CustomerReturnPermission::View->value, CustomerReturnPermission::Receive->value);
        $other = Product::factory()->create(['brand_id' => ProductBrand::factory()->create()->id]);
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'available_quantity' => 3, 'average_cost' => '100.0000']);
        $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, $f['platform']->id, null, now()->toDateString(), $f['owner']->employee->id, null,
            [new OrderItemData($f['product']->id, 1, '500.00'), new OrderItemData($other->id, 1, '400.00')], (string) Str::uuid()), $f['owner'])->load('fulfillment.items');
        $return = app(CustomerReturnService::class)->create(new CreateCustomerReturnData($order->id, $f['inventory']->warehouse_id,
            $order->fulfillment->items->map(fn ($item) => ['order_fulfillment_item_id' => $item->id, 'quantity' => 1, 'return_reason' => 'other'])->all(), (string) Str::uuid()), $f['owner']);
        $balances = ProductInventory::query()->orderBy('id')->get()->map->getRawOriginal()->all();
        $movementCount = StockMovement::query()->count();
        $this->assertFalse(app(CustomerReturnAuthorization::class)->allows($f['employee']->user, CustomerReturnPermission::View, $return));
        $this->assertFalse(app(CustomerReturnReadService::class)->query($f['employee']->user)->whereKey($return->id)->exists());
        try {
            app(CustomerReturnService::class)->receive($return, $f['employee']->user);
            $this->fail('Partial product responsibility cannot authorize whole-return receiving.');
        } catch (AuthorizationException) {
        }
        $this->assertSame($balances, ProductInventory::query()->orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertDatabaseCount('stock_movements', $movementCount);
    }

    public function test_recorded_renewed_qc_queue_and_direct_start_follow_current_responsibility(): void
    {
        $f = $this->fixture();
        $f['product']->update(['condition' => ProductCondition::Renewed]);
        $this->grant($f, QcPermission::View->value, QcPermission::Start->value);
        $receipt = PurchaseReceipt::factory()->create(['purchase_id' => $f['purchase']->id, 'warehouse_id' => $f['inventory']->warehouse_id]);
        $item = PurchaseReceiptItem::factory()->create(['purchase_receipt_id' => $receipt->id, 'purchase_item_id' => $f['purchase']->items()->sole()->id, 'product_id' => $f['product']->id]);
        $intake = QcRecordedStockIntake::query()->create([
            'purchase_receipt_item_id' => $item->id, 'product_id' => $f['product']->id, 'warehouse_id' => $f['inventory']->warehouse_id,
            'allocation_account_id' => app(InventoryAllocationService::class)->systemAccount()->id,
            'allocation_method' => 'system', 'accepted_quantity' => 1,
        ]);
        $queue = app(QcRecordedRenewedStockIntakeService::class);
        $this->assertTrue($queue->queueQuery($f['employee']->user)->whereKey($intake->id)->exists());
        $before = $f['inventory']->fresh()->getRawOriginal();
        $this->handover($f);
        $this->assertFalse($queue->queueQuery($f['employee']->user)->whereKey($intake->id)->exists());
        $this->assertTrue($queue->queueQuery($f['successor'])->whereKey($intake->id)->exists());
        try {
            $queue->findForStart($intake->id, $f['employee']->user);
            $this->fail('Ended responsibility must not open a recorded intake.');
        } catch (ModelNotFoundException) {
        }
        $this->assertSame($intake->id, $queue->findForStart($intake->id, $f['successor'])->id);
        $this->assertSame($before, $f['inventory']->fresh()->getRawOriginal());
        $this->assertSame(0, $intake->fresh()->started_quantity);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
