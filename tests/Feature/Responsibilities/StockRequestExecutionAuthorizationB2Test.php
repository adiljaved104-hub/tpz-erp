<?php

namespace Tests\Feature\Responsibilities;

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Responsibilities\DeactivateResponsibilityAssignmentData;
use App\DTOs\StockRequests\CreateStockRequestData;
use App\DTOs\StockRequests\StockRequestItemData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\StockRequestPurpose;
use App\Enums\StockRequestSourceStatus;
use App\Models\InventoryAllocationBalance;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\StockRequest;
use App\Models\User;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\StockRequestApprovalService;
use App\Services\Inventory\StockRequestExecutionService;
use App\Services\Inventory\StockRequestService;
use App\Services\Orders\OrderService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class StockRequestExecutionAuthorizationB2Test extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    private function fixture(): array
    {
        $f = $this->responsibilityFoundation(8);
        $f['actor'] = $f['employee']->user;
        $f['second'] = ProductInventory::factory()->create([
            'product_id' => Product::factory()->create(['brand_id' => ProductBrand::factory()->create()->id])->id,
            'warehouse_id' => $f['inventory']->warehouse_id, 'available_quantity' => 8, 'reserved_quantity' => 0,
        ]);
        $f['holder'] = $this->responsibilityUser(EmployeeRole::Staff);
        foreach ([InventoryPermission::ViewStockRequests, InventoryPermission::ExecuteStockRequests, InventoryPermission::DecideOwnStockRequestSources] as $permission) {
            $this->permission($f, $f['actor'], $permission, EmployeePermissionEffect::Allow);
        }
        $this->grantInventoryResponsibility($f['employee'], $f['inventory'], $f['owner']);
        $ledger = app(InventoryAllocationService::class);
        foreach ([$f['inventory'], $f['second']] as $inventory) {
            $ledger->ensureShadowCoverage($inventory, $f['owner']);
        }
        $f['actorAccount'] = $ledger->employeeAccount($f['employee']->id);
        $f['holderAccount'] = $ledger->employeeAccount($f['holder']->employee->id);
        $ledger->reconcile($f['inventory'], $f['actorAccount'], 3, $f['owner'], 'Synthetic execution source one');
        $ledger->reconcile($f['second'], $f['holderAccount'], 3, $f['owner'], 'Synthetic execution source two');

        return $f;
    }

    private function permission(array $f, User $user, InventoryPermission $permission, EmployeePermissionEffect $effect): void
    {
        app(EmployeePermissionOverrideService::class)->change($user->employee, $permission->value, $effect, 'Synthetic execution authorization', $f['owner']);
    }

    private function request(array $f, ?User $requester = null): StockRequest
    {
        return app(StockRequestService::class)->create(new CreateStockRequestData(StockRequestPurpose::PermanentTransfer, null,
            [new StockRequestItemData($f['inventory']->id, 2), new StockRequestItemData($f['second']->id, 2)],
            'Synthetic mixed responsibility request', (string) Str::uuid()), $requester ?? $f['owner']);
    }

    private function approve(StockRequest $request, User $actor): void
    {
        foreach ($request->sourceLines()->get() as $line) {
            app(StockRequestApprovalService::class)->decide($line, StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $actor);
        }
        $request->refresh();
    }

    private function endScope(User $user, ProductInventory $inventory, User $owner): void
    {
        $assignment = ResponsibilityAssignment::query()->active()->where('employee_id', $user->employee->id)
            ->whereHas('productScope', fn ($q) => $q->where('product_id', $inventory->product_id))->sole();
        app(ResponsibilityAssignmentService::class)->deactivate($assignment,
            new DeactivateResponsibilityAssignmentData('Synthetic scope ended before outstanding execution'), $owner);
    }

    private function snapshot(): array
    {
        return collect(['product_inventories', 'inventory_allocation_balances', 'inventory_allocation_events', 'stock_movements',
            'stock_request_executions', 'stock_request_execution_lines', 'stock_request_source_lines', 'stock_request_source_approval_events'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()])->all();
    }

    public function test_partial_source_holder_with_execute_grant_cannot_execute_or_obtain_whole_summary(): void
    {
        $f = $this->fixture();
        $request = $this->request($f);
        $this->approve($request, $f['owner']);
        $reads = app(StockRequestService::class);
        $service = app(StockRequestExecutionService::class);
        $this->assertTrue($reads->canView($f['actor'], $request));
        $this->assertCount(1, $reads->visibleItems($f['actor'], $request));
        $this->assertFalse($service->canExecute($f['actor'], $request));
        $before = $this->snapshot();
        // A cached partial relation must not masquerade as the complete request.
        $request->setRelation('items', $request->items()->where('product_inventory_id', $f['inventory']->id)->get());
        foreach (['execute', 'summary'] as $operation) {
            try {
                $this->actingAs($f['actor']);
                $operation === 'execute' ? $service->execute($request, (string) Str::uuid(), $f['actor']) : $service->summary($request);
                $this->fail('Partial visibility authorized a whole-request operation.');
            } catch (AuthorizationException) {
                $this->assertSame($before, $this->snapshot());
            }
        }
    }

    public function test_complete_scope_and_valid_explicit_approvals_execute_without_unrestricted_consumption(): void
    {
        $f = $this->fixture();
        $request = $this->request($f);
        $this->approve($request, $f['owner']);
        $before = $this->snapshot();
        $this->grantInventoryResponsibility($f['employee'], $f['second'], $f['owner']);
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(app(InventoryAllocationService::class)->canConsumeFromAccount($f['actor'], $f['holderAccount'], $f['second']));
        $service = app(StockRequestExecutionService::class);
        $this->assertTrue($service->canExecute($f['actor'], $request));
        $physical = DB::table('product_inventories')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $key = (string) Str::uuid();
        $first = $service->execute($request, $key, $f['actor']);
        $this->assertCount(2, $first->lines);
        $this->assertSame($first->id, $service->execute($request->refresh(), $key, $f['actor'])->id);
        $this->assertSame($physical, DB::table('product_inventories')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertDatabaseCount('stock_request_execution_lines', 2);
        $this->assertSame(1, InventoryAllocationBalance::query()->where('account_id', $f['holderAccount']->id)->sole()->allocated_quantity);
    }

    public function test_completed_execution_retries_are_denied_after_actor_loses_one_scope(): void
    {
        $f = $this->fixture();
        $request = $this->request($f);
        $this->approve($request, $f['owner']);
        $this->grantInventoryResponsibility($f['employee'], $f['second'], $f['owner']);
        $service = app(StockRequestExecutionService::class);
        $key = (string) Str::uuid();
        $execution = $service->execute($request, $key, $f['owner']);
        $this->assertCount(2, $service->execute($request->refresh(), $key, $f['actor'])->lines);
        $this->endScope($f['actor'], $f['second'], $f['owner']);
        $this->assertTrue(app(StockRequestService::class)->canView($f['actor'], $request));
        $before = $this->snapshot();
        foreach ([$key, (string) Str::uuid()] as $retry) {
            try {
                $service->execute($request, $retry, $f['actor']);
                $this->fail('A partial actor received a completed execution.');
            } catch (AuthorizationException) {
                $this->assertSame($before, $this->snapshot());
            }
        }
        $this->assertSame($execution->id, $service->execute($request, $key, $f['owner'])->id);
    }

    public function test_stale_source_approval_blocks_generic_execution_but_owner_can_explicitly_override(): void
    {
        $f = $this->fixture();
        $this->grantInventoryResponsibility($f['holder']->employee, $f['second'], $f['owner']);
        $request = $this->request($f);
        $lineOne = $request->sourceLines()->where('inventory_allocation_account_id', $f['actorAccount']->id)->sole();
        $lineTwo = $request->sourceLines()->where('inventory_allocation_account_id', $f['holderAccount']->id)->sole();
        app(StockRequestApprovalService::class)->decide($lineOne, StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $f['actor']);
        app(StockRequestApprovalService::class)->decide($lineTwo, StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $f['holder']);
        $this->endScope($f['holder'], $f['second'], $f['owner']);
        $before = $this->snapshot();
        $service = app(StockRequestExecutionService::class);
        try {
            $service->execute($request->refresh(), (string) Str::uuid(), $f['owner']);
            $this->fail('Ended source-holder authority was accepted.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
        $key = (string) Str::uuid();
        $execution = $service->approveAndTransfer($request->refresh(), $key, $f['owner'], []);
        $this->assertCount(2, $execution->lines);
        $this->assertSame($before['stock_request_source_approval_events'], $this->snapshot()['stock_request_source_approval_events']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'stock_request.execution_owner_override', 'subject_id' => $request->id]);
        $after = $this->snapshot();
        $this->assertSame($execution->id, $service->approveAndTransfer($request->refresh(), $key, $f['owner'], [])->id);
        $this->assertSame($after, $this->snapshot());
    }

    public function test_permission_revocation_invalidates_outstanding_holder_approval_without_rewriting_it(): void
    {
        $f = $this->fixture();
        $request = $this->request($f);
        foreach ($request->sourceLines()->get() as $line) {
            $actor = $line->inventory_allocation_account_id === $f['actorAccount']->id ? $f['actor'] : $f['owner'];
            app(StockRequestApprovalService::class)->decide($line, StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $actor);
        }
        $this->permission($f, $f['actor'], InventoryPermission::DecideOwnStockRequestSources, EmployeePermissionEffect::Deny);
        $before = $this->snapshot();
        try {
            app(StockRequestExecutionService::class)->execute($request->refresh(), (string) Str::uuid(), $f['owner']);
            $this->fail('Revoked approval permission was accepted.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_partial_requester_coverage_blocks_even_explicit_owner_transfer(): void
    {
        $f = $this->fixture();
        $ledger = app(InventoryAllocationService::class);
        DB::transaction(fn () => $ledger->transferExact($f['inventory'], $f['actorAccount'], $ledger->systemAccount(), 3, $f['owner'], $f['inventory'], 'synthetic_source'));
        $this->permission($f, $f['actor'], InventoryPermission::CreateStockRequests, EmployeePermissionEffect::Allow);
        $this->grantInventoryResponsibility($f['employee'], $f['second'], $f['owner']);
        $request = $this->request($f, $f['actor']);
        $this->approve($request, $f['owner']);
        $this->endScope($f['actor'], $f['second'], $f['owner']);
        $before = $this->snapshot();
        foreach (['execute', 'approveAndTransfer'] as $method) {
            try {
                app(StockRequestExecutionService::class)->{$method}($request->refresh(), (string) Str::uuid(), $f['owner']);
                $this->fail('Partial requester scope was accepted.');
            } catch (ValidationException) {
                $this->assertSame($before, $this->snapshot());
            }
        }
    }

    public function test_cross_request_execution_key_cannot_return_or_mutate_another_request(): void
    {
        $f = $this->fixture();
        $first = $this->request($f);
        $this->approve($first, $f['owner']);
        $key = (string) Str::uuid();
        app(StockRequestExecutionService::class)->execute($first, $key, $f['owner']);
        $second = $this->request($f);
        $this->approve($second, $f['owner']);
        $before = $this->snapshot();
        try {
            app(StockRequestExecutionService::class)->execute($second, $key, $f['owner']);
            $this->fail('Cross-request execution key was accepted.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_consumed_approval_history_is_skipped_during_later_partial_execution(): void
    {
        $f = $this->fixture();
        $request = $this->request($f);
        $first = $request->sourceLines()->where('inventory_allocation_account_id', $f['actorAccount']->id)->sole();
        $second = $request->sourceLines()->where('inventory_allocation_account_id', $f['holderAccount']->id)->sole();
        $approvals = app(StockRequestApprovalService::class);
        $approvals->decide($first, StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $f['actor'], 1);
        $approvals->decide($second, StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $f['owner']);
        $service = app(StockRequestExecutionService::class);
        $service->approveAndTransfer($request->refresh(), (string) Str::uuid(), $f['owner'], []);
        $this->assertSame(1, (int) $first->fresh()->transferred_quantity);
        $history = $first->approvalEvents()->sole()->getRawOriginal();
        $this->endScope($f['actor'], $f['inventory'], $f['owner']);
        $execution = $service->approveAndTransfer($request->refresh(), (string) Str::uuid(), $f['owner'], [$first->id => 1]);
        $this->assertSame(4, (int) $execution->lines->sum('quantity'));
        $this->assertSame($history, $first->approvalEvents()->oldest('id')->first()->getRawOriginal());
        $this->assertDatabaseMissing('activity_logs', ['event' => 'stock_request.execution_owner_override', 'subject_id' => $request->id]);
    }

    public function test_stale_for_order_approval_does_not_create_reservations_or_change_the_order(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, today()->toDateString(), $f['owner']->employee->id, null,
            [new OrderItemData($f['inventory']->product_id, 2, '100.00')], (string) Str::uuid(),
        ), $f['owner']);
        $request = app(StockRequestService::class)->create(new CreateStockRequestData(StockRequestPurpose::ForOrder, $order->id,
            [new StockRequestItemData($f['inventory']->id, 2)], 'Synthetic order source review', (string) Str::uuid()), $f['owner']);
        app(StockRequestApprovalService::class)->decide($request->sourceLines()->sole(), StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $f['actor']);
        $this->endScope($f['actor'], $f['inventory'], $f['owner']);
        $before = $this->snapshot();
        $orderBefore = $order->fresh()->getRawOriginal();
        try {
            app(StockRequestExecutionService::class)->execute($request->refresh(), (string) Str::uuid(), $f['owner']);
            $this->fail('Stale order source approval was accepted.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
            $this->assertSame($orderBefore, $order->fresh()->getRawOriginal());
            $this->assertDatabaseCount('inventory_reservations', 0);
        }
    }
}
