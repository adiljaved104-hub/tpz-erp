<?php

namespace Tests\Feature\Orders;

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\WebSalesOrderData;
use App\Enums\EmployeeRole;
use App\Enums\OrderStatus;
use App\Enums\ProductMatchContext;
use App\Enums\ProductTitleMode;
use App\Enums\WebSalesChannel;
use App\Enums\WebSalesDeliveryType;
use App\Filament\Resources\WebSalesOrders\Pages\CreateWebSalesOrder;
use App\Filament\Resources\WebSalesOrders\Pages\ListWebSalesOrders;
use App\Filament\Resources\WebSalesOrders\Pages\ViewWebSalesOrder;
use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\InventoryAllocationReservationLine;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\ResponsibilityAssignmentProduct;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Invoices\InvoiceSettingsService;
use App\Services\Orders\ManualSourcingService;
use App\Services\Orders\OrderAmendmentService;
use App\Services\Orders\WebSalesCustomerLookupService;
use App\Services\Orders\WebSalesFinancialSummaryService;
use App\Services\Orders\WebSalesService;
use App\Services\Orders\WebSalesTaxInvoiceService;
use App\Services\ProductIntelligence\ProductSearchOptions;
use App\Services\ReferenceSequenceService;
use App\Services\Reports\ReportQueryService;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class WebSalesWorkflowV2Test extends TestCase
{
    use RefreshDatabase;

    public function test_item_layout_and_compact_selected_labels_preserve_detailed_search_and_multiple_rows(): void
    {
        [$owner, , $product] = $this->foundation();
        $product->update([
            'name' => 'Lenovo Demo Book 14-inch Business Laptop with LongTitleSearchMarker and extensive marketplace specifications',
            'accounting_title_override' => 'Lenovo Demo Book 14 16GB/512GB',
        ]);
        $this->actingAs($owner);
        $page = Livewire::test(CreateWebSalesOrder::class)->fillForm(['items' => [
            ['product_id' => $product->id, 'quantity' => 1, 'selling_price' => '1500.00'],
            ['product_id' => $product->id, 'quantity' => 2, 'selling_price' => '1500.00'],
        ]])->assertOk();
        $fields = collect($page->instance()->form->getFlatFields(withHidden: true));
        $products = $fields->filter(fn ($field): bool => $field->getName() === 'product_id');
        $this->assertCount(2, $products);
        foreach ($products as $field) {
            $this->assertSame($product->sku.' · Lenovo Demo Book 14-inch Business Laptop with LongTitleSearchMarker and extensive marketplace specifications', $field->getOptionLabel());
            $this->assertArrayHasKey($product->id, $field->getSearchResults('LongTitleSearchMarker'));
            $this->assertSame(12, $field->getColumnSpan('lg'));
            $this->assertSame(6, $field->getColumnSpan('md'));
            $this->assertSame(1, $field->getColumnSpan('default'));
        }
        $page->assertSee('Lenovo Demo Book 14-inch Business Laptop with LongTitleSearchMarker and extensive marketplace specifications');
        $items = $fields->first(fn ($field): bool => $field->getName() === 'items');
        $this->assertSame(12, $items->getColumns('lg'));
        $this->assertSame(6, $items->getColumns('md'));
        $this->assertSame(1, $items->getColumns('default'));
        $price = $fields->first(fn ($field): bool => $field->getName() === 'selling_price');
        $this->assertSame(4, $price->getColumnSpan('lg'));
        $source = $fields->first(fn ($field): bool => $field->getName() === 'allocation_sources');
        $this->assertSame('full', $source->getColumnSpan('default'));
        $this->assertSame(1, $source->getColumns('default'));
        $page->assertSee('AED 1,500.00')->assertSee('AED 3,000.00');
    }

    public function test_selected_web_sales_product_remains_valid_when_sku_search_candidate_limit_is_exhausted(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $warehouse = Warehouse::query()->where('code', 'MAIN')->sole();
        $warehouse->forceFill(['is_default' => true, 'status' => true])->save();
        $brand = ProductBrand::factory()->create(['name' => 'MSI', 'normalized_name' => 'msi', 'status' => true]);
        Product::factory()->count(150)->sequence(fn ($sequence): array => [
            'sku' => 'TPZ-FILLER-'.str_pad((string) ($sequence->index + 1), 3, '0', STR_PAD_LEFT),
            'name' => 'Filler Product '.$sequence->index,
            'brand' => 'Lenovo',
        ])->create();
        $product = Product::factory()->create([
            'sku' => 'TPZ-000316', 'name' => 'MSI Cyborg 15', 'brand' => 'MSI', 'brand_id' => $brand->id, 'model' => 'Cyborg 15',
            'selling_price' => '4599.00',
        ]);
        $inventory = ProductInventory::factory()->create([
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
            'available_quantity' => 3, 'reserved_quantity' => 0, 'average_cost' => '3000.0000',
        ]);
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $holder = $allocations->employeeAccount($owner->employee->id);
        $allocations->reconcile($inventory, $holder, 3, $owner, 'Web Sales selected-product regression');
        $this->actingAs($owner);

        $page = Livewire::test(CreateWebSalesOrder::class);
        $field = collect($page->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($field): bool => $field->getName() === 'product_id');
        $nameResults = $field->getSearchResults('MSI Cyborg');
        $this->assertArrayHasKey($product->id, $nameResults);
        $this->assertSame(150, config('product_matching.candidate_limit'));
        // Literal SKU search must survive the cap, while selected source state remains valid.
        $this->assertArrayHasKey($product->id, app(ProductSearchOptions::class)->search(
            $product->sku, ProductMatchContext::WebSales, $owner, $warehouse->id,
        ));
        $idempotencyKey = (string) Str::uuid();

        $page->fillForm([
            'idempotency_key' => $idempotencyKey,
            'customer_name' => 'MSI Cyborg UAT Customer',
            'customer_phone' => '+971501234567',
            'web_sales_channel' => 'whatsapp',
            'delivery_type' => 'courier',
            'courier_name' => 'Aramex',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 1,
                'selling_price' => '4599.00',
                'allocation_sources' => [['account_id' => $holder->id, 'quantity' => 1]],
            ]],
        ]);
        $selectedField = collect($page->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($field): bool => $field->getName() === 'product_id');
        $this->assertSame($product->sku.' · MSI Cyborg 15', $selectedField->getOptionLabel());
        $page->call('create')->assertHasNoFormErrors();

        $order = Order::query()->webSales()->sole();
        $retry = app(WebSalesService::class)->createConfirmed(new WebSalesOrderData(
            customerName: 'MSI Cyborg UAT Customer',
            customerPhone: '+971501234567',
            channel: WebSalesChannel::WhatsApp,
            deliveryType: WebSalesDeliveryType::Courier,
            courierName: 'Aramex',
            trackingNumber: null,
            items: [new OrderItemData($product->id, 1, '4599.00', allocationSources: [$holder->id => 1])],
            idempotencyKey: $idempotencyKey,
        ), $owner);

        $this->assertSame($order->id, $retry->id);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(1, (int) $holder->balances()->where('product_inventory_id', $inventory->id)->value('reserved_quantity'));
    }

    public function test_selected_web_sales_product_outside_employee_responsibility_is_rejected_without_inventory_changes(): void
    {
        [, $warehouse, $product, $inventory] = $this->foundation();
        $warehouse->forceFill(['is_default' => true, 'status' => true])->save();
        $staff = $this->user(EmployeeRole::Staff);
        $this->actingAs($staff);

        Livewire::test(CreateWebSalesOrder::class)->fillForm([
            'customer_name' => 'Unauthorized Product Customer',
            'customer_phone' => '+971501234567',
            'web_sales_channel' => 'whatsapp',
            'delivery_type' => 'courier',
            'courier_name' => 'Aramex',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 1,
                'selling_price' => '1500.00',
            ]],
        ])->call('create')->assertHasFormErrors([
            'items.0.product_id' => 'Select an active Product authorized for your Main Warehouse responsibilities.',
        ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(10, (int) $inventory->refresh()->available_quantity);
        $this->assertSame(0, (int) $inventory->reserved_quantity);
    }

    public function test_manual_sourcing_uses_master_brand_category_options_and_full_width_fields(): void
    {
        [$owner] = $this->foundation();
        $brand = ProductBrand::factory()->create(['name' => 'UAT Brand', 'status' => true]);
        $category = ProductCategory::factory()->create(['name' => 'UAT Laptops', 'status' => true]);

        $this->actingAs($owner);
        $page = Livewire::test(CreateWebSalesOrder::class)->fillForm(['items' => [
            ['source_type' => 'manual_sourced', 'manual_description' => 'UAT new laptop', 'manual_brand' => $brand->name, 'manual_category' => $category->name],
        ]])->assertOk();
        $fields = collect($page->instance()->form->getFlatFields(withHidden: true));
        $brandField = $fields->first(fn ($field): bool => $field->getName() === 'manual_brand');
        $categoryField = $fields->first(fn ($field): bool => $field->getName() === 'manual_category');
        $description = $fields->first(fn ($field): bool => $field->getName() === 'manual_description');

        $this->assertInstanceOf(Select::class, $brandField);
        $this->assertInstanceOf(Select::class, $categoryField);
        $this->assertSame($brand->name, $brandField->getOptions()[$brand->name]);
        $this->assertSame($category->name, $categoryField->getOptions()[$category->name]);
        $this->assertSame(6, $description->getColumnSpan('md'));
        $this->assertSame(12, $description->getColumnSpan('lg'));
    }

    public function test_manual_sourcing_supplier_is_optional_in_form_and_can_be_set_before_purchase_posting(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $inventory->forceFill(['available_quantity' => 0, 'reserved_quantity' => 0])->save();
        $supplier = Supplier::factory()->create(['status' => true]);

        $this->actingAs($owner);
        $page = Livewire::test(CreateWebSalesOrder::class)->fillForm([
            'customer_name' => 'Manual sourcing supplier optional',
            'customer_phone' => '+971501112233',
            'web_sales_channel' => 'whatsapp',
            'delivery_type' => 'shop_pickup',
            'items' => [[
                'source_type' => 'manual_sourced',
                'product_id' => $product->id,
                'quantity' => 1,
                'selling_price' => '1800.00',
                'supplier_id' => null,
                'actual_unit_cost' => '1000.00',
                'purchased_on' => today()->toDateString(),
            ]],
        ]);
        $fields = collect($page->instance()->form->getFlatFields(withHidden: true));
        $supplierField = $fields->first(fn ($field): bool => $field->getName() === 'supplier_id');
        $this->assertNotNull($supplierField);
        $this->assertFalse($supplierField->isRequired());

        $page->call('create')->assertHasNoFormErrors();
        $order = Order::query()->webSales()->sole();
        $line = $order->manualSourcingLines()->sole();
        $this->assertNull($line->supplier_id);
        $this->assertSame('pending_review', $order->status->value);
        $this->assertSame(0, (int) $inventory->refresh()->available_quantity);

        $updated = app(ManualSourcingService::class)->assignSupplier($line, $supplier->id, $owner);
        $this->assertSame($supplier->id, (int) $updated->supplier_id);
        $this->assertSame($supplier->id, (int) $line->refresh()->supplier_id);

        // Once sourcing has started, the recorded purchase provenance must
        // not be silently changed from the Web Sale.
        $line->forceFill(['status' => 'ready_for_allocation'])->save();
        try {
            app(ManualSourcingService::class)->assignSupplier($line, $supplier->id, $owner);
            $this->fail('An already-posted sourcing line must be immutable.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('supplier_id', $exception->errors());
        }
        $this->assertSame($supplier->id, (int) $line->refresh()->supplier_id);
    }

    public function test_manual_supplier_name_can_be_entered_on_web_sale_without_creating_a_supplier_master(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $inventory->forceFill(['available_quantity' => 0, 'reserved_quantity' => 0])->save();
        $supplierCount = Supplier::query()->count();

        $this->actingAs($owner);
        $page = Livewire::test(CreateWebSalesOrder::class)->fillForm([
            'customer_name' => 'Quick supplier name entry test',
            'customer_phone' => '+971501112233',
            'web_sales_channel' => 'whatsapp',
            'delivery_type' => 'shop_pickup',
            'items' => [[
                'source_type' => 'manual_sourced',
                'product_id' => $product->id,
                'quantity' => 1,
                'selling_price' => '1500.00',
                'supplier_id' => null,
                'supplier_name' => 'Counter supplier, no master record',
                'actual_unit_cost' => '1000.00',
                'purchased_on' => today()->toDateString(),
            ]],
        ]);

        $fields = collect($page->instance()->form->getFlatFields(withHidden: true));
        $this->assertNotNull($fields->first(fn ($field): bool => $field->getName() === 'supplier_name'));

        $page->call('create')->assertHasNoFormErrors();

        $line = Order::query()->webSales()->sole()->manualSourcingLines()->sole();
        $this->assertNull($line->supplier_id);
        $this->assertSame('Counter supplier, no master record', $line->metadata['supplier_name']);
        $this->assertSame($supplierCount, Supplier::query()->count());
        $this->assertSame(0, (int) $inventory->refresh()->available_quantity);
    }

    public function test_manual_sourcing_reuses_existing_catalog_sku_without_touching_zero_stock(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $inventory->forceFill(['available_quantity' => 0, 'reserved_quantity' => 0])->save();
        $initialProducts = Product::query()->count();

        $this->actingAs($owner);
        $page = Livewire::test(CreateWebSalesOrder::class)->fillForm(['items' => [[
            'source_type' => 'manual_sourced',
            'product_id' => $product->id,
            'quantity' => 2,
            'selling_price' => '1700.00',
        ]]])->assertOk();
        $fields = collect($page->instance()->form->getFlatFields(withHidden: true));
        $productField = $fields->first(fn ($field): bool => $field->getName() === 'product_id');
        $this->assertArrayHasKey($product->id, $productField->getSearchResults($product->sku));

        $data = new WebSalesOrderData(
            customerName: 'Manual sourcing catalog reuse',
            customerPhone: '+971501112233',
            channel: WebSalesChannel::WhatsApp,
            deliveryType: WebSalesDeliveryType::Courier,
            courierName: 'UAT courier',
            trackingNumber: 'UAT-123',
            items: [new OrderItemData(
                $product->id, 2, '1700.00',
                sourceType: 'manual_sourced',
                supplierId: null,
                sourceMode: 'supplier_direct',
                actualUnitCost: '1200.0000',
                purchaseCurrency: 'AED',
                purchasedOn: today()->toDateString(),
            )],
            idempotencyKey: (string) Str::uuid(),
        );

        $order = app(WebSalesService::class)->createConfirmed($data, $owner);
        $line = $order->manualSourcingLines()->sole();
        $orderItem = $order->items()->sole();

        $this->assertSame($initialProducts, Product::query()->count());
        $this->assertSame($product->id, (int) $line->product_id);
        $this->assertSame($product->sku, $orderItem->sku);
        $this->assertSame($product->name, $line->description);
        $this->assertSame(2, (int) $line->quantity);
        $this->assertSame('1200.0000', (string) $line->actual_unit_cost);
        $this->assertSame(0, (int) $inventory->refresh()->available_quantity);
        $this->assertSame(0, (int) $inventory->reserved_quantity);
    }

    public function test_web_sales_catalog_results_show_full_title_and_source_specific_stock_guidance(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $product->update(['name' => 'Lenovo Yoga 7i 16-inch Convertible Laptop with 32GB RAM and 1TB SSD']);
        $inventory->forceFill(['available_quantity' => 0, 'reserved_quantity' => 0])->save();
        $this->actingAs($owner);

        $page = Livewire::test(CreateWebSalesOrder::class)->fillForm(['items' => [[
            'source_type' => 'manual_sourced',
        ]]])->assertOk();
        $field = collect($page->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($candidate): bool => $candidate->getName() === 'product_id');
        $manualResults = $field->getSearchResults($product->sku);
        $this->assertStringContainsString('Lenovo Yoga 7i 16-inch Convertible Laptop with 32GB RAM and 1TB SSD', $manualResults[$product->id]);
        $this->assertStringContainsString('Manual sourcing allowed', $manualResults[$product->id]);

        $existingPage = Livewire::test(CreateWebSalesOrder::class)->fillForm(['items' => [[
            'source_type' => 'existing_product',
        ]]])->assertOk();
        $existingField = collect($existingPage->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($candidate): bool => $candidate->getName() === 'product_id');
        $existingResults = $existingField->getSearchResults($product->sku);
        $this->assertStringContainsString('Out of Stock · Use Manual Sourced Product.', $existingResults[$product->id]);
    }

    public function test_manual_sourcing_cost_is_used_as_estimated_cogs_before_shipment(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $inventory->forceFill(['available_quantity' => 0, 'average_cost' => null])->save();
        $order = app(WebSalesService::class)->createConfirmed(new WebSalesOrderData(
            customerName: 'Estimated cost customer', customerPhone: '+971501234567', channel: WebSalesChannel::WhatsApp,
            deliveryType: WebSalesDeliveryType::Courier, courierName: 'Aramex', trackingNumber: null,
            items: [new OrderItemData($product->id, 1, '3350.00', sourceType: 'manual_sourced', actualUnitCost: '3090.00', purchaseCurrency: 'AED', purchasedOn: today()->toDateString())],
            idempotencyKey: (string) Str::uuid(),
        ), $owner);

        $summary = app(WebSalesFinancialSummaryService::class)->summarize($order);

        $this->assertSame('estimated', $summary['status']);
        $this->assertSame('3090.0000', $summary['cogs']);
        $this->assertSame('260.00', $summary['gross_profit']);
        $this->assertSame(0, (int) $inventory->refresh()->available_quantity);
    }

    public function test_missing_cost_is_reported_as_pending_instead_of_zero_profit(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $inventory->forceFill(['available_quantity' => 0, 'average_cost' => null])->save();
        $order = app(WebSalesService::class)->createConfirmed(new WebSalesOrderData(
            customerName: 'Pending cost customer', customerPhone: '+971501234567', channel: WebSalesChannel::WhatsApp,
            deliveryType: WebSalesDeliveryType::Courier, courierName: 'Aramex', trackingNumber: null,
            items: [new OrderItemData($product->id, 1, '3350.00', sourceType: 'manual_sourced')],
            idempotencyKey: (string) Str::uuid(),
        ), $owner);

        $summary = app(WebSalesFinancialSummaryService::class)->summarize($order);

        $this->assertSame('pending', $summary['status']);
        $this->assertNull($summary['gross_profit']);
        $this->assertSame(0, (int) $inventory->refresh()->available_quantity);
    }

    public function test_web_sales_report_matches_mixed_source_financial_summary(): void
    {
        [$owner, $warehouse, $product, $inventory] = $this->foundation();
        app(InventoryAllocationService::class)->ensureShadowCoverage($inventory, $owner);
        $manualProduct = Product::factory()->create(['selling_price' => '2000.00']);
        ProductInventory::factory()->create([
            'product_id' => $manualProduct->id, 'warehouse_id' => $warehouse->id,
            'available_quantity' => 0, 'reserved_quantity' => 0, 'average_cost' => null,
        ]);
        $order = app(WebSalesService::class)->createConfirmed(new WebSalesOrderData(
            customerName: 'Mixed financial report customer', customerPhone: '+971501234567', channel: WebSalesChannel::WhatsApp,
            deliveryType: WebSalesDeliveryType::Courier, courierName: 'Aramex', trackingNumber: null,
            items: [
                new OrderItemData($product->id, 1, '1500.00'),
                new OrderItemData($manualProduct->id, 1, '2000.00', sourceType: 'manual_sourced', actualUnitCost: '1200.00', purchaseCurrency: 'AED', purchasedOn: today()->toDateString()),
            ], idempotencyKey: (string) Str::uuid(),
        ), $owner);

        $summary = app(WebSalesFinancialSummaryService::class)->summarize($order);
        $report = app(ReportQueryService::class)->run($owner, 'web_sales.orders', ['from' => '2026-01-01', 'to' => '2026-12-31']);
        $row = $report->rows->firstWhere('reference', $order->reference);

        $this->assertNotNull($row);
        $this->assertEqualsWithDelta((float) $summary['cogs'], (float) $row['cogs'], 0.0001);
        $this->assertSame('estimated', strtolower((string) $row['cost_basis']));
        $this->assertEqualsWithDelta((float) $summary['gross_profit'], (float) $row['gross_profit'], 0.0001);
    }

    public function test_manual_sourcing_does_not_accept_an_unknown_existing_product_id(): void
    {
        [$owner] = $this->foundation();
        $data = new WebSalesOrderData(
            customerName: 'Invalid catalog reuse',
            customerPhone: '+971501112233',
            channel: WebSalesChannel::WhatsApp,
            deliveryType: WebSalesDeliveryType::Courier,
            courierName: 'UAT courier',
            trackingNumber: 'UAT-124',
            items: [new OrderItemData(99999999, 1, '1500.00', sourceType: 'manual_sourced')],
            idempotencyKey: (string) Str::uuid(),
        );

        $this->expectException(ValidationException::class);
        app(WebSalesService::class)->createConfirmed($data, $owner);
    }

    public function test_web_sale_details_can_be_edited_before_shipping_without_moving_inventory(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        app(InventoryAllocationService::class)->ensureShadowCoverage($inventory, $owner);
        $sale = app(WebSalesService::class)->createConfirmed($this->data($product, null), $owner);
        $beforeAvailable = (int) $inventory->refresh()->available_quantity;
        $beforeReserved = (int) $inventory->reserved_quantity;
        $beforeLineTotal = (string) $sale->items()->sole()->line_total;

        $this->actingAs($owner);
        Livewire::test(ViewWebSalesOrder::class, ['record' => $sale->id])
            ->assertActionVisible('editWebSale');
        $updated = app(WebSalesService::class)->updateDetails($sale, [
            'customer_name' => 'Corrected Customer',
            'customer_phone' => '+971 50 111 2233',
            'customer_address' => 'New Office, Dubai',
            'notes' => 'Customer confirmed updated delivery details',
        ], $owner);

        $this->assertSame('Corrected Customer', $updated->customer_name);
        $this->assertSame('+971501112233', $updated->customer_phone);
        $this->assertSame('New Office, Dubai', $updated->customer_address);
        $this->assertSame($beforeAvailable, (int) $inventory->refresh()->available_quantity);
        $this->assertSame($beforeReserved, (int) $inventory->reserved_quantity);
        $this->assertSame($beforeLineTotal, (string) $updated->items()->sole()->line_total);
        $this->assertDatabaseCount('tax_invoices', 0);

        Livewire::test(ViewWebSalesOrder::class, ['record' => $sale->id])
            ->assertSee('Corrected Customer')
            ->assertActionVisible('amendWebSaleItems');
    }

    public function test_web_sales_listing_exposes_edit_for_eligible_orders_only(): void
    {
        [$owner, , $product] = $this->foundation();
        $eligible = app(WebSalesService::class)->createConfirmed($this->data($product, null), $owner);
        $locked = app(WebSalesService::class)->createConfirmed($this->data($product, null), $owner);
        $locked->forceFill(['status' => OrderStatus::Fulfilled])->save();

        $this->actingAs($owner);
        Livewire::test(ListWebSalesOrders::class)
            ->assertTableActionVisible('editWebSale', $eligible)
            ->assertTableActionHidden('editWebSale', $locked);
    }

    public function test_web_sale_edit_is_locked_after_shipment_and_does_not_change_customer_snapshot(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        app(InventoryAllocationService::class)->ensureShadowCoverage($inventory, $owner);
        $sale = app(WebSalesService::class)->createConfirmed($this->data($product, null), $owner);
        $originalName = $sale->customer_name;
        $sale->forceFill(['status' => OrderStatus::Fulfilled])->save();

        $this->actingAs($owner);
        Livewire::test(ViewWebSalesOrder::class, ['record' => $sale->id])
            ->assertActionHidden('editWebSale')
            ->assertActionHidden('amendWebSaleItems');

        try {
            app(WebSalesService::class)->updateDetails($sale, [
                'customer_name' => 'Should Never Save',
                'customer_phone' => '+971501112233',
            ], $owner);
            $this->fail('Shipped Web Sale customer snapshot must be locked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('order', $exception->errors());
        }
        $this->assertSame($originalName, $sale->refresh()->customer_name);
    }

    public function test_web_sale_exposes_post_shipment_correction_only_when_authorized(): void
    {
        [$owner, , $product] = $this->foundation();
        $sale = app(WebSalesService::class)->createConfirmed($this->data($product, null), $owner);
        app(WebSalesService::class)->ship($sale, (string) Str::uuid(), $owner);

        $this->actingAs($owner);
        Livewire::test(ViewWebSalesOrder::class, ['record' => $sale->id])
            ->assertActionVisible('postShipmentCorrection');

        $staff = User::factory()->create();
        Employee::factory()->for($staff)->create(['email' => $staff->email, 'role' => EmployeeRole::Staff]);
        $this->expectException(AuthorizationException::class);
        app(OrderAmendmentService::class)->correctShipped($sale->refresh(), [
            'order_date' => now()->format('Y-m-d'),
            'reason' => 'Unauthorized correction',
            'idempotency_key' => (string) Str::uuid(),
        ], $staff);
    }

    public function test_web_sales_post_shipment_correction_supports_null_platform_without_touching_stock(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $sale = app(WebSalesService::class)->createConfirmed($this->data($product, null), $owner);
        app(WebSalesService::class)->ship($sale, (string) Str::uuid(), $owner);
        $before = $inventory->refresh()->only(['available_quantity', 'reserved_quantity']);
        $movementCount = StockMovement::query()->count();

        $amendment = app(OrderAmendmentService::class)->correctShipped($sale->refresh(), [
            'order_date' => now()->subDay()->format('Y-m-d'),
            'warehouse_id' => $sale->warehouse_id,
            'external_order_number' => 'WEB-CORRECTED-1',
            'items' => [['id' => $sale->items()->sole()->id, 'selling_price' => '1600.00']],
            'reason' => 'Corrected Web Sale reference',
            'idempotency_key' => (string) Str::uuid(),
        ], $owner);

        $this->assertNotNull($amendment->id);
        $this->assertSame('WEB-CORRECTED-1', $sale->refresh()->external_order_number);
        $this->assertSame('1600.00', (string) $sale->items()->sole()->selling_price);
        $this->assertSame($before, $inventory->refresh()->only(['available_quantity', 'reserved_quantity']));
        $this->assertSame($movementCount, StockMovement::query()->count());
    }

    public function test_web_sales_post_shipment_correction_rejects_unauthorized_staff(): void
    {
        [$owner, , $product] = $this->foundation();
        $sale = app(WebSalesService::class)->createConfirmed($this->data($product, null), $owner);
        app(WebSalesService::class)->ship($sale, (string) Str::uuid(), $owner);
        $staff = $this->user(EmployeeRole::Staff);

        $this->expectException(AuthorizationException::class);
        app(OrderAmendmentService::class)->correctShipped($sale, [
            'order_date' => now()->format('Y-m-d'),
            'reason' => 'Unauthorized correction',
            'idempotency_key' => (string) Str::uuid(),
        ], $staff);
    }

    public function test_web_sale_can_be_created_with_blank_address_and_detail_renders(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $account = $allocations->employeeAccount($owner->employee->id);
        $allocations->reconcile($inventory, $account, 1, $owner, 'Blank-address sale source');
        $this->actingAs($owner);

        Livewire::test(CreateWebSalesOrder::class)
            ->fillForm([
                'customer_name' => 'Customer without address', 'customer_phone' => '+971501112233',
                'customer_address' => '', 'web_sales_channel' => 'whatsapp',
                'delivery_type' => 'shop_pickup',
                'items' => [[
                    'product_id' => $product->id, 'quantity' => 1, 'selling_price' => '1500.00',
                    'allocation_sources' => [['account_id' => $account->id, 'quantity' => 1]],
                ]],
            ])->call('create')->assertHasNoFormErrors();

        $order = Order::query()->webSales()->sole();
        $this->assertNull($order->customer_address);
        Livewire::test(ViewWebSalesOrder::class, ['record' => $order->id])->assertOk();

        try {
            app(WebSalesTaxInvoiceService::class)->generateOrFind($order, $owner);
            $this->fail('Tax Invoice address validation should remain in place.');
        } catch (ValidationException $exception) {
            $this->assertSame('Add the customer address to this Web Sale before generating its Tax Invoice.', $exception->errors()['invoice'][0]);
        }
        $this->assertDatabaseCount('tax_invoices', 0);
    }

    public function test_web_sale_service_accepts_null_address(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        app(InventoryAllocationService::class)->ensureShadowCoverage($inventory, $owner);

        $order = app(WebSalesService::class)->createConfirmed($this->data($product, null, address: null), $owner);

        $this->assertNull($order->customer_address);
        $this->assertSame(1, $inventory->refresh()->reserved_quantity);
    }

    public function test_existing_customer_search_prefills_snapshots_without_updating_previous_sale(): void
    {
        [$owner] = $this->foundation();
        $previous = Order::query()->create([
            'reference' => 'SO-CUSTOMER-001', 'source' => 'manual', 'status' => 'fulfilled',
            'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->value('id'),
            'web_sales_channel' => 'website', 'customer_name' => 'Ayesha Khan',
            'customer_phone' => '+971501112233', 'customer_address' => "Office 12\nDubai, UAE",
            'delivery_type' => 'courier', 'order_date' => today(), 'subtotal' => 1, 'discount_total' => 0,
            'vat_total' => 0, 'grand_total' => 1, 'handled_by_employee_id' => $owner->employee->id,
            'idempotency_key' => (string) Str::uuid(), 'created_by_user_id' => $owner->id,
        ]);
        $lookup = app(WebSalesCustomerLookupService::class);

        $this->assertArrayHasKey($previous->id, $lookup->options($owner, 'Ayesha'));
        $this->assertArrayHasKey($previous->id, $lookup->options($owner, '1112233'));
        $this->assertSame([
            'name' => 'Ayesha Khan', 'phone' => '+971501112233', 'address' => "Office 12\nDubai, UAE",
        ], $lookup->details($owner, $previous->id));
        $this->assertSame('Ayesha Khan', $previous->refresh()->customer_name);
    }

    public function test_web_sale_uses_exact_split_stock_sources_independently_from_handler(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $firstHolder = $this->user(EmployeeRole::Staff);
        $secondHolder = $this->user(EmployeeRole::Staff);
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $first = $allocations->employeeAccount($firstHolder->employee->id);
        $second = $allocations->employeeAccount($secondHolder->employee->id);
        $allocations->reconcile($inventory, $first, 2, $owner, 'Web Sales test source');
        $allocations->reconcile($inventory, $second, 2, $owner, 'Web Sales test source');

        $order = app(WebSalesService::class)->createConfirmed($this->data($product, [
            $first->id => 1,
            $second->id => 2,
        ], quantity: 3), $owner);

        $this->assertSame($owner->employee->id, $order->handled_by_employee_id);
        $this->assertEqualsCanonicalizing([
            ['account_id' => $first->id, 'quantity' => 1],
            ['account_id' => $second->id, 'quantity' => 2],
        ], InventoryAllocationReservationLine::query()->get(['account_id', 'quantity'])->toArray());
        $this->assertSame(3, $inventory->refresh()->reserved_quantity);
    }

    public function test_missing_explicit_source_keeps_existing_shadow_system_fallback(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);

        app(WebSalesService::class)->createConfirmed($this->data($product, null, quantity: 2), $owner);

        $line = InventoryAllocationReservationLine::query()->sole();
        $this->assertSame($allocations->systemAccount()->id, $line->account_id);
        $this->assertSame(2, $line->quantity);
    }

    public function test_generate_invoice_action_defaults_paid_requires_receipt_and_preserves_retry(): void
    {
        [$owner, $order] = $this->invoicePaymentFixture();
        $this->actingAs($owner);
        $stockBefore = ProductInventory::query()->get()->toArray();
        $page = Livewire::test(ViewWebSalesOrder::class, ['record' => $order->id])
            ->mountAction('taxInvoice')->assertActionDataSet(['payment_status' => 'paid'])
            ->callMountedAction()->assertHasActionErrors(['payment_received_in_full']);
        $this->assertDatabaseCount('tax_invoices', 0);
        $page->setActionData(['payment_received_in_full' => true])
            ->callMountedAction()->assertHasNoActionErrors();
        $invoice = TaxInvoice::query()->sole();
        $this->assertSame('paid', $invoice->fresh()->payment_status);
        $event = $invoice->latestPaymentEvent;
        $this->assertSame($invoice->grand_total, $event->payment_received_aed);
        $this->assertSame('0.00', $event->balance_due_aed);
        $this->assertSame('0.00', $invoice->seller_snapshot['payment_receipt_snapshot']['balance_due_aed']);
        $this->assertSame($stockBefore, ProductInventory::query()->get()->toArray());
        $this->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()->assertSee('Payment received (Paid)')->assertDontSee('Balance due');
        $pdf = $this->get(route('tax-invoices.pdf', ['invoice' => $invoice]));
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $retry = app(WebSalesTaxInvoiceService::class)->generateOrFind($order, $owner);
        $this->assertSame($invoice->id, $retry->id);
        $this->assertSame('paid', $retry->fresh()->payment_status);
        $this->assertDatabaseCount('tax_invoices', 1);
        $this->assertDatabaseCount('tax_invoice_payment_events', 1);
    }

    public function test_generate_invoice_action_preserves_explicit_unpaid_and_existing_invoice(): void
    {
        [$owner, $order] = $this->invoicePaymentFixture();
        $this->actingAs($owner);
        Livewire::test(ViewWebSalesOrder::class, ['record' => $order->id])
            ->mountAction('taxInvoice')->setActionData(['payment_status' => 'unpaid'])
            ->callMountedAction()->assertHasNoActionErrors();
        $invoice = TaxInvoice::query()->sole();
        $this->assertSame('unpaid', $invoice->fresh()->payment_status);
        $this->assertSame($invoice->grand_total, $invoice->latestPaymentEvent->balance_due_aed);
        $this->assertSame('0.00', $invoice->latestPaymentEvent->payment_received_aed);
        $retry = app(WebSalesTaxInvoiceService::class)->generateOrFind($order, $owner, ProductTitleMode::Auto, 'paid', true);
        $this->assertSame($invoice->id, $retry->id);
        $this->assertSame('unpaid', $retry->fresh()->payment_status);
        $this->assertDatabaseCount('tax_invoice_payment_events', 1);
        $this->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()->assertSee('Balance due');
    }

    public function test_generate_invoice_service_rejects_unconfirmed_paid_without_allocating_number(): void
    {
        [$owner, $order] = $this->invoicePaymentFixture();
        $next = app(ReferenceSequenceService::class)->currentTaxInvoiceNextNumber();
        try {
            app(WebSalesTaxInvoiceService::class)->generateOrFind($order, $owner, ProductTitleMode::Auto, 'paid');
            $this->fail('Full payment must be expressly confirmed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_received_in_full', $exception->errors());
        }
        $this->assertDatabaseCount('tax_invoices', 0);
        $this->assertSame($next, app(ReferenceSequenceService::class)->currentTaxInvoiceNextNumber());
    }

    public function test_generate_invoice_service_copies_optional_web_sales_trn_and_preserves_issued_snapshot(): void
    {
        [$owner, $order] = $this->invoicePaymentFixture();
        $this->actingAs($owner);
        Livewire::test(CreateWebSalesOrder::class)->assertSee('Customer TRN Number (optional)');
        $service = app(WebSalesService::class);
        $details = ['customer_name' => $order->customer_name, 'customer_phone' => $order->customer_phone,
            'customer_address' => $order->customer_address, 'invoice_customer_trn' => '100123456789012'];
        $order = $service->updateDetails($order, $details, $owner);
        $invoice = app(WebSalesTaxInvoiceService::class)->generateOrFind($order, $owner);
        $this->assertSame('100123456789012', $invoice->customer_trn);
        $this->assertSame($order->id, $invoice->source_order_id);
        $this->expectException(ValidationException::class);
        $service->updateDetails($order, [...$details, 'invoice_customer_trn' => '100987654321098'], $owner);
    }

    public function test_generate_invoice_service_snapshots_customer_trn_with_details_across_interleaved_edit(): void
    {
        [$owner, $order] = $this->invoicePaymentFixture();
        $sales = app(WebSalesService::class);
        $first = ['customer_name' => 'Snapshot Customer A', 'customer_phone' => $order->customer_phone,
            'customer_address' => 'Snapshot Address A', 'invoice_customer_trn' => '100123456789012'];
        $second = [...$first, 'customer_name' => 'Snapshot Customer B',
            'customer_address' => 'Snapshot Address B', 'invoice_customer_trn' => '100987654321098'];
        $order = $sales->updateDetails($order, $first, $owner);
        $stock = ProductInventory::query()->get()->toArray();
        // Reference allocation is the existing boundary between preflight and issuance.
        $references = new class(fn () => $sales->updateDetails($order, $second, $owner)) extends ReferenceSequenceService
        {
            public function __construct(private readonly \Closure $interleavedEdit) {}

            public function nextTaxInvoiceNumber(string $prefix, int $startingNumber = 1): string
            {
                $number = parent::nextTaxInvoiceNumber($prefix, $startingNumber);
                ($this->interleavedEdit)();

                return $number;
            }
        };
        $this->app->instance(ReferenceSequenceService::class, $references);
        $service = app(WebSalesTaxInvoiceService::class);
        $invoice = $service->generateOrFind($order, $owner);
        $this->assertSame('Snapshot Customer B', $order->fresh()->customer_name);
        $this->assertSame('100987654321098', $order->fresh()->invoice_customer_trn);
        $this->assertSame('Snapshot Customer A', $invoice->customer_name);
        $this->assertSame('Snapshot Address A', $invoice->customer_address);
        $this->assertSame('100123456789012', $invoice->customer_trn);
        $this->assertSame($invoice->id, $service->generateOrFind($order->fresh(), $owner)->id);
        $this->assertDatabaseCount('tax_invoices', 1);
        $this->assertDatabaseCount('tax_invoice_payment_events', 1);
        $this->assertSame($stock, ProductInventory::query()->get()->toArray());
    }

    /** @return array{User, Order} */
    private function invoicePaymentFixture(): array
    {
        [$owner, , $product, $inventory] = $this->foundation();
        app(InventoryAllocationService::class)->ensureShadowCoverage($inventory, $owner);
        CompanyProfile::query()->create([
            'id' => 1, 'company_name_en' => 'Demo ERP', 'company_name_ar' => 'Demo ERP',
            'trn' => '100000000000001', 'address_en' => 'Demo address',
            'legal_statement_en' => 'Demo company.', 'updated_by_user_id' => $owner->id,
        ]);

        return [$owner, app(WebSalesService::class)->createConfirmed($this->data($product, null), $owner)];
    }

    public function test_tax_invoice_generation_is_idempotent_and_preserves_web_sale_snapshot(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        app(InventoryAllocationService::class)->ensureShadowCoverage($inventory, $owner);
        $product->update(['website_title_override' => 'Customer-facing website title']);
        CompanyProfile::query()->create([
            'id' => 1, 'company_name_en' => 'Tech Point Zone', 'company_name_ar' => 'Tech Point Zone',
            'trn' => '100000000000001', 'address_en' => 'Dubai UAE', 'legal_statement_en' => 'Registered company.',
            'updated_by_user_id' => $owner->id,
        ]);
        $order = app(WebSalesService::class)->createConfirmed($this->data($product, null, address: 'Business Bay, Dubai'), $owner);
        $service = app(WebSalesTaxInvoiceService::class);

        $nextBefore = app(ReferenceSequenceService::class)->currentTaxInvoiceNextNumber((int) app(InvoiceSettingsService::class)->settings()->starting_number);
        $invoice = $service->generateOrFind($order, $owner, ProductTitleMode::Website);
        $nextAfterFirst = app(ReferenceSequenceService::class)->currentTaxInvoiceNextNumber();
        $retry = $service->generateOrFind($order, $owner, ProductTitleMode::Accounting);

        $this->assertSame($invoice->id, $retry->id);
        $this->assertSame($nextBefore + 1, $nextAfterFirst);
        $this->assertSame($nextAfterFirst, app(ReferenceSequenceService::class)->currentTaxInvoiceNextNumber());
        $this->assertSame($order->id, $invoice->source_order_id);
        $this->assertSame(ProductTitleMode::Website, $invoice->title_mode);
        $this->assertSame('Business Bay, Dubai', $invoice->customer_address);
        $this->assertSame($order->items->sole()->id, $invoice->items->sole()->source_order_item_id);
        $this->assertSame('Customer-facing website title', $invoice->items->sole()->description);
        $this->assertDatabaseCount('tax_invoices', 1);
        $this->actingAs($owner);
        Livewire::test(ViewWebSalesOrder::class, ['record' => $order->id])->assertSee('View Tax Invoice');
    }

    public function test_web_sale_invoice_reserves_reference_before_business_transaction(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        app(InventoryAllocationService::class)->ensureShadowCoverage($inventory, $owner);
        CompanyProfile::query()->create([
            'id' => 1, 'company_name_en' => 'Tech Point Zone', 'company_name_ar' => 'Tech Point Zone',
            'trn' => '100000000000001', 'address_en' => 'Dubai UAE', 'legal_statement_en' => 'Registered company.',
            'updated_by_user_id' => $owner->id,
        ]);
        $order = app(WebSalesService::class)->createConfirmed($this->data($product, null, address: 'Dubai, UAE'), $owner);
        $guardedReferences = new class(DB::connection()->transactionLevel()) extends ReferenceSequenceService
        {
            public function __construct(private readonly int $testTransactionLevel) {}

            public function nextTaxInvoiceNumber(string $prefix, int $startingNumber = 1): string
            {
                if (DB::connection()->transactionLevel() > $this->testTransactionLevel) {
                    throw new \RuntimeException('Tax invoice references must be reserved outside the business transaction.');
                }

                return parent::nextTaxInvoiceNumber($prefix, $startingNumber);
            }
        };
        $this->app->instance(ReferenceSequenceService::class, $guardedReferences);
        $nextBefore = $guardedReferences->currentTaxInvoiceNextNumber((int) app(InvoiceSettingsService::class)->settings()->starting_number);

        $invoice = app(WebSalesTaxInvoiceService::class)->generateOrFind($order, $owner);

        $this->assertStringStartsWith(app(InvoiceSettingsService::class)->settings()->invoice_prefix.' ', $invoice->invoice_number);
        $this->assertDatabaseCount('tax_invoices', 1);
        $this->assertSame($nextBefore + 1, (int) DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value'));
    }

    public function test_form_and_detail_render_new_customer_source_and_invoice_workflow(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $account = $allocations->employeeAccount($owner->employee->id);
        $allocations->reconcile($inventory, $account, 2, $owner, 'Web Sales form source');
        $this->actingAs($owner);

        Livewire::test(CreateWebSalesOrder::class)
            ->assertOk()->assertSee('Find Existing Customer')->assertSee('Stock Source / Consume From')
            ->assertSee('Summary & Actions')
            ->fillForm([
                'customer_name' => 'Web Customer', 'customer_phone' => '+971501112233',
                'customer_address' => 'Dubai, UAE', 'web_sales_channel' => 'whatsapp',
                'delivery_type' => 'courier', 'courier_name' => 'Aramex',
                'items' => [[
                    'product_id' => $product->id, 'quantity' => 1, 'selling_price' => '1500.00',
                    'allocation_sources' => [['account_id' => $account->id, 'quantity' => 1]],
                ]],
            ])->call('create')->assertHasNoFormErrors();

        $order = Order::query()->webSales()->sole();
        Livewire::test(ViewWebSalesOrder::class, ['record' => $order->id])
            ->assertOk()->assertSee('Dubai, UAE')->assertSee('Stock Consumption')->assertSee($account->name)
            ->assertSee('Generate Tax Invoice');
    }

    public function test_order_address_migration_is_additive(): void
    {
        $this->assertTrue(Schema::hasColumn('orders', 'customer_address'));
    }

    public function test_tax_invoice_generation_enforces_web_sales_record_scope_server_side(): void
    {
        [$owner, , $product, $inventory] = $this->foundation();
        app(InventoryAllocationService::class)->ensureShadowCoverage($inventory, $owner);
        $order = app(WebSalesService::class)->createConfirmed($this->data($product, null), $owner);
        $staff = $this->user(EmployeeRole::Staff);
        $assignment = ResponsibilityAssignment::factory()->create([
            'employee_id' => $staff->employee->id,
            'assigned_by_user_id' => $owner->id,
        ]);
        ResponsibilityAssignmentProduct::query()->create([
            'assignment_id' => $assignment->id,
            'product_id' => $product->id,
        ]);

        $this->expectException(AuthorizationException::class);
        app(WebSalesTaxInvoiceService::class)->generateOrFind($order, $staff);
    }

    /** @return array{User, Warehouse, Product, ProductInventory} */
    private function foundation(): array
    {
        $owner = $this->user(EmployeeRole::Owner);
        $warehouse = Warehouse::query()->where('code', 'MAIN')->sole();
        $product = Product::factory()->create(['selling_price' => '1500.00']);
        $inventory = ProductInventory::factory()->create([
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
            'available_quantity' => 10, 'reserved_quantity' => 0, 'average_cost' => '500.0000',
        ]);

        return [$owner, $warehouse, $product, $inventory];
    }

    /** @param array<int, int>|null $sources */
    private function data(Product $product, ?array $sources, int $quantity = 1, ?string $address = 'Dubai, UAE'): WebSalesOrderData
    {
        return new WebSalesOrderData(
            customerName: 'Test Customer', customerPhone: '+971501234567', channel: WebSalesChannel::WhatsApp,
            deliveryType: WebSalesDeliveryType::Courier, courierName: 'Aramex', trackingNumber: 'AWB-101',
            items: [new OrderItemData($product->id, $quantity, '1500.00', allocationSources: $sources)],
            idempotencyKey: (string) Str::uuid(), customerAddress: $address,
        );
    }

    private function user(EmployeeRole $role): User
    {
        $user = User::factory()->create();
        Employee::factory()->for($user)->role($role)->create(['email' => $user->email]);

        return $user->refresh();
    }
}
