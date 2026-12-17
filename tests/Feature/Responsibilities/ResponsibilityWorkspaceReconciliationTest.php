<?php

namespace Tests\Feature\Responsibilities;

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Responsibilities\TransferResponsibilityAssignmentData;
use App\DTOs\StockRequests\CreateStockRequestData;
use App\DTOs\StockRequests\StockRequestItemData;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\ResponsibilityAssignmentStatus;
use App\Enums\StockRequestPurpose;
use App\Exceptions\ImmutableResponsibilityException;
use App\Filament\Pages\Inventory\StockAdjustments;
use App\Filament\Resources\Employees\Pages\EditEmployee;
use App\Filament\Resources\ResponsibilityAssignments\Pages\ListResponsibilityAssignments;
use App\Filament\Widgets\ResponsibilityWorkspaceOverview;
use App\Models\ActivityLog;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationEvent;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Inventory\InventoryAllocationBreakdownReadService;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\InventoryReadService;
use App\Services\Inventory\StockRequestExecutionService;
use App\Services\Inventory\StockRequestService;
use App\Services\Orders\OrderService;
use App\Services\Responsibilities\EmployeeStockOwnershipReadService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use App\Services\Responsibilities\ResponsibilityStockReconciliationService;
use App\Services\Responsibilities\ResponsibilityStockTransitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ResponsibilityWorkspaceReconciliationTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    private function fixture(): array
    {
        $f = $this->responsibilityFoundation(10, 0);
        $source = app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        $destination = $this->responsibilityUser(EmployeeRole::Staff);
        $successor = app(ResponsibilityAssignmentService::class)->transfer($source, new TransferResponsibilityAssignmentData($destination->employee->id, 'Scope changed before stock custody', (string) Str::uuid()), $f['owner']);
        $ledger = app(InventoryAllocationService::class);
        $from = $ledger->employeeAccount($f['employee']->id);
        $to = $ledger->employeeAccount($destination->employee->id);
        $balance = InventoryAllocationBalance::query()->create(['account_id' => $from->id, 'product_inventory_id' => $f['inventory']->id, 'allocated_quantity' => 10, 'reserved_quantity' => 0]);

        return $f + compact('source', 'successor', 'destination', 'from', 'to', 'balance');
    }

    public function test_ended_assignment_stock_reconciliation_is_atomic_audited_and_idempotent(): void
    {
        $f = $this->fixture();
        $beforeInventory = $f['inventory']->fresh()->toArray();
        $beforeAssignments = ResponsibilityAssignment::query()->orderBy('id')->get()->toArray();
        $service = app(ResponsibilityStockReconciliationService::class);
        $plan = $service->preview($f['employee']->id, $f['owner']);
        $this->assertSame([], $plan[0]['blocked']);
        $key = (string) Str::uuid();
        $targets = [$f['balance']->id => $f['destination']->employee->id];
        $audit = $service->reconcile($f['employee']->id, $targets, $plan, 'Owner reviewed remaining custody', $key, $f['owner']);
        $retry = $service->reconcile($f['employee']->id, $targets, $plan, 'Owner reviewed remaining custody', $key, $f['owner']);
        $this->assertSame($audit->id, $retry->id);
        $this->assertSame(0, $f['balance']->fresh()->allocated_quantity);
        $this->assertSame(10, (int) $f['to']->balances()->sum('allocated_quantity'));
        $this->assertSame($beforeInventory, $f['inventory']->fresh()->toArray());
        $this->assertSame($beforeAssignments, ResponsibilityAssignment::query()->orderBy('id')->get()->toArray());
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(1, InventoryAllocationEvent::query()->where('event_type', 'responsibility_stock_reconciliation')->count());
        $this->assertSame(1, ActivityLog::query()->where('event', 'responsibility.stock_reconciled')->count());
        $this->assertSame(10, $audit->properties['rows'][0]['destination_after']);
    }

    public function test_stale_destination_authority_blocks_all_rows_without_creating_any_transfer(): void
    {
        $f = $this->fixture();
        $service = app(ResponsibilityStockReconciliationService::class);
        $plan = $service->preview($f['employee']->id, $f['owner']);
        $f['successor']->forceFill(['status' => ResponsibilityAssignmentStatus::Inactive, 'ended_at' => now(), 'active_fingerprint' => null])->save();
        try {
            $service->reconcile($f['employee']->id, [$f['balance']->id => $f['destination']->employee->id], $plan, 'Reviewed before scope changed', (string) Str::uuid(), $f['owner']);
            $this->fail('Changed authority must block the operation.');
        } catch (ValidationException) {
            $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
            $this->assertDatabaseCount('inventory_allocation_events', 0);
        }
    }

    public function test_reservation_marketplace_and_qc_restrictions_are_not_reconciled(): void
    {
        $f = $this->fixture();
        $service = app(ResponsibilityStockReconciliationService::class);
        foreach ([['reserved_quantity' => 1], ['qc_pending_quantity' => 1], ['damaged_quantity' => 1], ['marketplace_non_sellable_quantity' => 1]] as $restriction) {
            $f['inventory']->update(['reserved_quantity' => 0, 'qc_pending_quantity' => 0, 'damaged_quantity' => 0, 'marketplace_non_sellable_quantity' => 0, ...$restriction]);
            $plan = $service->preview($f['employee']->id, $f['owner']);
            $this->assertNotEmpty($plan[0]['blocked']);
            try {
                $service->reconcile($f['employee']->id, [$f['balance']->id => $f['destination']->employee->id], $plan, 'Restricted fixture', (string) Str::uuid(), $f['owner']);
                $this->fail('Restricted stock must not move.');
            } catch (ValidationException) {
                $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
            }
        }
        $f['inventory']->update(['reserved_quantity' => 0, 'qc_pending_quantity' => 0, 'damaged_quantity' => 0, 'marketplace_non_sellable_quantity' => 0]);
        $f['inventory']->warehouse->update(['location_type' => 'marketplace_fulfilment', 'marketplace_platform_id' => $f['platform']->id]);
        $this->assertNotEmpty($service->preview($f['employee']->id, $f['owner'])[0]['blocked']);
        $this->assertDatabaseCount('inventory_allocation_events', 0);
    }

    public function test_changed_second_row_rolls_back_entire_reconciliation_and_never_repairs_ledger(): void
    {
        $f = $this->fixture();
        $product = Product::factory()->create(['brand_id' => $f['brand']->id]);
        $second = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'available_quantity' => 3, 'reserved_quantity' => 0]);
        $balance = InventoryAllocationBalance::query()->create(['account_id' => $f['from']->id, 'product_inventory_id' => $second->id, 'allocated_quantity' => 3, 'reserved_quantity' => 0]);
        $service = app(ResponsibilityStockReconciliationService::class);
        $plan = $service->preview($f['employee']->id, $f['owner']);
        $second->update(['available_quantity' => 2]);
        try {
            $service->reconcile($f['employee']->id, [$f['balance']->id => $f['destination']->employee->id, $balance->id => $f['destination']->employee->id], $plan, 'Atomic two row fixture', (string) Str::uuid(), $f['owner']);
            $this->fail('Stale second row must fail the whole batch.');
        } catch (ValidationException) {
            $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
            $this->assertSame(3, $balance->fresh()->allocated_quantity);
            $this->assertSame(2, $second->fresh()->available_quantity);
            $this->assertDatabaseCount('inventory_allocation_events', 0);
            $this->assertSame(0, ActivityLog::query()->where('event', 'responsibility.stock_reconciled')->count());
        }
    }

    public function test_reconciliation_rejects_employee_callers_and_idempotency_key_payload_changes(): void
    {
        $f = $this->fixture();
        $service = app(ResponsibilityStockReconciliationService::class);
        try {
            $service->preview($f['employee']->id, $f['employee']->user);
            $this->fail('Only Owner may review reconciliation.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $plan = $service->preview($f['employee']->id, $f['owner']);
        $key = (string) Str::uuid();
        $targets = [$f['balance']->id => $f['destination']->employee->id];
        $service->reconcile($f['employee']->id, $targets, $plan, 'Approved fixture reason', $key, $f['owner']);
        $this->expectException(HttpException::class);
        $service->reconcile($f['employee']->id, $targets, $plan, 'Changed retry reason', $key, $f['owner']);
    }

    public function test_bulk_scope_reassignment_rolls_back_when_any_selected_assignment_is_inactive(): void
    {
        $f = $this->fixture();
        $third = $this->responsibilityUser(EmployeeRole::Staff);
        $service = app(ResponsibilityStockTransitionService::class);
        try {
            $service->transferBatch(collect([$f['successor'], $f['source']]), $third->employee->id, 'Atomic scope-only batch', (string) Str::uuid(), [], $f['owner'], false);
            $this->fail('An inactive assignment must block the whole batch.');
        } catch (ImmutableResponsibilityException|ValidationException) {
            $this->assertSame(ResponsibilityAssignmentStatus::Active, $f['successor']->fresh()->status);
            $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        }
    }

    public function test_grouped_workspace_preserves_existing_actions_visibility_and_filters(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        Livewire::test(ListResponsibilityAssignments::class)->assertSuccessful()
            ->assertCanSeeTableRecords([$f['successor']])->assertTableActionExists('changeScope', null, $f['successor'])
            ->assertTableBulkActionExists('deactivateSelected')->assertTableBulkActionExists('reassignSelected')
            ->searchTable($f['destination']->employee->name)->assertCanSeeTableRecords([$f['successor']]);
        Livewire::test(ResponsibilityWorkspaceOverview::class)->assertSuccessful()->assertSee('Stock Under Scope')->assertSee('Total Assignments');
        Livewire::test(ListResponsibilityAssignments::class)->mountAction('reconcileStock')->assertActionMounted('reconcileStock');
        Livewire::test(ListResponsibilityAssignments::class)->mountTableBulkAction('reassignSelected', [$f['successor']])->assertTableBulkActionMounted('reassignSelected');
    }

    public function test_handover_review_displays_product_name_and_sku_without_changing_the_plan_or_stock(): void
    {
        $f = $this->fixture();
        $f['product']->update(['name' => 'Disposable Dell Latitude 7420 16GB 512GB']);
        // Reproduce a historical overlap using valid assignment fingerprints,
        // as in the existing automatic handover regression fixtures.
        $successor = $f['successor']->refresh();
        $activeState = $successor->only(['status', 'ended_at', 'active_fingerprint']);
        $successor->forceFill(['status' => ResponsibilityAssignmentStatus::Transferred, 'ended_at' => now(), 'active_fingerprint' => null])->save();
        $this->grantInventoryResponsibility($f['employee'], $f['inventory'], $f['owner']);
        $successor->forceFill($activeState)->save();
        $service = app(ResponsibilityStockReconciliationService::class);
        $plan = $service->preview($f['employee']->id, $f['owner'], allWarehouses: true);
        $this->assertTrue($plan[0]['source_still_authorized']);
        $this->assertSame([], $plan[0]['blocked']);
        $physical = $f['inventory']->fresh()->toArray();
        $this->actingAs($f['owner']);
        $component = Livewire::test(ListResponsibilityAssignments::class)->mountAction('reconcileStock')
            ->set('mountedActions.0.data.employee_id', $f['employee']->id)
            ->assertMountedActionModalSee($f['product']->name)
            ->assertMountedActionModalSee($f['product']->sku)
            ->assertMountedActionModalSee($f['product']->name.' - '.$f['product']->sku.' - '.$f['inventory']->warehouse->name.' - 10 units - Current holder still has scope');
        $this->assertSame($plan, $component->get('mountedActions.0.data.stock_plan'));
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        $this->assertSame($physical, $f['inventory']->fresh()->toArray());
        $this->assertDatabaseCount('inventory_allocation_events', 0);
    }

    public function test_pending_stock_request_sources_block_reconciliation_without_reexecuting_requests(): void
    {
        $f = $this->fixture();
        $request = app(StockRequestService::class)->create(new CreateStockRequestData(
            StockRequestPurpose::PermanentTransfer, null,
            [new StockRequestItemData($f['inventory']->id, 1, [['account_id' => $f['from']->id, 'quantity' => 1]])],
            'Pending source obligation fixture', (string) Str::uuid(),
        ), $f['owner']);
        $plan = app(ResponsibilityStockReconciliationService::class)->preview($f['employee']->id, $f['owner']);
        $this->assertContains('Outstanding Stock Request '.$request->reference, $plan[0]['blocked']);
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        $this->assertDatabaseCount('stock_request_executions', 0);
    }

    public function test_bulk_scope_reassignment_and_retry_use_existing_successors_once_without_stock_movement(): void
    {
        $f = $this->fixture();
        $third = $this->responsibilityUser(EmployeeRole::Staff);
        $key = (string) Str::uuid();
        $service = app(ResponsibilityStockTransitionService::class);
        $first = $service->transferBatch(collect([$f['successor']]), $third->employee->id, 'Reviewed bulk scope-only fixture', $key, [], $f['owner'], false);
        $again = $service->transferBatch(collect([$f['successor']]), $third->employee->id, 'Reviewed bulk scope-only fixture', $key, [], $f['owner'], false);
        $this->assertSame($first->sole()->id, $again->sole()->id);
        $this->assertSame($third->employee->id, $first->sole()->employee_id);
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_second_ledger_failure_rolls_back_the_first_transfer_and_its_audit(): void
    {
        $f = $this->fixture();
        $product = Product::factory()->create(['brand_id' => $f['brand']->id]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'available_quantity' => 2, 'reserved_quantity' => 0]);
        $second = InventoryAllocationBalance::query()->create(['account_id' => $f['from']->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 2, 'reserved_quantity' => 0]);
        $service = app(ResponsibilityStockReconciliationService::class);
        $plan = $service->preview($f['employee']->id, $f['owner']);
        $realLedger = app(InventoryAllocationService::class);
        $calls = 0;
        $this->partialMock(InventoryAllocationService::class, function ($mock) use ($realLedger, &$calls): void {
            $mock->shouldReceive('transferExact')->twice()->andReturnUsing(function (...$arguments) use ($realLedger, &$calls) {
                if (++$calls === 2) {
                    throw new \RuntimeException('Disposable second ledger failure');
                }

                return $realLedger->transferExact(...$arguments);
            });
        });
        try {
            $service->reconcile($f['employee']->id, [$f['balance']->id => $f['destination']->employee->id, $second->id => $f['destination']->employee->id], $plan, 'Rollback after first transfer fixture', (string) Str::uuid(), $f['owner']);
            $this->fail('Second ledger failure must roll back all lines.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Disposable second ledger failure', $error->getMessage());
            $this->assertSame(2, $calls);
            $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
            $this->assertSame(2, $second->fresh()->allocated_quantity);
            $this->assertSame(0, (int) $f['to']->balances()->sum('allocated_quantity'));
            $this->assertDatabaseCount('inventory_allocation_events', 0);
            $this->assertSame(0, ActivityLog::query()->where('event', 'responsibility.stock_reconciled')->count());
        }
    }

    public function test_pending_recorded_order_source_is_blocked_without_rewriting_historical_orders(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, '2026-12-01', $f['employee']->id, 'Recorded source fixture',
            [new OrderItemData($f['product']->id, 1, '150.00')], (string) Str::uuid(),
        ), $f['owner']);
        $item = $order->items()->firstOrFail();
        $item->forceFill(['stock_source_snapshot' => ['accounts' => [$f['from']->id => 1]]])->save();
        $beforeOrder = $order->fresh()->toArray();
        $beforeItem = $item->fresh()->toArray();
        $plan = app(ResponsibilityStockReconciliationService::class)->preview($f['employee']->id, $f['owner']);
        $this->assertContains('Pending recorded Order source '.$order->reference, $plan[0]['blocked']);
        $this->assertSame($beforeOrder, $order->fresh()->toArray());
        $this->assertSame($beforeItem, $item->fresh()->toArray());
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
    }

    public function test_bulk_scope_and_stock_handoff_uses_each_exact_brand_once_and_retries_safely(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $assignments = app(ResponsibilityAssignmentService::class);
        $first = $assignments->create($this->assignmentData($f), $f['owner']);
        $otherBrand = ProductBrand::factory()->create();
        $product = Product::factory()->create(['brand_id' => $otherBrand->id]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'available_quantity' => 2, 'reserved_quantity' => 0]);
        $second = $assignments->create($this->assignmentData($f, overrides: ['brandId' => $otherBrand->id]), $f['owner']);
        $ledger = app(InventoryAllocationService::class);
        $from = $ledger->employeeAccount($f['employee']->id);
        foreach ([[$f['inventory'], 10], [$inventory, 2]] as [$stock, $quantity]) {
            InventoryAllocationBalance::query()->create(['account_id' => $from->id, 'product_inventory_id' => $stock->id, 'allocated_quantity' => $quantity, 'reserved_quantity' => 0]);
        }
        $destination = $this->responsibilityUser(EmployeeRole::Staff);
        $service = app(ResponsibilityStockTransitionService::class);
        $plans = [$first->id => $service->preview($first, $f['owner']), $second->id => $service->preview($second, $f['owner'])];
        $key = (string) Str::uuid();
        $sources = collect([$first, $second]);
        $created = $service->transferBatch($sources, $destination->employee->id, 'Reviewed two brand handoff', $key, $plans, $f['owner']);
        $retry = $service->transferBatch($sources, $destination->employee->id, 'Reviewed two brand handoff', $key, $plans, $f['owner']);
        $this->assertSame($created->pluck('id')->all(), $retry->pluck('id')->all());
        $this->assertSame(0, (int) $from->balances()->sum('allocated_quantity'));
        $this->assertSame(12, (int) $ledger->employeeAccount($destination->employee->id)->balances()->sum('allocated_quantity'));
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(2, $inventory->fresh()->available_quantity);
        $this->assertSame(2, InventoryAllocationEvent::query()->where('event_type', 'responsibility_stock_transfer')->count());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_inactive_employee_custody_remains_visible_and_can_be_reconciled_without_reactivation(): void
    {
        $f = $this->fixture();
        // Historical inactive custody predating automatic handover.
        $f['employee']->forceFill(['status' => false])->save();
        $this->assertFalse($f['employee']->fresh()->status);
        $this->assertTrue($f['from']->fresh()->status);
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        $service = app(ResponsibilityStockReconciliationService::class);
        $plan = $service->preview($f['employee']->id, $f['owner']);
        $this->assertFalse($plan[0]['source_employee_active']);
        $this->assertSame([], $plan[0]['blocked']);
        $summary = app(EmployeeStockOwnershipReadService::class)->inactiveHolders($f['owner']);
        $this->assertSame(10, collect($summary)->firstWhere('employee_id', $f['employee']->id)['allocated']);
        $this->actingAs($f['owner']);
        Livewire::test(ResponsibilityWorkspaceOverview::class)->assertSuccessful()->assertSee('Inactive employees still hold recorded stock')->assertSee($f['employee']->name);
        $this->assertNull(app(EmployeeStockOwnershipReadService::class)->summary($f['employee'], $f['destination']));
        $this->assertSame([], app(EmployeeStockOwnershipReadService::class)->inactiveHolders($f['destination']));
        $service->reconcile($f['employee']->id, [$f['balance']->id => $f['destination']->employee->id], $plan, 'Explicit inactive holder custody review', (string) Str::uuid(), $f['owner']);
        $this->assertFalse($f['employee']->fresh()->status);
        $this->assertSame(0, $f['balance']->fresh()->allocated_quantity);
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
    }

    public function test_employee_edit_warns_before_deactivation_without_changing_employee_or_custody(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        Livewire::test(EditEmployee::class, ['record' => $f['employee']->getRouteKey()])
            ->set('data.status', false)->assertSee('Outstanding custody: 10 allocated')->assertSee('eligible stock follows its unique current responsible employee', escape: false);
        $this->assertTrue($f['employee']->fresh()->status);
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_inactive_employee_and_account_labels_match_product_inventory_and_adjustment_reads(): void
    {
        $f = $this->fixture();
        // Historical inactive custody predating automatic handover.
        $f['employee']->forceFill(['status' => false])->save();
        $f['from']->update(['status' => false]);
        $this->actingAs($f['owner']);
        $details = app(InventoryAllocationBreakdownReadService::class)->forInventory($f['owner'], $f['inventory']);
        $label = $details['lines']->firstWhere('allocated', 10)['label'];
        $this->assertStringContainsString('(Inactive)', $label);
        $this->assertStringContainsString('(Account inactive)', $label);
        $this->assertTrue($details['reconciled']);
        $this->assertSame(10, app(InventoryReadService::class)->inventories($f['owner'])->findOrFail($f['inventory']->id)->available_quantity);
        $component = Livewire::test(StockAdjustments::class)->assertSuccessful();
        $row = $component->instance()->rows()->getCollection()->firstWhere('id', $f['inventory']->id);
        $gridLabel = app(InventoryAllocationBreakdownReadService::class)->accountLabelForAccount($f['from']->fresh()->load('employee'), includeEmployeeCode: false);
        $this->assertStringContainsString('(Inactive)', $gridLabel);
        $this->assertStringContainsString('(Account inactive)', $gridLabel);
        $this->assertContains($gridLabel.' (10)', $row->holder_labels);
        $this->assertSame($gridLabel, $component->instance()->filterOptions()['holders'][$f['from']->id]);
        $this->assertArrayNotHasKey($f['from']->id, $component->instance()->stockAdjustmentHolderOptions($f['inventory'], 'saleable_decrease'));
        $plan = app(ResponsibilityStockReconciliationService::class)->preview($f['employee']->id, $f['owner']);
        $this->assertContains('Inactive source account', $plan[0]['blocked']);
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
    }

    public function test_existing_owner_approved_request_moves_inactive_holder_marketplace_custody_once(): void
    {
        $f = $this->fixture();
        $f['inventory']->warehouse->update(['location_type' => 'marketplace_fulfilment', 'marketplace_platform_id' => $f['platform']->id]);
        // Historical inactive custody predating automatic handover.
        $f['employee']->forceFill(['status' => false])->save();
        $request = app(StockRequestService::class)->create(new CreateStockRequestData(
            StockRequestPurpose::PermanentTransfer, null,
            [new StockRequestItemData($f['inventory']->id, 2, [['account_id' => $f['from']->id, 'quantity' => 2]])],
            'Disposable approved marketplace custody route', (string) Str::uuid(),
        ), $f['destination']);
        $key = (string) Str::uuid();
        $service = app(StockRequestExecutionService::class);
        $first = $service->approveAndTransfer($request, $key, $f['owner']);
        $retry = $service->approveAndTransfer($request->fresh(), $key, $f['owner']);
        $this->assertSame($first->id, $retry->id);
        $this->assertSame(8, $f['balance']->fresh()->allocated_quantity);
        $this->assertSame(2, (int) $f['to']->balances()->sum('allocated_quantity'));
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertFalse($f['employee']->fresh()->status);
        $this->assertDatabaseCount('stock_request_executions', 1);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_responsibility_kpi_does_not_expose_physical_stock_without_inventory_view_permission(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['destination']);
        $this->assertFalse(app(InventoryAuthorization::class)->allows($f['destination'], InventoryPermission::View));
        $widget = Livewire::test(ResponsibilityWorkspaceOverview::class)->assertSuccessful();
        $this->assertSame('Restricted', collect($widget->instance()->overviewStats())->last()->getValue());
        $this->assertSame([], $widget->instance()->inactiveStockHolders());
    }

    public function test_reconciliation_form_keeps_stale_review_open_with_a_meaningful_explanation(): void
    {
        $f = $this->fixture();
        $plan = app(ResponsibilityStockReconciliationService::class)->preview($f['employee']->id, $f['owner']);
        $f['inventory']->update(['available_quantity' => 9]);
        $this->actingAs($f['owner']);
        Livewire::test(ListResponsibilityAssignments::class)->callAction('reconcileStock', data: [
            'employee_id' => $f['employee']->id, 'stock_plan' => $plan,
            'rows' => [['balance_id' => $f['balance']->id, 'employee_id' => $f['destination']->employee->id]],
            'reason' => 'Reviewed stock changed during confirmation', 'operation_key' => (string) Str::uuid(), 'reviewed' => true,
        ])->assertHasActionErrors(['reconciliation'])->assertActionMounted('reconcileStock')
            ->assertNotified('Stock reconciliation was not applied');
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        $this->assertDatabaseCount('inventory_allocation_events', 0);
    }
}
