<?php

namespace Tests\Feature\Navigation;

use App\Actions\Orders\SaveAsShippedOrder;
use App\Actions\Returns\CreateCustomerReturn;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Returns\CreateCustomerReturnData;
use App\Enums\CustomerReturnStatus;
use App\Enums\EmployeeRole;
use App\Filament\Pages\PurchasingWorkspace;
use App\Filament\Pages\ReturnsQcWorkspace;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\CustomerReturns\Pages\ViewCustomerReturn;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Livewire\OperationalResourceTable;
use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\Purchase;
use App\Models\PurchaseReceipt;
use App\Models\Quotation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\DefaultWarehouseService;
use App\Services\Navigation\NavigationPreferenceService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class WorkspaceB7Test extends TestCase
{
    use RefreshDatabase;

    public function test_sales_product_cells_show_saved_descriptions_in_each_channel_without_catalog_substitution(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $warehouse = app(DefaultWarehouseService::class)->operationalDefault();
        $product = Product::factory()->create([
            'name' => 'Today catalog description', 'model' => 'Today catalog model',
            'internal_display_title' => 'Today internal heading', 'ram' => '8GB',
        ]);
        foreach (['orders' => null, 'webSales' => 'whatsapp'] as $tab => $channel) {
            $title = 'Saved '.$tab.' configured laptop 32GB RAM 1TB SSD full original description';
            $order = Order::query()->create([
                'reference' => 'SO-B7-'.$tab, 'source' => 'manual', 'status' => 'draft',
                'warehouse_id' => $warehouse->id, 'web_sales_channel' => $channel,
                'order_date' => today(), 'subtotal' => 100, 'discount_total' => 0,
                'vat_total' => 0, 'grand_total' => 100, 'idempotency_key' => (string) Str::uuid(),
                'created_by_user_id' => $owner->id,
            ]);
            $item = $order->items()->create([
                'product_id' => $product->id, 'sku' => $product->sku, 'product_name' => $title,
                'ordered_quantity' => 1, 'selling_price' => 100, 'discount_total' => 0,
                'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => 100,
            ]);
            $before = $item->refresh()->getRawOriginal();
            Livewire::test(SalesWorkspace::class)->set('activeTab', $tab)
                ->assertSee($title)->assertSee($product->sku)
                ->assertDontSee('Today internal heading')->assertDontSee('Today catalog model');
            $this->assertSame($before, $item->refresh()->getRawOriginal());
        }
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
    }

    public function test_resource_records_are_paginated_and_tab_filters_reset_page_only_when_requested(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $warehouse = Warehouse::factory()->create();
        $supplier = Supplier::factory()->create();
        foreach (range(1, 16) as $index) {
            Purchase::factory()->create([
                'reference' => sprintf('PO-B7-%03d', $index), 'warehouse_id' => $warehouse->id,
                'supplier_id' => $supplier->id, 'created_by_user_id' => $owner->id,
                'purchase_date' => today()->subDays(16 - $index),
            ]);
        }
        $page = Livewire::test(PurchasingWorkspace::class);
        $index = $page->viewData('moduleTabs')->search(fn (array $tab): bool => $tab['label'] === 'Purchase Orders');
        $this->assertNotFalse($index);
        $page->call('selectModule', (string) $index)
            ->assertSee('PO-B7-016')->assertDontSee('PO-B7-001');
        $this->assertSame('purchases', $page->viewData('selectedModuleData')['embeddedModule']);
        $table = Livewire::test(OperationalResourceTable::class, ['module' => 'purchases']);
        $this->assertSame(16, $table->instance()->getTableRecords()->total());
        $table->call('setPage', 2)->assertSee('PO-B7-001')->assertDontSee('PO-B7-016');
        $table->searchTable('PO-B7-016')->assertSee('PO-B7-016')->assertDontSee('PO-B7-001');
    }

    public function test_purchasing_product_popup_persists_metadata_and_keeps_stock_neutral(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $existing = Product::factory()->create();
        Livewire::test(PurchasingWorkspace::class)->callAction('createPurchasingProduct', [
            'name' => 'B7 Verified Monitor Original', 'brand_id' => $existing->brand_id,
            'category_id' => $existing->category_id, 'condition' => 'new', 'warranty' => 12,
            'selling_price' => '100.00', 'internal_display_title' => 'B7 Compact Monitor',
            'manufacturer_part_number' => 'B7-VERIFIED-PN', 'upc' => '001234567890',
        ])->assertHasNoActionErrors()->assertSet('activeModule', 'products')->assertSee('B7 Compact Monitor');
        $this->assertDatabaseHas('products', ['name' => 'B7 Verified Monitor Original', 'upc' => '001234567890']);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('product_inventories', 0);
    }

    public function test_product_table_search_and_display_dry_run_use_existing_scoped_records_without_writes(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $matching = Product::factory()->create([
            'name' => 'Full original B7 title', 'internal_display_title' => 'Compact verified B7 title',
            'upc' => '009988776655', 'manufacturer_part_number' => 'B7-PART-ONLY',
        ]);
        $other = Product::factory()->create();
        $before = $matching->refresh()->getRawOriginal();
        $page = Livewire::test(ListProducts::class)
            ->searchTable('009988776655')
            ->assertCanSeeTableRecords([$matching])->assertCanNotSeeTableRecords([$other])
            ->assertTableActionExists('previewOperationalDisplays')
            ->assertTableActionVisible('previewOperationalDisplays')
            ->mountTableAction('previewOperationalDisplays')
            ->assertTableActionMounted('previewOperationalDisplays');
        $content = $page->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('Compact verified B7 title', $content);
        $this->assertStringNotContainsString($other->name, $content);
        $this->assertSame($before, $matching->refresh()->getRawOriginal());
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_embedded_returns_and_qc_tables_reuse_resource_filters_and_reject_unapproved_modules(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $returns = Livewire::test(OperationalResourceTable::class, ['module' => 'customer-returns'])
            ->assertTableFilterExists('operational_stage')->assertTableFilterExists('status');
        $qc = Livewire::test(OperationalResourceTable::class, ['module' => 'qc-inspections'])
            ->assertTableFilterExists('technician_user_id')->assertTableFilterExists('date');
        $this->assertNotSame($returns->instance()->getTableFiltersSessionKey(), $qc->instance()->getTableFiltersSessionKey());
        $workspace = Livewire::test(ReturnsQcWorkspace::class);
        $index = $workspace->viewData('moduleTabs')->search(fn (array $tab): bool => $tab['label'] === 'Customer Returns');
        $workspace->call('selectModule', (string) $index)
            ->assertSee('No Returns found for the selected filters.');
        Livewire::test(OperationalResourceTable::class, ['module' => 'unapproved-resource'])->assertNotFound();
        $staff = Employee::factory()->role(EmployeeRole::Staff)->create()->user;
        $this->actingAs($staff);
        Livewire::test(OperationalResourceTable::class, ['module' => 'customer-returns'])->assertForbidden();
    }

    public function test_embedded_return_quick_view_is_stock_neutral_and_does_not_fill_raw_record_attributes(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create(['status' => true]);
        $inventory = ProductInventory::factory()->create([
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
            'available_quantity' => 2, 'average_cost' => '100.0000',
        ]);
        $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
            $warehouse->id, null, null, now()->toDateString(), $owner->employee->id, null,
            [new OrderItemData($product->id, 1, '500.00')], (string) Str::uuid(),
        ), $owner)->load('fulfillment.items');
        $return = app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id, $warehouse->id, [[
                'order_fulfillment_item_id' => $order->fulfillment->items->sole()->id,
                'quantity' => 1, 'return_reason' => 'other',
            ]], (string) Str::uuid(),
        ), $owner);
        $before = $inventory->refresh()->getRawOriginal();
        $movements = StockMovement::query()->count();
        $table = Livewire::test(OperationalResourceTable::class, ['module' => 'customer-returns'])
            ->assertCanSeeTableRecords([$return])
            ->mountTableAction('view', $return)->assertActionMounted(TestAction::make('view')->table($return));
        $this->assertSame([], $table->instance()->getMountedAction()->getData());
        $this->assertSame($before, $inventory->refresh()->getRawOriginal());
        $this->assertSame($movements, StockMovement::query()->count());
        $this->assertSame(CustomerReturnStatus::Draft, $return->refresh()->status);
        $table->unmountTableAction()->callTableAction('receive', $return)->assertHasNoTableActionErrors();
        $this->assertSame(CustomerReturnStatus::QcPending, $return->refresh()->status);
        $this->assertSame(1, $inventory->refresh()->qc_pending_quantity);
        $beforeRejectedInspection = StockMovement::query()->count();
        $table->callTableAction('inspect', $return, [
            'item_id' => 999999999, 'sellable_quantity' => 1, 'damaged_quantity' => 0,
        ])->assertHasTableActionErrors(['item_id']);
        $this->assertSame($beforeRejectedInspection, StockMovement::query()->count());
        $this->assertSame(1, $inventory->refresh()->qc_pending_quantity);
        Livewire::test(ViewCustomerReturn::class, ['record' => $return->getRouteKey()])
            ->mountAction('inspect')->assertActionMounted('inspect');
        $table->unmountTableAction()->callTableAction('inspect', $return, [
            'item_id' => $return->items()->sole()->id, 'sellable_quantity' => 1,
            'damaged_quantity' => 0, 'notes' => 'Synthetic B7 inspection',
        ])->assertHasNoTableActionErrors();
        $this->assertSame(CustomerReturnStatus::Completed, $return->refresh()->status);
        $this->assertSame(2, $inventory->refresh()->available_quantity);
        $this->assertSame(0, $inventory->qc_pending_quantity);
    }

    public function test_grn_workspace_embeds_immutable_receipts_without_financial_or_mutation_privileges(): void
    {
        $manager = Employee::factory()->role(EmployeeRole::Manager)->create()->user;
        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($manager, true);
        $receipt = PurchaseReceipt::factory()->create(['received_by_user_id' => $manager->id]);
        $before = $receipt->refresh()->getRawOriginal();
        $table = Livewire::test(OperationalResourceTable::class, ['module' => 'purchase-receipts'])
            ->assertCanSeeTableRecords([$receipt])->assertTableActionDoesNotExist('edit')
            ->mountTableAction('view', $receipt);
        $this->assertSame([], $table->instance()->getMountedAction()->getData());
        $this->assertSame('received_at', $table->instance()->getTable()->getDefaultSortColumn());
        $schema = $table->instance()->getSchema($table->instance()->getMountedActionSchemaName())->toHtml();
        $this->assertStringNotContainsString('Inventory Unit Cost', $schema);
        $this->assertSame($before, $receipt->refresh()->getRawOriginal());
        $this->assertDatabaseCount('stock_movements', 0);
        $table->unmountTableAction();
        $this->actingAs(Employee::factory()->role(EmployeeRole::Staff)->create()->user);
        Livewire::test(OperationalResourceTable::class, ['module' => 'purchase-receipts'])->assertForbidden();
    }

    public function test_supplier_workspace_create_and_edit_use_existing_services_without_purchasing_or_stock_posting(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $table = Livewire::test(OperationalResourceTable::class, ['module' => 'suppliers']);
        $table->callTableAction('createSupplier', data: [
            'name' => 'B7 Synthetic Supplier', 'contact_person' => 'Test Contact',
            'email' => 'supplier@example.test', 'phone' => '0000000000',
        ])->assertHasNoTableActionErrors();
        $supplier = Supplier::query()->where('name', 'B7 Synthetic Supplier')->sole();
        $table->callTableAction('edit', $supplier, [
            'name' => 'B7 Synthetic Supplier Updated', 'contact_person' => 'Reviewed Contact',
            'email' => 'supplier@example.test', 'phone' => '0000000000',
        ])->assertHasNoTableActionErrors();
        $this->assertSame('Reviewed Contact', $supplier->refresh()->contact_person);
        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertTrue($supplier->status);
        $workspace = Livewire::test(PurchasingWorkspace::class);
        $index = $workspace->viewData('moduleTabs')->search(fn (array $tab): bool => $tab['label'] === 'Suppliers');
        $workspace->call('selectModule', (string) $index)->assertSee('B7 Synthetic Supplier Updated');
    }

    public function test_supplier_view_permission_cannot_mount_management_actions(): void
    {
        $manager = Employee::factory()->role(EmployeeRole::Manager)->create()->user;
        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($manager, true);
        $supplier = Supplier::factory()->create();
        $before = $supplier->refresh()->getRawOriginal();
        Livewire::test(OperationalResourceTable::class, ['module' => 'suppliers'])
            ->assertCanSeeTableRecords([$supplier])
            ->assertTableActionHidden('createSupplier')
            ->assertTableActionHidden('edit', $supplier)
            ->call('mountAction', 'createSupplier', [], ['table' => true])
            ->assertSet('mountedActions', [])
            ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => (string) $supplier->id])
            ->assertSet('mountedActions', []);
        $this->assertSame($before, $supplier->refresh()->getRawOriginal());
        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseCount('purchases', 0);
    }

    public function test_sales_workspace_creates_quotation_and_proforma_without_stock_or_invoice_side_effects(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        CompanyProfile::query()->create([
            'id' => 1, 'company_name_en' => 'B7 Synthetic Company', 'company_name_ar' => 'شركة اختبار',
            'trn' => '100000000000001', 'address_en' => 'Synthetic address', 'updated_by_user_id' => $owner->id,
        ]);
        $warehouse = app(DefaultWarehouseService::class)->operationalDefault();
        $product = Product::factory()->create(['selling_price' => '105.00', 'internal_display_title' => 'Operational heading only']);
        foreach (['quotation', 'proforma_invoice'] as $type) {
            $page = Livewire::test(SalesWorkspace::class)->mountAction('createWorkspaceQuotation');
            $state = $page->get('mountedActions.0.data');
            $itemKey = array_key_first($state['items']);
            $page->set('mountedActions.0.data', array_replace($state, [
                'warehouse_id' => $warehouse->id, 'document_type' => $type,
                'quotation_date' => today()->toDateString(), 'valid_until' => today()->addDays(14)->toDateString(),
                'customer_name' => 'Synthetic B7 Customer', 'customer_phone' => '+971500000000',
                'customer_email' => 'buyer@example.test', 'customer_address' => 'Synthetic address',
                'idempotency_key' => (string) Str::uuid(),
                'items' => [$itemKey => [
                    'source_type' => 'existing_product', 'product_id' => $product->id,
                    'description' => 'Customer-facing quotation description', 'quantity' => 1,
                    'unit_price_including_vat' => '105.00', 'discount_amount' => '0.00', 'vat_rate' => '5.0000',
                ]],
            ]));
            if ($type === 'quotation') {
                $page->set('mountedActions.0.data.customer_name', '')->callMountedAction()
                    ->assertHasActionErrors(['customer_name'])
                    ->assertSet('mountedActions.0.data.items.'.$itemKey.'.product_id', $product->id);
                $this->assertDatabaseCount('quotations', 0);
                $page->set('mountedActions.0.data.customer_name', 'Synthetic B7 Customer');
            }
            $page->callMountedAction()->assertHasNoActionErrors()->assertSet('activeTab', 'quotations');
            $quotation = Quotation::query()->where('document_type', $type)->sole();
            $this->assertSame('105.00', $quotation->grand_total);
            $this->assertSame('5.00', $quotation->vat_amount);
            $this->assertSame('Customer-facing quotation description', $quotation->items()->sole()->description);
        }
        $this->assertDatabaseCount('quotations', 2);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tax_invoices', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
    }
}
