<?php

namespace Tests\Feature\Navigation;

use App\Actions\Purchases\ApprovePurchase;
use App\Actions\Purchases\CreatePurchase;
use App\DTOs\Purchases\ApprovePurchaseData;
use App\DTOs\Purchases\CreatePurchaseData;
use App\DTOs\Purchases\PurchaseItemData;
use App\Enums\AccountingPermission;
use App\Enums\DamagedStockPermission;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\ExpensePermission;
use App\Enums\ProductPermission;
use App\Enums\QcPermission;
use App\Filament\Pages\Finance\AccountingHome;
use App\Filament\Pages\Inventory\DamagedItems;
use App\Livewire\OperationalResourceTable;
use App\Livewire\Workspaces\EmbeddedAccountingGeneralLedger;
use App\Livewire\Workspaces\EmbeddedAccountingHome;
use App\Livewire\Workspaces\EmbeddedCompOff;
use App\Livewire\Workspaces\EmbeddedDamagedItems;
use App\Livewire\Workspaces\EmbeddedQcPending;
use App\Livewire\Workspaces\EmbeddedRenewedQcWorkQueue;
use App\Livewire\Workspaces\EmbeddedWorkSchedules;
use App\Livewire\Workspaces\Records\EmbeddedCreateExpense;
use App\Livewire\Workspaces\Records\EmbeddedCreatePurchase;
use App\Livewire\Workspaces\Records\EmbeddedEditProduct;
use App\Livewire\Workspaces\Records\EmbeddedEditQcInspection;
use App\Livewire\Workspaces\Records\EmbeddedReceivePurchase;
use App\Models\Employee;
use App\Models\EmployeePermissionOverride;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\ResponsibilityAssignmentBrand;
use App\Models\StockMovement;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\DefaultWarehouseService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Navigation\WorkspaceRecordPreviewService;
use App\Services\Qc\QcInspectionService;
use Filament\Facades\Filament;
use Filament\Tables\Columns\SelectColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WorkspaceB7AdaptersTest extends TestCase
{
    use RefreshDatabase;

    public function test_audited_module_tables_render_existing_filters_and_no_direct_generic_mutations(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        foreach (['purchases', 'products', 'marketplace-removals', 'safet-claims', 'warranty-repairs', 'internal-repairs', 'employees', 'teams', 'quotations', 'expenses', 'complaints', 'tax-invoices', 'components', 'stock-movements'] as $module) {
            Livewire::test(OperationalResourceTable::class, ['module' => $module])
                ->assertOk()->assertTableActionDoesNotExist('delete');
        }
        $complaints = Livewire::test(OperationalResourceTable::class, ['module' => 'complaints']);
        $this->assertInstanceOf(SelectColumn::class,
            $complaints->instance()->getTable()->getColumn('assigned_to_user_id'));
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_url_only_navigation_resolves_only_registered_authorized_embedded_panels(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $previews = app(WorkspaceRecordPreviewService::class);
        $data = $previews->forLink(['label' => 'Damaged Items', 'url' => DamagedItems::getUrl()]);
        $this->assertSame(EmbeddedDamagedItems::class, $data['embeddedPage']);
        $this->assertNull($previews->classForUrl('/admin/not-a-registered-module'));
        $this->actingAs(Employee::factory()->role(EmployeeRole::Staff)->create()->user);
        $data = $previews->forLink(['label' => 'Accounting', 'url' => AccountingHome::getUrl()]);
        $this->assertArrayNotHasKey('embeddedPage', $data);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_original_product_edit_page_works_in_a_popup_and_rechecks_preview_access(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $product = Product::factory()->create();
        $original = $product->name;
        $page = Livewire::test(EmbeddedEditProduct::class, ['record' => $product->id])
            ->fillForm(['internal_display_title' => 'B7 verified compact heading'])
            ->call('save')->assertHasNoFormErrors()->assertDispatched('workspace-record-page-finished');
        $this->assertSame($original, $product->refresh()->name);
        $this->assertSame('B7 verified compact heading', $product->internal_display_title);
        $this->assertDatabaseCount('stock_movements', 0);
        $page->call('save')->assertForbidden();
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, false);
        Livewire::test(EmbeddedEditProduct::class, ['record' => $product->id])->assertOk();

        $admin = Employee::factory()->role(EmployeeRole::Admin)->create()->user;
        EmployeePermissionOverride::query()->create([
            'employee_id' => $admin->employee->id,
            'permission_key' => ProductPermission::Update->value,
            'effect' => EmployeePermissionEffect::Deny,
            'granted_by_user_id' => $owner->id, 'reason' => 'Synthetic B7 denied product edit',
        ]);
        $this->actingAs($admin);
        Livewire::test(EmbeddedEditProduct::class, ['record' => $product->id])->assertForbidden();
        $this->assertSame('B7 verified compact heading', $product->refresh()->internal_display_title);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_queue_shortcuts_preserve_search_and_use_existing_resource_filters(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        Livewire::test(OperationalResourceTable::class, ['module' => 'customer-returns'])
            ->set('tableSearch', 'B7 retained search')
            ->call('selectWorkspaceQueue', 'qc')
            ->assertSet('tableFilters.operational_stage.value', 'awaiting_qc')
            ->assertSet('tableSearch', 'B7 retained search')
            ->call('selectWorkspaceQueue', 'completed')
            ->assertSet('tableFilters.operational_stage.value', 'completed');
        Livewire::test(OperationalResourceTable::class, ['module' => 'qc-inspections'])
            ->call('selectWorkspaceQueue', 'mine')->assertSet('tableFilters.technician_user_id.value', (string) $owner->id)
            ->call('unmountAction')->assertDispatched('workspace-records-updated');
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_original_purchase_create_page_validates_without_leaving_workspace(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        Livewire::test(EmbeddedCreatePurchase::class)->call('create')->assertHasFormErrors();
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $staff = Employee::factory()->role(EmployeeRole::Staff)->create()->user;
        $this->actingAs($staff);
        Livewire::test(EmbeddedCreatePurchase::class)->assertForbidden();
    }

    public function test_receiving_popup_posts_through_original_workflow_once_and_closes_without_navigation(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $product = Product::factory()->create();
        $warehouse = app(DefaultWarehouseService::class)->operationalDefault();
        $assignment = ResponsibilityAssignment::factory()->create([
            'employee_id' => $owner->employee->id, 'assign_stock_by_default' => true,
        ]);
        ResponsibilityAssignmentBrand::query()->create([
            'assignment_id' => $assignment->id, 'product_brand_id' => $product->brand_id,
        ]);
        $purchase = app(CreatePurchase::class)->handle(new CreatePurchaseData(
            null, $warehouse->id, today()->toDateString(), [new PurchaseItemData($product->id, 2, '100.00')],
        ), $owner);
        app(ApprovePurchase::class)->handle($purchase, new ApprovePurchaseData('Synthetic B7 approval', true), $owner);
        $page = Livewire::test(EmbeddedReceivePurchase::class, ['record' => $purchase->id]);
        $this->assertDatabaseCount('stock_movements', 0);
        $page->call('receiveRemaining');
        $this->assertSame(2, (int) collect($page->get('data.items'))->first()['accepted_quantity'], json_encode($page->get('data.items')));
        $page->call('receive');
        $this->assertSame([], $page->instance()->getErrorBag()->toArray(), json_encode($page->instance()->getErrorBag()->toArray()));
        $page->assertHasNoFormErrors()->assertDispatched('workspace-record-page-finished')->assertSet('workspaceFinished', true);
        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertSame(2, (int) ProductInventory::query()->where('product_id', $product->id)->value('available_quantity'));
        $movements = StockMovement::query()->count();
        $page->call('receive')->assertForbidden();
        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertSame($movements, StockMovement::query()->count());
    }

    public function test_qc_popup_reuses_existing_checklist_and_cannot_complete_unfinished_inspection(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $product = Product::factory()->create(['model' => 'EliteBook 640 G4', 'processor' => 'Intel Core i5 8th Gen', 'ram' => '8GB', 'storage' => '256GB']);
        $inspection = app(QcInspectionService::class)->start([
            'product_id' => $product->id, 'warehouse_id' => app(DefaultWarehouseService::class)->operationalDefault()->id,
            'serial' => 'B7-SYNTHETIC-QC-ONLY', 'features' => [], 'idempotency_key' => (string) str()->uuid(),
        ], $owner);
        $page = Livewire::test(EmbeddedEditQcInspection::class, ['record' => $inspection->id])
            ->assertSee('Final Tested Configuration')->assertSee('Complete QC');
        $page->callAction('completeQc');
        $this->assertNotSame('completed', $inspection->refresh()->status->value);
        $this->assertDatabaseCount('qc_certificates', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, false);
        Livewire::test(EmbeddedEditQcInspection::class, ['record' => $inspection->id])->assertOk();

        $admin = Employee::factory()->role(EmployeeRole::Admin)->create()->user;
        EmployeePermissionOverride::query()->create([
            'employee_id' => $admin->employee->id,
            'permission_key' => QcPermission::Update->value,
            'effect' => EmployeePermissionEffect::Deny,
            'granted_by_user_id' => $owner->id, 'reason' => 'Synthetic B7 denied QC update',
        ]);
        $this->actingAs($admin);
        Livewire::test(EmbeddedEditQcInspection::class, ['record' => $inspection->id])->assertForbidden();
        $this->assertNotSame('completed', $inspection->refresh()->status->value);
        $this->assertDatabaseCount('qc_certificates', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_embedded_operational_and_financial_panels_preserve_original_page_permissions(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        foreach ([
            EmbeddedCompOff::class,
            EmbeddedWorkSchedules::class,
            EmbeddedDamagedItems::class,
            EmbeddedQcPending::class,
            EmbeddedRenewedQcWorkQueue::class,
            EmbeddedAccountingHome::class,
            EmbeddedAccountingGeneralLedger::class,
        ] as $component) {
            Livewire::test($component)->assertOk();
        }
        $this->assertDatabaseCount('stock_movements', 0);
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, false);
        Livewire::test(EmbeddedDamagedItems::class)->assertOk();
        Livewire::test(EmbeddedAccountingGeneralLedger::class)->assertOk();

        $admin = Employee::factory()->role(EmployeeRole::Admin)->create()->user;
        $this->actingAs($admin);
        Livewire::test(EmbeddedDamagedItems::class)->assertOk();
        Livewire::test(EmbeddedAccountingGeneralLedger::class)->assertOk();
        // Use the same access-control service as the Owner's permission editor.
        // It invalidates the resolver's memoized decisions after persisting a change.
        $this->actingAs($owner);
        foreach ([DamagedStockPermission::View->value, AccountingPermission::ViewGeneralLedger->value] as $permission) {
            app(EmployeePermissionOverrideService::class)->change(
                $admin->employee, $permission, EmployeePermissionEffect::Deny, 'Synthetic B7 denied panel access', $owner,
            );
        }
        $this->actingAs($admin->fresh());
        Livewire::test(EmbeddedDamagedItems::class)->assertForbidden();
        Livewire::test(EmbeddedAccountingGeneralLedger::class)->assertForbidden();
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_read_only_expense_grant_never_exposes_amounts_or_authorizes_popup_mutations(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $admin = Employee::factory()->role(EmployeeRole::Admin)->create()->user;
        EmployeePermissionOverride::query()->create([
            'employee_id' => $admin->employee->id,
            'permission_key' => ExpensePermission::View->value,
            'effect' => EmployeePermissionEffect::Allow,
            'granted_by_user_id' => $owner->id, 'reason' => 'Synthetic B7 read-only expense test',
        ]);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($admin, true);
        $table = Livewire::test(OperationalResourceTable::class, ['module' => 'expenses']);
        $this->assertStringNotContainsString('amount', strtolower($table->instance()->getTable()->getQuery()->toSql()));
        $table->assertTableActionHidden('workspace_create');
        Livewire::test(EmbeddedCreateExpense::class)->assertForbidden();
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
