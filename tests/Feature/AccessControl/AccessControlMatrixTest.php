<?php

namespace Tests\Feature\AccessControl;

use App\Enums\AiAssistantPermission;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\ExpensePermission;
use App\Enums\InventoryPermission;
use App\Enums\InvoicePermission;
use App\Enums\OrderPermission;
use App\Enums\ProductPermission;
use App\Enums\QuotationPermission;
use App\Enums\WebSalesPermission;
use App\Filament\Pages\Administration\AccessControl;
use App\Models\Employee;
use App\Models\Team;
use App\Services\Authorization\AccessControlModuleRegistry;
use App\Services\Authorization\EmployeePermissionOverrideService;
use DOMDocument;
use DOMXPath;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AccessControlMatrixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_owner_and_admin_can_access_while_manager_and_staff_direct_routes_remain_denied(): void
    {
        foreach ([EmployeeRole::Owner, EmployeeRole::Admin] as $role) {
            $actor = $this->employee($role)->user;
            $this->actingAs($actor)->get(AccessControl::getUrl(panel: 'management'))->assertOk();
            Livewire::actingAs($actor)->test(AccessControl::class)->assertOk()->assertSee('Employee Access Control');
        }

        foreach ([EmployeeRole::Manager, EmployeeRole::Staff] as $role) {
            $actor = $this->employee($role)->user;
            $this->actingAs($actor)->get(AccessControl::getUrl(panel: $role === EmployeeRole::Staff ? 'employee' : 'management'))->assertForbidden();
            Livewire::actingAs($actor)->test(AccessControl::class)->assertForbidden();
        }
    }

    public function test_registry_covers_every_active_catalog_permission_once(): void
    {
        $registry = app(AccessControlModuleRegistry::class);

        $this->assertSame(['missing' => [], 'unknown' => [], 'duplicates' => []], $registry->reconcile());
        $this->assertSame(count($registry->managedPermissionKeys()), count(array_unique($registry->managedPermissionKeys())));
        $ai = $registry->keyed()['ai_assistant'];
        $this->assertSame([AiAssistantPermission::Use->value], $ai['view_keys']);
        $this->assertSame([], $ai['edit_keys']);
        $this->assertSame([AiAssistantPermission::ManageSettings->value], $ai['advanced_keys']);
        $this->assertTrue($ai['advanced_permissions'][0]['sensitive']);
    }

    public function test_report_read_only_controls_show_scope_and_preserve_export_grant(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->set('groupFilter', 'reports')
            ->call('setModuleAccess', 'report_orders', 'view')
            ->call('stagePermission', 'reports.orders.team', 'deny')
            ->call('stagePermission', 'reports.orders.all', 'deny')
            ->call('stagePermission', 'reports.orders.export', 'allow')
            ->assertSee('Own Responsibility')
            ->assertSee('Orders Report — Export PDF / Excel / CSV');

        $previousErrors = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML($component->html());
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        $xpath = new DOMXPath($document);
        $this->assertSame(0, $xpath->query('//*[@data-testid="simple-module-report_orders"]//button[normalize-space(.)="View & Edit"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-testid="access-module-report_orders"]//button[normalize-space(.)="View & Edit"]')->length);
        $this->assertSame('Own Responsibility', trim($xpath->query('//*[@data-testid="report-scope-report_orders"]')->item(0)->textContent));

        $component->call('stagePermission', 'reports.orders.all', 'allow')->assertSee('All Records');
        $this->assertSame('allow', $component->instance()->draftSettings['reports.orders.export']);
        $this->assertDatabaseCount('employee_permission_overrides', 0);
    }

    public function test_granular_inventory_edit_is_visible_searchable_independent_and_resettable(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);
        $key = InventoryPermission::AdjustStock->value;
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->set('moduleSearch', 'Adjust Stock')
            ->assertSee('Inventory & Opening Stock')
            ->assertSee('Edit Permissions')
            ->assertSeeHtml('data-testid="edit-permission-'.sha1($key).'"')
            ->call('setEditExpanded', 'inventory', true);
        $original = $component->instance()->draftSettings;
        $component->call('stagePermission', $key, 'allow');
        $this->assertSame([$key => 'allow'], array_diff_assoc($component->instance()->draftSettings, $original));
        $this->assertContains('inventory', $component->instance()->expandedEditModules);
        $component->assertSee('Mixed')->call('saveChanges')->assertHasNoErrors();
        $this->assertDatabaseCount('employee_permission_overrides', 1);
        $this->assertDatabaseHas('employee_permission_overrides', ['employee_id' => $staff->id, 'permission_key' => $key, 'effect' => 'allow']);
        $component->call('stagePermission', $key, 'inherit')->call('saveChanges')->assertHasNoErrors();
        $this->assertDatabaseCount('employee_permission_overrides', 0);
    }

    public function test_phase7d2_compact_simple_access_reuses_existing_authorized_module_actions(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);

        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->assertSeeHtml('data-testid="access-simple-editor"')
            ->assertSeeHtml('data-testid="access-advanced-editor"')
            ->assertSeeHtml('data-testid="access-focused-advanced"')
            ->assertSee('Show all modules')
            ->assertSeeHtml('data-testid="simple-module-products"')
            ->assertSee('Simple Access')
            ->assertSee('Advanced Access')
            ->call('setModuleAccess', 'products', 'view')
            ->assertHasNoErrors();

        $this->assertSame('allow', $component->instance()->draftSettings[ProductPermission::View->value]);
        $this->assertSame('deny', $component->instance()->draftSettings[ProductPermission::Create->value]);
        $this->assertSame('inherit', $component->instance()->draftSettings[ProductPermission::ViewCostPrice->value]);
        $this->assertDatabaseMissing('employee_permission_overrides', ['employee_id' => $staff->id]);

        $component->call('discardChanges')->assertHasNoErrors();
        $this->assertSame('inherit', $component->instance()->draftSettings[ProductPermission::View->value]);
    }

    public function test_phase7d_preset_stages_preview_without_saving_or_expanding_advanced_access(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->set('selectedPreset', 'warehouse_viewer')
            ->call('stageAccessPreset')
            ->assertSee('pending permission changes')
            ->assertSee('Hide Preview')
            ->assertSee('View Inventory');

        $this->assertSame('allow', $component->instance()->draftSettings[InventoryPermission::View->value]);
        $this->assertSame('deny', $component->instance()->draftSettings[InventoryPermission::AdjustStock->value]);
        $this->assertSame('inherit', $component->instance()->draftSettings[InventoryPermission::ViewFinancials->value]);
        $this->assertDatabaseCount('employee_permission_overrides', 0);

        $component->call('discardChanges')->assertHasNoErrors();
        $this->assertSame('inherit', $component->instance()->draftSettings[InventoryPermission::View->value]);
        $this->assertDatabaseCount('employee_permission_overrides', 0);
    }

    public function test_phase7d_copy_stages_only_explicit_overrides_without_auto_save(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $source = $this->employee(EmployeeRole::Staff);
        $target = $this->employee(EmployeeRole::Staff);
        app(EmployeePermissionOverrideService::class)->change(
            $source, ProductPermission::View->value, EmployeePermissionEffect::Allow, null, $owner->user
        );

        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $target->id)
            ->set('copySourceEmployeeId', (string) $source->id)
            ->call('stageCopyEmployeeAccess')
            ->assertHasNoErrors()
            ->assertSee('pending permission changes');

        $this->assertSame('allow', $component->instance()->draftSettings[ProductPermission::View->value]);
        $this->assertSame('inherit', $component->instance()->draftSettings[ProductPermission::ViewCostPrice->value]);
        $this->assertDatabaseMissing('employee_permission_overrides', ['employee_id' => $target->id]);

        $component->call('saveChanges')->assertHasNoErrors();
        $this->assertDatabaseHas('employee_permission_overrides', [
            'employee_id' => $target->id, 'permission_key' => ProductPermission::View->value, 'effect' => 'allow',
        ]);
    }

    public function test_phase7d_admin_cannot_copy_financial_override(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $admin = $this->employee(EmployeeRole::Admin);
        $source = $this->employee(EmployeeRole::Staff);
        $target = $this->employee(EmployeeRole::Staff);
        app(EmployeePermissionOverrideService::class)->change(
            $source, ExpensePermission::ViewAmount->value, EmployeePermissionEffect::Allow,
            'Owner approved access', $owner->user
        );

        Livewire::actingAs($admin->user)->test(AccessControl::class)
            ->call('selectEmployee', $target->id)
            ->set('copySourceEmployeeId', (string) $source->id)
            ->call('stageCopyEmployeeAccess')->assertForbidden();

        $this->assertDatabaseMissing('employee_permission_overrides', ['employee_id' => $target->id]);
    }

    public function test_inventory_presets_still_apply_every_primary_key_and_preserve_advanced(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);
        $module = app(AccessControlModuleRegistry::class)->keyed()['inventory'];
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->call('stagePermission', InventoryPermission::ConsumeFromAllAllocations->value, 'allow');
        foreach (['view_edit', 'view', 'none'] as $level) {
            $component->call('setModuleAccess', 'inventory', $level);
            foreach ($module['view_keys'] as $key) {
                $this->assertSame($level === 'none' ? 'deny' : 'allow', $component->instance()->draftSettings[$key]);
            }
            foreach ($module['edit_keys'] as $key) {
                $this->assertSame($level === 'view_edit' ? 'allow' : 'deny', $component->instance()->draftSettings[$key]);
                $component->assertSeeHtml('data-testid="edit-permission-'.sha1($key).'"');
            }
            $this->assertSame('allow', $component->instance()->draftSettings[InventoryPermission::ConsumeFromAllAllocations->value]);
        }
    }

    public function test_bulk_granular_edit_preserves_mixed_untouched_keys_and_supports_allow_block_reset(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $first = $this->employee(EmployeeRole::Staff);
        $second = $this->employee(EmployeeRole::Staff);
        $service = app(EmployeePermissionOverrideService::class);
        $untouched = InventoryPermission::MarkDamaged->value;
        $service->change($first, $untouched, EmployeePermissionEffect::Allow, null, $owner->user);
        $service->change($second, $untouched, EmployeePermissionEffect::Deny, null, $owner->user);
        $key = InventoryPermission::AdjustStock->value;
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('toggleEmployeeSelection', $first->id)->call('toggleEmployeeSelection', $second->id);
        $this->assertSame('mixed', $component->instance()->draftSettings[$untouched]);
        foreach (['allow', 'deny', 'inherit'] as $setting) {
            $component->call('stagePermission', $key, $setting)->call('saveChanges')->assertHasNoErrors();
            foreach ([$first, $second] as $employee) {
                if ($setting === 'inherit') {
                    $this->assertDatabaseMissing('employee_permission_overrides', ['employee_id' => $employee->id, 'permission_key' => $key]);
                } else {
                    $this->assertDatabaseHas('employee_permission_overrides', ['employee_id' => $employee->id, 'permission_key' => $key, 'effect' => $setting]);
                }
            }
            $this->assertSame('mixed', $component->instance()->draftSettings[$untouched]);
        }
        $this->assertDatabaseHas('employee_permission_overrides', ['employee_id' => $first->id, 'permission_key' => $untouched, 'effect' => 'allow']);
        $this->assertDatabaseHas('employee_permission_overrides', ['employee_id' => $second->id, 'permission_key' => $untouched, 'effect' => 'deny']);
    }

    public function test_all_required_current_modules_render_in_grouped_cards(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);

        Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->assertSee('People & HR')
            ->assertSee('Products & Inventory')
            ->assertSee('My Inventory')
            ->assertSee('Web Sales')
            ->assertSee('Quotations & Invoices')
            ->assertSee('Tax Invoices')
            ->assertSee('Quotations / Proforma')
            ->assertSee('Business Expenses (AED)')
            ->assertSee('Pakistan Office Finance (PKR)')
            ->assertSee('Backup Settings')
            ->assertSee('Notification Rules')
            ->assertSee('Reports & Exports');

        $module = collect(app(AccessControlModuleRegistry::class)->modules())->firstWhere('key', 'location_balances');
        $this->assertSame([InventoryPermission::ViewLocationBalances->value], $module['view_keys']);
    }

    public function test_module_view_and_edit_is_staged_until_explicit_save_and_maps_only_primary_permissions(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->call('setModuleAccess', 'products', 'view_edit')
            ->assertSee('Save Changes');

        $this->assertDatabaseCount('employee_permission_overrides', 0);
        $this->assertSame('allow', $component->instance()->draftSettings[ProductPermission::View->value]);
        $this->assertSame('allow', $component->instance()->draftSettings[ProductPermission::Create->value]);
        $this->assertSame('allow', $component->instance()->draftSettings[ProductPermission::Update->value]);
        $this->assertSame('inherit', $component->instance()->draftSettings[ProductPermission::ViewCostPrice->value]);

        $component->call('saveChanges');
        foreach ([ProductPermission::View, ProductPermission::Create, ProductPermission::Update] as $permission) {
            $this->assertDatabaseHas('employee_permission_overrides', [
                'employee_id' => $staff->id,
                'permission_key' => $permission->value,
                'effect' => 'allow',
            ]);
        }
        $this->assertDatabaseMissing('employee_permission_overrides', [
            'employee_id' => $staff->id,
            'permission_key' => ProductPermission::ViewCostPrice->value,
        ]);
    }

    public function test_none_view_and_role_default_mapping_preserves_advanced_overrides(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)->call('selectEmployee', $staff->id);

        $component->call('stagePermission', OrderPermission::Export->value, 'allow')
            ->call('setModuleAccess', 'orders', 'none');
        $this->assertSame('allow', $component->instance()->draftSettings[OrderPermission::Export->value]);
        $this->assertSame('deny', $component->instance()->draftSettings[OrderPermission::View->value]);
        $this->assertSame('deny', $component->instance()->draftSettings[OrderPermission::Create->value]);

        $component->call('setModuleAccess', 'orders', 'view');
        $this->assertSame('allow', $component->instance()->draftSettings[OrderPermission::View->value]);
        $this->assertSame('deny', $component->instance()->draftSettings[OrderPermission::Create->value]);

        $component->call('inheritModule', 'orders');
        $this->assertSame('inherit', $component->instance()->draftSettings[OrderPermission::View->value]);
        $this->assertSame('allow', $component->instance()->draftSettings[OrderPermission::Export->value]);
    }

    public function test_financial_permissions_remain_advanced_and_require_owner_reason(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->call('setModuleAccess', 'web_sales', 'view_edit');

        $this->assertSame('inherit', $component->instance()->draftSettings[WebSalesPermission::ViewCost->value]);
        $this->assertSame('inherit', $component->instance()->draftSettings[WebSalesPermission::ViewGrossProfit->value]);

        $component->call('stagePermission', WebSalesPermission::ViewCost->value, 'allow')
            ->call('saveChanges')
            ->assertHasErrors(['changeReason']);
        $this->assertDatabaseMissing('employee_permission_overrides', ['employee_id' => $staff->id]);

        $component->set('changeReason', 'Approved finance visibility')->call('saveChanges');
        $this->assertDatabaseHas('employee_permission_overrides', [
            'employee_id' => $staff->id,
            'permission_key' => WebSalesPermission::ViewCost->value,
            'effect' => 'allow',
        ]);
    }

    public function test_admin_can_manage_operational_but_not_financial_permissions(): void
    {
        $admin = $this->employee(EmployeeRole::Admin);
        $staff = $this->employee(EmployeeRole::Staff);
        $component = Livewire::actingAs($admin->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->call('setModuleAccess', 'quotations', 'view_edit')
            ->call('saveChanges');

        $this->assertDatabaseHas('employee_permission_overrides', [
            'employee_id' => $staff->id,
            'permission_key' => QuotationPermission::Create->value,
            'effect' => 'allow',
        ]);

        $component->call('stagePermission', ExpensePermission::ViewAmount->value, 'allow')->assertForbidden();
    }

    public function test_owner_target_is_protected_from_ui_and_tampered_livewire_calls(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $admin = $this->employee(EmployeeRole::Admin);
        $component = Livewire::actingAs($admin->user)->test(AccessControl::class)
            ->call('selectEmployee', $owner->id)
            ->assertSee('Owner Protected')
            ->assertSee('Access protected');

        $component->call('stagePermission', InvoicePermission::View->value, 'deny')->assertForbidden();
    }

    public function test_group_bulk_stages_primary_permissions_but_not_advanced_financial_keys(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->call('setGroupAccess', 'finance', 'view_edit');

        $this->assertSame('allow', $component->instance()->draftSettings[ExpensePermission::View->value]);
        $this->assertSame('allow', $component->instance()->draftSettings[ExpensePermission::Create->value]);
        $this->assertSame('inherit', $component->instance()->draftSettings[ExpensePermission::ViewAmount->value]);
        $this->assertDatabaseCount('employee_permission_overrides', 0);
    }

    public function test_bulk_access_changes_only_explicit_permissions_and_preserves_mixed_overrides(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $first = $this->employee(EmployeeRole::Staff);
        $second = $this->employee(EmployeeRole::Staff);
        $service = app(EmployeePermissionOverrideService::class);
        $service->change($first, ProductPermission::Export->value, EmployeePermissionEffect::Allow, null, $owner->user);
        $service->change($second, ProductPermission::Export->value, EmployeePermissionEffect::Deny, null, $owner->user);

        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('toggleEmployeeSelection', $first->id)
            ->call('toggleEmployeeSelection', $second->id);

        $this->assertSame('mixed', $component->instance()->draftSettings[ProductPermission::Export->value]);

        $component->call('setModuleAccess', 'products', 'view_edit')
            ->call('saveChanges')
            ->assertHasNoErrors();

        foreach ([$first, $second] as $employee) {
            foreach ([ProductPermission::View, ProductPermission::Create, ProductPermission::Update] as $permission) {
                $this->assertDatabaseHas('employee_permission_overrides', [
                    'employee_id' => $employee->id,
                    'permission_key' => $permission->value,
                    'effect' => 'allow',
                ]);
            }
        }
        $this->assertDatabaseHas('employee_permission_overrides', ['employee_id' => $first->id, 'permission_key' => ProductPermission::Export->value, 'effect' => 'allow']);
        $this->assertDatabaseHas('employee_permission_overrides', ['employee_id' => $second->id, 'permission_key' => ProductPermission::Export->value, 'effect' => 'deny']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'employee_permission.allowed', 'subject_id' => $first->id]);
        $this->assertDatabaseHas('activity_logs', ['event' => 'employee_permission.allowed', 'subject_id' => $second->id]);
    }

    public function test_bulk_row_selection_ignores_previous_single_employee_and_clear_restores_it(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $first = $this->employee(EmployeeRole::Admin);
        $second = $this->employee(EmployeeRole::Manager);
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $first->id);

        $assertRow = function (Employee $employee, bool $selected, bool $bulkSelected) use ($component): void {
            $previousErrors = libxml_use_internal_errors(true);
            $document = new DOMDocument;
            $document->loadHTML($component->html());
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
            $xpath = new DOMXPath($document);
            $rows = $xpath->query('//*[@data-testid="employee-row-'.$employee->id.'"]');
            $this->assertSame(1, $rows->length);
            $classes = explode(' ', $rows->item(0)->getAttribute('class'));
            foreach (['is-selected', 'border-primary-500', 'bg-primary-50', 'ring-1', 'ring-primary-500/20'] as $class) {
                $this->assertSame($selected, in_array($class, $classes, true), $class);
            }
            $this->assertSame(! $selected, in_array('border-gray-200', $classes, true));
            $buttons = $xpath->query('.//button[@aria-pressed]', $rows->item(0));
            $this->assertSame(1, $buttons->length);
            $this->assertSame($bulkSelected ? 'true' : 'false', $buttons->item(0)->getAttribute('aria-pressed'));
            $this->assertSame($bulkSelected ? 1 : 0, $xpath->query('.//*[local-name()="svg"]', $buttons->item(0))->length);
        };

        $assertRow($first, true, false);
        $assertRow($second, false, false);
        $component->call('toggleEmployeeSelection', $second->id)
            ->assertSet('selectedEmployeeId', $first->id)
            ->assertSet('selectedEmployeeIds', [$second->id])
            ->assertSee('Single Employee');
        $assertRow($first, false, false);
        $assertRow($second, true, true);

        $key = ProductPermission::Export->value;
        $component->call('stagePermission', $key, 'allow')->call('saveChanges')->assertHasNoErrors();
        $this->assertDatabaseHas('employee_permission_overrides', ['employee_id' => $second->id, 'permission_key' => $key, 'effect' => 'allow']);
        $this->assertDatabaseMissing('employee_permission_overrides', ['employee_id' => $first->id]);

        $component->call('clearEmployeeSelection')
            ->assertSet('selectedEmployeeIds', [])
            ->assertSet('selectedEmployeeId', $first->id);
        $assertRow($first, true, false);
        $assertRow($second, false, false);
    }

    public function test_bulk_advanced_permission_requires_owner_reason_and_is_atomic(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $first = $this->employee(EmployeeRole::Staff);
        $second = $this->employee(EmployeeRole::Staff);

        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('toggleEmployeeSelection', $first->id)
            ->call('toggleEmployeeSelection', $second->id)
            ->call('stagePermission', ProductPermission::ViewCostPrice->value, 'allow')
            ->call('saveChanges')
            ->assertHasErrors(['changeReason']);
        $this->assertDatabaseMissing('employee_permission_overrides', ['permission_key' => ProductPermission::ViewCostPrice->value]);

        $component->set('changeReason', 'Approved finance access for purchasing review')
            ->call('saveChanges')
            ->assertHasNoErrors();
        foreach ([$first, $second] as $employee) {
            $this->assertDatabaseHas('employee_permission_overrides', [
                'employee_id' => $employee->id,
                'permission_key' => ProductPermission::ViewCostPrice->value,
                'effect' => 'allow',
            ]);
        }

        $protectedOwner = $this->employee(EmployeeRole::Owner);
        $third = $this->employee(EmployeeRole::Staff);
        try {
            app(EmployeePermissionOverrideService::class)->changeMany(
                [$third->id, $protectedOwner->id],
                [OrderPermission::View->value => EmployeePermissionEffect::Allow],
                null,
                $owner->user,
            );
            $this->fail('A protected Owner in the target set must reject the complete bulk operation.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
        $this->assertDatabaseMissing('employee_permission_overrides', [
            'employee_id' => $third->id,
            'permission_key' => OrderPermission::View->value,
        ]);
    }

    public function test_admin_cannot_bulk_stage_financial_access_or_select_owner(): void
    {
        $admin = $this->employee(EmployeeRole::Admin);
        $first = $this->employee(EmployeeRole::Staff);
        $second = $this->employee(EmployeeRole::Staff);
        $owner = $this->employee(EmployeeRole::Owner);
        $component = Livewire::actingAs($admin->user)->test(AccessControl::class)
            ->call('toggleEmployeeSelection', $first->id)
            ->call('toggleEmployeeSelection', $second->id)
            ->call('stagePermission', ProductPermission::ViewCostPrice->value, 'allow')
            ->assertForbidden();

        Livewire::actingAs($admin->user)->test(AccessControl::class)
            ->call('toggleEmployeeSelection', $owner->id)
            ->assertForbidden();
    }

    public function test_expanded_group_and_advanced_module_state_survive_consecutive_staged_changes(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $staff = $this->employee(EmployeeRole::Staff);
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->call('selectEmployee', $staff->id)
            ->call('setGroupExpanded', 'products_inventory', true)
            ->call('setAdvancedExpanded', 'products', true)
            ->call('stagePermission', ProductPermission::Export->value, 'allow')
            ->call('stagePermission', ProductPermission::Activate->value, 'allow')
            ->call('setModuleAccess', 'products', 'view_edit');

        $this->assertContains('products_inventory', $component->instance()->expandedGroups);
        $this->assertContains('products', $component->instance()->expandedAdvancedModules);
        $this->assertSame('allow', $component->instance()->draftSettings[ProductPermission::Export->value]);
        $this->assertSame('allow', $component->instance()->draftSettings[ProductPermission::Activate->value]);
        $this->assertStringContainsString('data-testid="access-group-products_inventory"', $component->html());
        $this->assertStringContainsString('data-testid="access-advanced-products"', $component->html());
    }

    public function test_employee_and_module_search_filters_are_live_and_responsive_layout_has_no_matrix(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $team = Team::query()->create(['name' => 'E-commerce', 'description' => null, 'status' => true]);
        $staff = $this->employee(EmployeeRole::Staff, ['name' => 'Asif Hameed', 'team_id' => $team->id]);
        $other = $this->employee(EmployeeRole::Manager, ['name' => 'Other Manager']);
        $component = Livewire::actingAs($owner->user)->test(AccessControl::class)
            ->set('search', 'Asif')
            ->assertSee($staff->name)
            ->assertDontSee($other->name)
            ->call('selectEmployee', $staff->id)
            ->set('moduleSearch', 'quotation')
            ->assertSee('Quotations / Proforma')
            ->assertDontSee('Business Expenses (AED)');

        $html = $component->html();
        $this->assertStringContainsString('ac-workspace', $html);
        $this->assertStringContainsString('ac-employee-trigger', $html);
        $this->assertStringContainsString('ac-employee-drawer-backdrop', $html);
        $this->assertStringContainsString('ac-employee-row', $html);
        $this->assertStringContainsString('ac-permission-toolbar', $html);
        $this->assertStringContainsString('ac-module-card', $html);
        $this->assertStringContainsString('ac-segmented', $html);
        $this->assertStringContainsString('Changed Only', $html);
        $this->assertStringContainsString('Default role access is used unless you set a custom permission.', $html);
        $this->assertStringContainsString('Using Role Default', $html);
        $this->assertStringContainsString('Reset to Role Default', $html);
        $this->assertStringContainsString('>Allow</button>', $html);
        $this->assertStringContainsString('>Block</button>', $html);
        $this->assertStringNotContainsString('Protected for this employee or actor.', $html);
        $this->assertStringContainsString('fi-input-wrp', $html);
        $this->assertStringContainsString('min-w-0', $html);
        $this->assertStringNotContainsString('min-w-max table-fixed', $html);
        $this->assertStringNotContainsString('permission-column-', $html);

        $stylesheet = file_get_contents(resource_path('css/filament/access-control.css'));
        $this->assertIsString($stylesheet);
        $this->assertStringContainsString("[data-testid='module-access-control']", $stylesheet);
        $this->assertStringContainsString('@media (min-width: 1280px)', $stylesheet);
        $this->assertStringContainsString('@media (max-width: 639px)', $stylesheet);
        $this->assertStringContainsString("body:has([data-testid='module-access-control']) .tpz-ai-root", $stylesheet);
        $this->assertStringContainsString('bottom: calc(7rem + env(safe-area-inset-bottom, 0px))', $stylesheet);
        $this->assertStringContainsString('bottom: calc(10rem + env(safe-area-inset-bottom, 0px))', $stylesheet);
        $this->assertStringContainsString('.tpz-ai-panel.tpz-ai-full', $stylesheet);
        $this->assertStringNotContainsString('min-width: 24rem', $stylesheet);
        $this->assertStringContainsString('repeat(auto-fit, minmax(min(100%, 12rem), 1fr))', $stylesheet);
        $this->assertStringContainsString('@container access-control-module', $stylesheet);
        $this->assertSame($stylesheet, file_get_contents(public_path('css/app/access-control.css')));
    }

    public function test_layout_keeps_modules_full_width_without_masking_page_overflow(): void
    {
        $stylesheet = file_get_contents(resource_path('css/filament/access-control.css'));
        $template = file_get_contents(resource_path('views/filament/pages/administration/access-control.blade.php'));
        $this->assertIsString($stylesheet);
        $this->assertIsString($template);
        preg_match_all('/\.ac-module-grid\s*\{([^}]*)\}/s', $stylesheet, $rules);
        $columns = collect($rules[1])->filter(fn (string $rule): bool => str_contains($rule, 'grid-template-columns'))->values();
        $this->assertCount(1, $columns);
        $this->assertStringContainsString('grid-template-columns: minmax(0, 1fr)', $columns->first());
        $this->assertStringNotContainsString('2xl:grid-cols-2', $template);
        $this->assertStringNotContainsString('lg:grid-cols-[18rem', $template);
        $this->assertStringNotContainsString('xl:col-span-', $template);
        $this->assertStringNotContainsString('overflow-x: hidden', $stylesheet);
        $this->assertStringContainsString('container-type: inline-size', $stylesheet);
        $this->assertStringContainsString('.fi-badge-label', $stylesheet);
        $this->assertStringContainsString('text-overflow: clip', $stylesheet);
        $this->assertStringContainsString('ac-savebar-actions flex flex-wrap', $template);
        $this->assertSame($stylesheet, file_get_contents(public_path('css/app/access-control.css')));
    }

    public function test_responsive_permission_rows_preserve_single_and_bulk_controls_and_expansion(): void
    {
        $owner = $this->employee(EmployeeRole::Owner);
        $first = $this->employee(EmployeeRole::Staff);
        $second = $this->employee(EmployeeRole::Staff);

        foreach ([false, true] as $bulk) {
            $component = Livewire::actingAs($owner->user)->test(AccessControl::class);
            if ($bulk) {
                $component->call('toggleEmployeeSelection', $first->id)->call('toggleEmployeeSelection', $second->id);
            } else {
                $component->call('selectEmployee', $first->id);
            }
            $component->set('moduleSearch', 'Inventory')
                ->call('setGroupExpanded', 'products_inventory', true)
                ->call('setEditExpanded', 'inventory', true)
                ->call('setAdvancedExpanded', 'inventory', true)
                ->call('stagePermission', InventoryPermission::Reserve->value, 'allow')
                ->assertSee('Reset to Role Default')
                ->assertSee('Allow')
                ->assertSee('Block')
                ->assertSee('Access:')
                ->assertSee('Default Access:')
                ->assertSee('Save Changes')->assertSee('Discard');
            $this->assertStringContainsString('ac-permission-info', $component->html());
            $this->assertStringContainsString('ac-permission-title', $component->html());
            $this->assertStringContainsString('ac-segmented-advanced', $component->html());
            $previousErrors = libxml_use_internal_errors(true);
            $document = new DOMDocument;
            $document->loadHTML($component->html());
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
            $xpath = new DOMXPath($document);
            $this->assertSame(1, $xpath->query('//details[@data-testid="access-edit-inventory"][@open]')->length);
            $this->assertSame(1, $xpath->query('//details[@data-testid="access-advanced-inventory"][@open]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-testid="save-access-bar"]')->length);
            $this->assertSame(1, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " ac-selected-summary ")]')->length);
        }
        $this->assertDatabaseMissing('employee_permission_overrides', ['permission_key' => InventoryPermission::Reserve->value]);
    }

    public function test_tax_invoice_and_quotation_granular_actions_are_reconciled_without_inventing_update_permission(): void
    {
        $registry = app(AccessControlModuleRegistry::class);
        $modules = $registry->keyed();
        $invoice = $modules['tax_invoices'];
        $quotation = $modules['quotations'];

        $this->assertContains(InvoicePermission::Create->value, $invoice['edit_keys']);
        $this->assertContains(InvoicePermission::ViewAll->value, $invoice['advanced_keys']);
        $this->assertContains(InvoicePermission::Void->value, $invoice['advanced_keys']);
        $this->assertContains(InvoicePermission::Export->value, $invoice['advanced_keys']);
        $this->assertContains(QuotationPermission::ConvertOrder->value, $quotation['advanced_keys']);
        $this->assertContains(QuotationPermission::ConvertInvoice->value, $quotation['advanced_keys']);
        $this->assertContains(QuotationPermission::Cancel->value, $quotation['advanced_keys']);
        $this->assertNotContains('invoice.update', $registry->managedPermissionKeys());
    }

    /** @param array<string, mixed> $attributes */
    private function employee(EmployeeRole $role, array $attributes = []): Employee
    {
        $employee = Employee::factory()->role($role)->create($attributes);
        $email = $role->value.'-'.str()->random(10).'@techpointzone.com';
        $employee->user()->update(['email' => $email]);
        $employee->update(['email' => $email]);

        return $employee->refresh()->load('user');
    }
}
