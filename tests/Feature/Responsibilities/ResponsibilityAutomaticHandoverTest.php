<?php

namespace Tests\Feature\Responsibilities;

use App\Actions\Employees\SetEmployeeStatus;
use App\DTOs\Responsibilities\TransferResponsibilityAssignmentData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\ProductCondition;
use App\Enums\QcPermission;
use App\Filament\Resources\Employees\Pages\EditEmployee;
use App\Filament\Resources\QcInspections\QcInspectionResource;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\EmployeePermissionOverride;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationEvent;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductInventory;
use App\Models\QcDevice;
use App\Models\QcInspection;
use App\Models\ResponsibilityAssignment;
use App\Models\Warehouse;
use App\Services\Authorization\QcAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Qc\QcInspectionService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use App\Services\Responsibilities\ResponsibilityStockReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ResponsibilityAutomaticHandoverTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    private function stockFixture(): array
    {
        $f = $this->responsibilityFoundation(10, 0);
        $source = app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        $account = app(InventoryAllocationService::class)->employeeAccount($f['employee']->id);
        $balance = InventoryAllocationBalance::query()->create(['account_id' => $account->id, 'product_inventory_id' => $f['inventory']->id, 'allocated_quantity' => 10, 'reserved_quantity' => 0]);
        $destination = $this->responsibilityUser(EmployeeRole::Staff);

        return $f + compact('source', 'account', 'balance', 'destination');
    }

    private function reassign(array $f, ?string $key = null)
    {
        return app(ResponsibilityAssignmentService::class)->transfer($f['source'], new TransferResponsibilityAssignmentData($f['destination']->employee->id, 'Confirmed responsibility handover', $key ?? (string) Str::uuid()), $f['owner']);
    }

    /** Existing historical overlaps are possible although new overlapping grants are blocked. */
    private function historicalOverlap(array $f, Employee $employee): void
    {
        $active = ResponsibilityAssignment::query()->active()->get();
        $state = $active->mapWithKeys(fn ($assignment) => [$assignment->id => $assignment->only(['status', 'ended_at', 'active_fingerprint'])]);
        $active->each(fn ($assignment) => $assignment->forceFill(['status' => 'transferred', 'ended_at' => now(), 'active_fingerprint' => null])->save());
        $this->grantInventoryResponsibility($employee, $f['inventory'], $f['owner']);
        $active->each(fn ($assignment) => $assignment->forceFill($state[$assignment->id])->save());
        $f['source']->refresh();
    }

    public function test_confirmed_reassignment_hands_over_company_and_marketplace_stock_once_without_requests(): void
    {
        $f = $this->stockFixture();
        $marketplace = Warehouse::factory()->create(['name' => 'Microless', 'status' => true, 'location_type' => 'marketplace_fulfilment', 'marketplace_platform_id' => $f['platform']->id]);
        $inventory = ProductInventory::factory()->create(['product_id' => $f['product']->id, 'warehouse_id' => $marketplace->id, 'available_quantity' => 2, 'reserved_quantity' => 0]);
        $balance = InventoryAllocationBalance::query()->create(['account_id' => $f['account']->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 2, 'reserved_quantity' => 0]);
        $physical = ProductInventory::query()->orderBy('id')->get()->toArray();
        $key = (string) Str::uuid();
        $successor = $this->reassign($f, $key);
        $this->assertSame($successor->id, $this->reassign($f, $key)->id);
        $this->assertSame(0, $f['balance']->fresh()->allocated_quantity);
        $this->assertSame(0, $balance->fresh()->allocated_quantity);
        $to = app(InventoryAllocationService::class)->employeeAccount($f['destination']->employee->id);
        $this->assertSame(12, (int) $to->balances()->sum('allocated_quantity'));
        $this->assertSame($physical, ProductInventory::query()->orderBy('id')->get()->toArray());
        $this->assertDatabaseCount('stock_requests', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(2, InventoryAllocationEvent::query()->where('event_type', 'responsibility_stock_reconciliation')->count());
        $this->assertSame(1, ActivityLog::query()->where('event', 'responsibility.handover_reviewed')->count());
        $this->assertDatabaseHas('responsibility_assignments', ['id' => $f['source']->id, 'employee_id' => $f['employee']->id, 'status' => 'transferred']);
        $different = $this->responsibilityUser(EmployeeRole::Staff);
        try {
            app(ResponsibilityAssignmentService::class)->transfer($f['source'], new TransferResponsibilityAssignmentData($different->employee->id, 'Changed retry destination', $key), $f['owner']);
            $this->fail('A retry key cannot silently select a different successor.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame(12, (int) $to->balances()->sum('allocated_quantity'));
    }

    public function test_ambiguous_successors_are_exceptions_without_splitting_or_guessing_stock(): void
    {
        $f = $this->stockFixture();
        $other = $this->responsibilityUser(EmployeeRole::Staff);
        $this->historicalOverlap($f, $other->employee);
        $this->historicalOverlap($f, $f['destination']->employee);
        $f['source']->forceFill(['status' => 'transferred', 'ended_at' => now(), 'active_fingerprint' => null])->save();
        DB::transaction(fn () => app(ResponsibilityStockReconciliationService::class)->handover($f['employee'], $f['owner'], 'Review existing historical successors', (string) Str::uuid(), $f['source']));
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        $audit = ActivityLog::query()->where('event', 'responsibility.handover_reviewed')->firstOrFail();
        $this->assertSame([$f['balance']->id], array_column($audit->properties['exceptions'], 'balance_id'));
        $this->assertSame('Multiple eligible successors require Owner selection', $audit->properties['exceptions'][0]['reasons'][0]);
        $this->assertDatabaseCount('inventory_allocation_events', 0);
    }

    public function test_reserved_row_remains_exception_while_other_eligible_stock_follows_scope(): void
    {
        $f = $this->stockFixture();
        $f['inventory']->update(['reserved_quantity' => 1]);
        $f['balance']->update(['reserved_quantity' => 1]);
        $product = Product::factory()->create(['brand_id' => $f['brand']->id]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'available_quantity' => 3, 'reserved_quantity' => 0]);
        $balance = InventoryAllocationBalance::query()->create(['account_id' => $f['account']->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 3, 'reserved_quantity' => 0]);
        $this->reassign($f);
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        $this->assertSame(1, $f['balance']->fresh()->reserved_quantity);
        $this->assertSame(0, $balance->fresh()->allocated_quantity);
        $this->assertSame(1, count(ActivityLog::query()->where('event', 'responsibility.handover_reviewed')->firstOrFail()->properties['exceptions']));
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
    }

    public function test_other_conditions_do_not_follow_a_narrow_assignment(): void
    {
        $f = $this->stockFixture();
        $f['product']->update(['condition' => ProductCondition::New]);
        $used = Product::factory()->create(['brand_id' => $f['brand']->id, 'condition' => ProductCondition::Used]);
        $inventory = ProductInventory::factory()->create(['product_id' => $used->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'available_quantity' => 1, 'reserved_quantity' => 0]);
        $balance = InventoryAllocationBalance::query()->create(['account_id' => $f['account']->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 1, 'reserved_quantity' => 0]);
        $f['source']->conditionScope()->create(['product_condition' => ProductCondition::New]);
        $this->reassign($f);
        $this->assertSame(0, $f['balance']->fresh()->allocated_quantity);
        $this->assertSame(1, $balance->fresh()->allocated_quantity);
        $this->assertSame(1, $inventory->fresh()->available_quantity);
    }

    public function test_deactivation_hands_over_only_uniquely_authorized_stock_and_keeps_access_revocation(): void
    {
        $f = $this->stockFixture();
        $this->historicalOverlap($f, $f['destination']->employee);
        $f['employee']->user->createToken('disposable-device');
        $this->actingAs($f['owner']);
        Livewire::test(EditEmployee::class, ['record' => $f['employee']->getRouteKey()])->set('data.status', false)->call('save')->assertHasNoFormErrors();
        $this->assertFalse($f['employee']->fresh()->status);
        $this->assertTrue($f['account']->fresh()->status);
        $this->assertSame(0, $f['balance']->fresh()->allocated_quantity);
        $this->assertSame(0, $f['employee']->user->tokens()->count());
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertDatabaseCount('stock_requests', 0);
    }

    public function test_continuing_holder_scope_is_not_silently_taken_by_an_overlapping_successor(): void
    {
        $f = $this->stockFixture();
        $this->historicalOverlap($f, $f['employee']);
        $this->historicalOverlap($f, $f['destination']->employee);
        $f['source']->forceFill(['status' => 'transferred', 'ended_at' => now(), 'active_fingerprint' => null])->save();
        DB::transaction(fn () => app(ResponsibilityStockReconciliationService::class)->handover($f['employee'], $f['owner'], 'Review continuing historical responsibility', (string) Str::uuid(), $f['source']));
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        $this->assertSame('Current holder still has matching responsibility', ActivityLog::query()->where('event', 'responsibility.handover_reviewed')->firstOrFail()->properties['exceptions'][0]['reasons'][0]);
    }

    public function test_all_warehouse_preview_does_not_create_missing_destination_accounts(): void
    {
        $f = $this->stockFixture();
        $this->historicalOverlap($f, $f['destination']->employee);
        $before = InventoryAllocationAccount::query()->count();
        $plan = app(ResponsibilityStockReconciliationService::class)->preview($f['employee']->id, $f['owner'], allWarehouses: true);
        $this->assertNull($plan[0]['destinations'][0]['account_id']);
        $this->assertSame($before, InventoryAllocationAccount::query()->count());
        $this->assertSame([], app(ResponsibilityStockReconciliationService::class)->suggestedTargets($plan));
    }

    public function test_responsible_successor_can_view_historical_qc_without_taking_technician_or_internal_access(): void
    {
        $f = $this->stockFixture();
        EmployeePermissionOverride::query()->create(['employee_id' => $f['destination']->employee->id, 'permission_key' => QcPermission::View->value, 'effect' => EmployeePermissionEffect::Allow, 'granted_by_user_id' => $f['owner']->id]);
        $serial = 'DISPOSABLE-'.Str::uuid();
        $device = QcDevice::query()->create(['reference' => 'QC-TEST-1', 'serial' => $serial, 'serial_key' => hash('sha256', $serial), 'product_id' => $f['product']->id]);
        $inspection = QcInspection::query()->create([
            'device_id' => $device->id, 'version' => 1, 'technician_user_id' => $f['owner']->id, 'warehouse_id' => $f['inventory']->warehouse_id,
            'status' => 'pending', 'idempotency_key' => (string) Str::uuid(), 'request_fingerprint' => hash('sha256', 'disposable-qc'),
            'product_snapshot' => [], 'original_configuration' => [], 'features' => [], 'internal_remarks' => 'PRIVATE-TECHNICIAN-REMARKS',
        ]);
        $otherProduct = Product::factory()->create(['brand_id' => ProductBrand::factory()->create()->id]);
        $otherSerial = 'DISPOSABLE-'.Str::uuid();
        $otherDevice = QcDevice::query()->create(['reference' => 'QC-TEST-2', 'serial' => $otherSerial, 'serial_key' => hash('sha256', $otherSerial), 'product_id' => $otherProduct->id]);
        $unrelated = $inspection->replicate();
        $unrelated->forceFill(['device_id' => $otherDevice->id, 'idempotency_key' => (string) Str::uuid()])->save();
        $authorization = app(QcAuthorization::class);
        $this->assertFalse($authorization->allows($f['destination'], QcPermission::View, $inspection));
        $this->withToken($f['destination']->createToken('Disposable scoped QC read')->plainTextToken);
        $this->getJson('/api/mobile/v1/workspace/qc/inspections/'.$inspection->id)->assertNotFound();
        $before = $inspection->fresh()->toArray();
        $this->reassign($f);
        $this->assertTrue($authorization->allows($f['destination'], QcPermission::View, $inspection));
        $this->assertFalse($authorization->allows($f['destination'], QcPermission::View, $unrelated));
        $this->assertSame([$inspection->id], app(QcInspectionService::class)->visible($f['destination'])->pluck('id')->all());
        $this->actingAs($f['destination']);
        $this->assertSame([$inspection->id], QcInspectionResource::getEloquentQuery()->pluck('qc_inspections.id')->all());
        Auth::forgetGuards();
        $this->getJson('/api/mobile/v1/workspace/qc/inspections/'.$inspection->id)->assertOk()->assertDontSee('PRIVATE-TECHNICIAN-REMARKS');
        $this->getJson('/api/mobile/v1/workspace/qc/inspections/'.$unrelated->id)->assertNotFound();
        $this->assertFalse($authorization->allows($f['destination'], QcPermission::Update, $inspection));
        $this->assertFalse($authorization->allows($f['destination'], QcPermission::ViewInternalEvidence, $inspection));
        $this->assertSame($before, $inspection->fresh()->toArray());
        $this->assertSame($f['owner']->id, $inspection->fresh()->technician_user_id);
    }

    public function test_permitted_non_owner_reassignment_does_not_gain_stock_transfer_authority(): void
    {
        $f = $this->stockFixture();
        $admin = $this->responsibilityUser(EmployeeRole::Admin);
        app(ResponsibilityAssignmentService::class)->transfer($f['source'], new TransferResponsibilityAssignmentData($f['destination']->employee->id, 'Permitted scope action retains stock authorization', (string) Str::uuid()), $admin);
        $this->assertSame(10, $f['balance']->fresh()->allocated_quantity);
        $this->assertDatabaseCount('inventory_allocation_events', 0);
        $this->assertSame('Owner with allocation-management permission must confirm stock handover.', ActivityLog::query()->where('event', 'responsibility.handover_reviewed')->firstOrFail()->properties['exceptions'][0]['reason']);
    }

    public static function oversizedCustodyCases(): array
    {
        return ['eligible custody' => [false], 'reserved custody' => [true]];
    }

    #[DataProvider('oversizedCustodyCases')]
    public function test_large_holder_deactivation_revokes_access_and_processes_bounded_stock_without_losing_exceptions(bool $reserved): void
    {
        $f = $this->stockFixture();
        $scope = $f['source']->only(['status', 'ended_at', 'active_fingerprint']);
        $f['source']->forceFill(['status' => 'transferred', 'ended_at' => now(), 'active_fingerprint' => null])->save();
        app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f, overrides: ['employeeId' => $f['destination']->employee->id]), $f['owner']);
        $f['source']->forceFill($scope)->save();
        if ($reserved) {
            $f['inventory']->update(['reserved_quantity' => 10]);
            $f['balance']->update(['reserved_quantity' => 10]);
        }
        foreach (Product::factory()->count(250)->create(['brand_id' => $f['brand']->id]) as $product) {
            $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'available_quantity' => 1, 'reserved_quantity' => $reserved ? 1 : 0]);
            InventoryAllocationBalance::query()->create(['account_id' => $f['account']->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 1, 'reserved_quantity' => $reserved ? 1 : 0]);
        }
        $physical = ProductInventory::query()->orderBy('id')->get(['id', 'available_quantity', 'reserved_quantity', 'average_cost'])->toArray();
        $accountsBeforePreview = InventoryAllocationAccount::query()->count();
        $this->assertCount(251, app(ResponsibilityStockReconciliationService::class)->assignmentPreview($f['source'], $f['owner']));
        $this->assertSame($accountsBeforePreview, InventoryAllocationAccount::query()->count());
        $f['employee']->user->createToken('disposable-large-holder');
        app(SetEmployeeStatus::class)->handle($f['employee'], false, $f['owner']);
        $this->assertFalse($f['employee']->fresh()->status);
        $this->assertSame(0, $f['employee']->user->tokens()->count());
        $this->assertSame($reserved ? 260 : 0, (int) $f['account']->balances()->sum('allocated_quantity'));
        $this->assertSame($reserved ? 260 : 0, (int) $f['account']->balances()->sum('reserved_quantity'));
        $this->assertSame($physical, ProductInventory::query()->orderBy('id')->get(['id', 'available_quantity', 'reserved_quantity', 'average_cost'])->toArray());
        $review = ActivityLog::query()->where('event', 'responsibility.handover_reviewed')->sole();
        $this->assertCount($reserved ? 0 : 251, $review->properties['transferred_rows']);
        $this->assertCount($reserved ? 251 : 0, $review->properties['exceptions']);
        $this->assertCount($reserved ? 0 : 2, $review->properties['reconciliation_audit_ids']);
        $status = ActivityLog::query()->where('event', 'employee.status_changed')->sole();
        $retry = DB::transaction(fn () => app(ResponsibilityStockReconciliationService::class)->handover($f['employee']->fresh(), $f['owner'], 'Confirmed employee deactivation', 'employee-status:'.$status->id));
        $this->assertSame($review->id, $retry->id);
        $this->assertSame($reserved ? 0 : 251, InventoryAllocationEvent::query()->where('event_type', 'responsibility_stock_reconciliation')->count());
        $this->assertDatabaseCount('stock_requests', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
