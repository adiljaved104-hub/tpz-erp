<?php

namespace Tests\Feature\Invoices;

use App\DTOs\Inventory\ReserveInventoryData;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Responsibilities\CreateResponsibilityAssignmentData;
use App\DTOs\Responsibilities\DeactivateResponsibilityAssignmentData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\InvoicePermission;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Enums\ProductCondition;
use App\Enums\ResponsibilityAssignmentMode;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Employee;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Authorization\InvoiceAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\CompanyProfileService;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\ManualReservationOrderConversion;
use App\Services\Inventory\ManualStockReservationService;
use App\Services\Invoices\InvoiceSettingsService;
use App\Services\Invoices\MarketplaceOrderInvoiceService;
use App\Services\Invoices\TaxInvoiceDocumentService;
use App\Services\Invoices\TaxInvoiceService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Orders\OrderService;
use App\Services\ReferenceSequenceService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Committed synthetic records only; no RefreshDatabase or transaction guard bypass. */
class MarketplaceAutomaticInvoiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('tpz_marketplace_invoice_b6_test', DB::connection()->getDatabaseName());
        $this->assertSame(0, DB::transactionLevel());
        config(['reference_sequences.enforce_transaction_guard' => true]);
        $this->withoutVite();
    }

    public static function platforms(): array
    {
        return [['Amazon'], ['Temu'], ['Trendyol']];
    }

    #[DataProvider('platforms')]
    public function test_authorized_platform_shipment_issues_once_with_production_guard(string $name): void
    {
        $f = $this->fixture($name);
        $order = app(OrderService::class)->saveAsShipped($this->dto($f), $f['actor']);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $invoice = $order->taxInvoices()->sole();
        $this->assertSame('paid', $invoice->payment_status);
        $this->assertSame('Synthetic customer', $invoice->customer_name);
        $this->assertSame('Marketplace custom title', $invoice->items()->sole()->description);
        $this->assertSame('1500.00', $invoice->grand_total);
        $this->assertTrue($invoice->seller_snapshot['invoice_stamp_snapshot']['included']);
        $this->assertSame(today()->toDateString(), $invoice->invoice_date->toDateString());
        $this->assertSame($order->external_order_number, $invoice->seller_snapshot['order_context_snapshot']['external_reference']);
        $this->assertSame($f['product']->name, $order->items()->sole()->product_name);
        $before = $this->stock($f);
        $number = DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value');
        $again = app(MarketplaceOrderInvoiceService::class)->generate($order->fresh(), $f['actor']);
        $this->assertSame($invoice->id, $again->id);
        $this->assertSame($number, DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value'));
        $this->assertSame($before, $this->stock($f));
        $this->assertSame(1, $order->fulfillment()->count());
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
    }

    public function test_incomplete_information_is_optional_and_never_blocks_shipment(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f, complete: false), $f['actor']);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame(0, $order->taxInvoices()->count());
        $this->assertNull($order->fresh()->invoice_customer_name);
        $this->assertSame('not_generated', app(MarketplaceOrderInvoiceService::class)->summary($order, $f['actor'])['status']);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
    }

    public function test_other_platform_and_hidden_stale_values_remain_unaffected(): void
    {
        $f = $this->fixture('Noon', false);
        $order = app(OrderService::class)->saveAsShipped($this->dto($f), $f['actor']);
        $this->assertSame(0, $order->taxInvoices()->count());
        $this->assertNull($order->fresh()->invoice_customer_name);
        $this->assertNull($order->items()->sole()->invoice_description);
        $this->assertSame('not_applicable', app(MarketplaceOrderInvoiceService::class)->summary($order, $f['actor'])['status']);
    }

    public function test_generate_later_uses_order_date_and_preserves_supply_stock_and_original_snapshots(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f, complete: false, orderDate: today()->subDays(7)->toDateString()), $f['actor']);
        $snapshot = $order->items()->sole()->only(['product_name', 'sku', 'selling_price', 'line_total']);
        $stock = $this->stock($f);
        $invoice = app(MarketplaceOrderInvoiceService::class)->generate($order, $f['actor'], $this->metadata($order));
        $this->assertSame($stock, $this->stock($f));
        $this->assertSame($snapshot, $order->items()->sole()->only(array_keys($snapshot)));
        $this->assertSame($order->order_date->toDateString(), $invoice->invoice_date->toDateString());
        $this->assertSame(today()->toDateString(), $invoice->created_at->toDateString());
        $this->assertSame($order->fulfillment->fulfilled_at->toDateString(), $invoice->seller_snapshot['supply_date_snapshot']);
        $this->assertSame('generated', $order->fresh()->marketplaceInvoice->status);
    }

    public function test_generation_denial_leaves_shipment_and_invoice_state_unchanged(): void
    {
        $f = $this->fixture();
        $this->grant($f, OrderPermission::GenerateMarketplaceInvoice, false);
        $order = app(OrderService::class)->saveAsShipped($this->dto($f), $f['actor']);
        $this->assertSame(0, $order->taxInvoices()->count());
        $stock = $this->stock($f);
        try {
            app(MarketplaceOrderInvoiceService::class)->generate($order, $f['actor']);
            $this->fail('Unauthorized invoice issue accepted');
        } catch (AuthorizationException) {
            $this->assertSame($stock, $this->stock($f));
            $this->assertSame(0, $order->taxInvoices()->count());
        }
    }

    public function test_manual_linked_invoice_is_adopted_without_another_number(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f, complete: false), $f['actor']);
        $invoice = app(TaxInvoiceService::class)->create([
            'source_order_id' => $order->id, 'order_reference' => $order->reference,
            'customer_name' => 'Manually linked', 'customer_address' => 'Synthetic address',
            'invoice_date' => today()->toDateString(), 'idempotency_key' => (string) Str::uuid(),
            'items' => [['description' => 'Manual invoice title', 'quantity' => 1, 'unit_price_including_vat' => '1500.00']],
        ], $f['owner']);
        $next = DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value');
        $this->assertSame($invoice->id, app(MarketplaceOrderInvoiceService::class)->generate($order, $f['actor'])->id);
        $this->assertSame($next, DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value'));
    }

    public function test_normal_reservation_waits_for_fulfillment_and_then_invoices_once(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAndReserve($this->dto($f), $f['actor']);
        $this->assertSame(OrderStatus::Reserved, $order->status);
        $this->assertSame(0, $order->taxInvoices()->count());
        $this->assertSame('pending_shipment', app(MarketplaceOrderInvoiceService::class)->summary($order, $f['actor'])['status']);
        $order = app(OrderService::class)->fulfill($order, (string) Str::uuid(), $f['actor']);
        $this->assertSame(1, $order->taxInvoices()->count());
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(1, $order->items()->sole()->reservations()->count());
    }

    public function test_renewed_creation_override_uses_the_same_after_commit_invoice_path(): void
    {
        $f = $this->fixture();
        $f['product']->update(['condition' => ProductCondition::Renewed]);
        $this->grant($f, OrderPermission::RenewedDirectShip);
        $order = app(OrderService::class)->saveAndDirectShipRenewed($this->dto($f), $f['actor'], 'Synthetic authorized B6 QC override', true);
        $this->assertSame(1, $order->taxInvoices()->count());
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, DB::table('qc_order_assignments')->where('order_id', $order->id)->count());
        $this->assertSame(1, $order->fulfillment()->count());
    }

    public function test_partial_invoice_failure_rolls_back_invoice_only_and_retry_reuses_reserved_number(): void
    {
        $f = $this->fixture();
        $real = app(TaxInvoiceService::class);
        $this->mock(TaxInvoiceService::class, function ($mock) use ($real): void {
            $mock->shouldReceive('createForMarketplaceOrder')->once()->andReturnUsing(function (...$args) use ($real): void {
                $real->createForMarketplaceOrder(...$args);
                throw new \RuntimeException('Synthetic failure after invoice insert');
            });
        });
        $order = app(OrderService::class)->saveAsShipped($this->dto($f), $f['actor']);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame(0, $order->taxInvoices()->count());
        $state = $order->fresh()->marketplaceInvoice;
        $this->assertSame('failed', $state->status);
        $this->assertSame('invoice_generation_failed', $state->last_error_code);
        $this->assertNotNull($state->reserved_invoice_number);
        $next = DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value');
        $stock = $this->stock($f);
        $this->app->instance(TaxInvoiceService::class, $real);
        $invoice = app(MarketplaceOrderInvoiceService::class)->generate($order->fresh(), $f['actor']);
        $this->assertSame($state->reserved_invoice_number, $invoice->invoice_number);
        $this->assertSame($next, DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value'));
        $this->assertSame($stock, $this->stock($f));
        $this->assertSame('generated', $state->fresh()->status);
    }

    public function test_revoked_responsibility_blocks_generation_and_both_pdf_endpoints_without_moving_stock(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f), $f['actor']);
        $invoice = $order->taxInvoices()->sole();
        $stock = $this->stock($f);
        app(ResponsibilityAssignmentService::class)->deactivate($f['assignment'], new DeactivateResponsibilityAssignmentData('Synthetic ended responsibility'), $f['owner']);
        $this->actingAs($f['actor'])->get(route('tax-invoices.pdf', ['invoice' => $invoice]))->assertForbidden();
        $this->assertFalse(app(InvoiceAuthorization::class)->scope(TaxInvoice::query(), $f['actor'])->whereKey($invoice->id)->exists());
        $token = $f['actor']->createToken('Synthetic B6')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/workspace/invoices/'.$invoice->id.'/pdf')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/workspace/orders/'.$order->id.'/tax-invoice/pdf')->assertForbidden();
        try {
            app(MarketplaceOrderInvoiceService::class)->generate($order->fresh(), $f['actor']);
            $this->fail('Ended responsibility retained access');
        } catch (AuthorizationException) {
            $this->assertSame($stock, $this->stock($f));
        }
    }

    public function test_download_requires_its_own_grant_and_never_generates_an_invoice(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f), $f['actor']);
        $invoice = $order->taxInvoices()->sole();
        $this->actingAs($f['actor'])->get(route('tax-invoices.pdf', ['invoice' => $invoice]))->assertOk()->assertHeader('content-type', 'application/pdf');
        $next = DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value');
        $this->grant($f, OrderPermission::DownloadMarketplaceInvoice, false);
        $this->get(route('tax-invoices.pdf', ['invoice' => $invoice]))->assertForbidden();
        $this->assertSame($next, DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value'));
        $this->assertSame(1, $order->taxInvoices()->count());
    }

    public function test_general_invoice_permissions_are_not_required_or_granted_by_scoped_order_capability(): void
    {
        $f = $this->fixture();
        foreach ([InvoicePermission::Create, InvoicePermission::View, InvoicePermission::ManagePaymentStatus] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($f['actor']->employee, $permission->value, EmployeePermissionEffect::Deny, 'Synthetic independent invoice permission', $f['owner']);
        }
        $order = app(OrderService::class)->saveAsShipped($this->dto($f), $f['actor']);
        $this->assertSame(1, $order->taxInvoices()->count());
        $this->assertFalse(app(InvoiceAuthorization::class)->allows($f['actor'], InvoicePermission::View));
        $this->assertFalse(app(OrderAuthorization::class)->allows($f['actor'], OrderPermission::ViewCost, $order));
    }

    public function test_existing_issued_invoice_cannot_be_duplicated_by_manual_invoice_module(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f), $f['actor']);
        $next = DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value');
        try {
            app(TaxInvoiceService::class)->create([
                'source_order_id' => $order->id, 'customer_name' => 'Duplicate', 'customer_address' => 'Synthetic',
                'order_reference' => $order->reference, 'invoice_date' => today()->toDateString(), 'idempotency_key' => (string) Str::uuid(),
                'items' => [['description' => 'Duplicate', 'quantity' => 1, 'unit_price_including_vat' => '1500.00']],
            ], $f['owner']);
            $this->fail('Duplicate manual invoice accepted');
        } catch (ValidationException) {
            $this->assertSame(1, $order->taxInvoices()->count());
            $this->assertSame($next, DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value'));
        }
    }

    public function test_new_platform_and_non_owner_capabilities_default_off(): void
    {
        $platform = MarketplacePlatform::factory()->create();
        $this->assertFalse($platform->fresh()->automatic_tax_invoice_enabled);
        foreach ([EmployeeRole::Staff, EmployeeRole::Admin] as $role) {
            $actor = $this->user($role);
            foreach ([OrderPermission::GenerateMarketplaceInvoice, OrderPermission::DownloadMarketplaceInvoice] as $permission) {
                $this->assertFalse(app(OrderAuthorization::class)->allows($actor, $permission));
            }
        }
    }

    public static function forms(): array
    {
        return [['popup'], ['full-page']];
    }

    #[DataProvider('forms')]
    public function test_actual_filament_creation_forms_keep_metadata_and_issue_after_shipment(string $form): void
    {
        $f = $this->fixture();
        $this->actingAs($f['actor']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $data = ['marketplace_platform_id' => $f['platform']->id, 'warehouse_id' => $f['inventory']->warehouse_id,
            'external_order_number' => 'B6-'.$f['key'], 'order_date' => today()->toDateString(), 'handled_by_employee_id' => $f['actor']->employee->id,
            'idempotency_key' => $f['key'], 'invoice_customer_name' => 'Synthetic customer', 'invoice_customer_address' => 'Synthetic address',
            'invoice_customer_trn' => '100123456789012',
            'items' => [['product_id' => $f['product']->id, 'quantity' => 1, 'selling_price' => '1500.00',
                'invoice_description' => 'Actual form invoice title', 'discount_total' => '0.00', 'vat_rate' => '0.0000', 'allocation_sources' => []]],
            'confirm_physical_shipment' => true];
        if ($form === 'popup') {
            app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
            Livewire::test(SalesWorkspace::class)->mountAction('createSalesOrder')->fillForm($data)
                ->set('mountedActions.0.data.items', ['b6-line' => $data['items'][0]])
                ->callMountedAction(arguments: ['mode' => 'shipped'])->assertHasNoActionErrors();
        } else {
            Livewire::test(CreateOrder::class)->fillForm($data)->call('create')->assertHasNoFormErrors();
        }
        $order = Order::query()->where('idempotency_key', $f['key'])->sole();
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame('100123456789012', $order->invoice_customer_trn);
        $this->assertSame('100123456789012', $order->taxInvoices()->sole()->customer_trn);
        $this->assertSame('Actual form invoice title', $order->taxInvoices()->sole()->items()->sole()->description);
    }

    public function test_concurrent_generation_issues_one_invoice_and_consumes_one_number(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f, complete: false), $f['actor']);
        $order->forceFill(['invoice_customer_name' => 'Concurrent synthetic customer', 'invoice_customer_address' => 'Synthetic address'])->save();
        $order->items()->sole()->forceFill(['invoice_description' => 'Concurrent synthetic title'])->save();
        $stock = $this->stock($f);
        $next = app(ReferenceSequenceService::class)->currentTaxInvoiceNextNumber();
        $workers = [];
        foreach ([1, 2] as $index) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/MarketplaceInvoiceB6Worker.php'), (string) $order->id, (string) $f['actor']->id], base_path(), timeout: 60);
            $process->start();
            $workers[] = $process;
        }
        $ids = [];
        foreach ($workers as $worker) {
            $worker->wait();
            $this->assertTrue($worker->isSuccessful(), 'Synthetic worker failed: '.$worker->getErrorOutput());
            $ids[] = json_decode(trim($worker->getOutput()), true, 512, JSON_THROW_ON_ERROR)['invoice_id'];
        }
        $this->assertSame($ids[0], $ids[1]);
        $this->assertSame(1, $order->taxInvoices()->count());
        $this->assertSame($next + 1, app(ReferenceSequenceService::class)->currentTaxInvoiceNextNumber());
        $this->assertSame($stock, $this->stock($f));
    }

    public function test_mobile_generate_and_pdf_use_scoped_capabilities_without_general_invoice_access(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f, complete: false), $f['actor']);
        $token = $f['actor']->createToken('Synthetic B6 API')->plainTextToken;
        $this->withToken($token)->postJson('/api/mobile/v1/workspace/orders/'.$order->id.'/tax-invoice', $this->metadata($order))
            ->assertOk()->assertJsonPath('data.status', 'generated');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->get('/api/mobile/v1/workspace/orders/'.$order->id.'/tax-invoice/pdf')
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/workspace/orders/'.$order->id)->assertOk()
            ->assertJsonPath('data.marketplace_invoice.status', 'generated');
        $this->assertSame(1, $order->taxInvoices()->count());
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
    }

    public function test_multiple_items_require_each_invoice_title_before_issuing(): void
    {
        $f = $this->fixture();
        $base = $this->dto($f);
        // Two distinct commercial lines of the same SKU retain separate titles.
        $dto = new SaveAndReserveOrderData($base->warehouseId, $base->platformId, $base->externalOrderNumber,
            $base->orderDate, $base->handledByEmployeeId, null, [
                new OrderItemData($f['product']->id, 1, '1500.00', invoiceDescription: 'First marketplace listing'),
                new OrderItemData($f['product']->id, 1, '1200.00', invoiceDescription: ' '),
            ], $base->idempotencyKey, invoiceCustomerName: $base->invoiceCustomerName, invoiceCustomerAddress: $base->invoiceCustomerAddress);
        $order = app(OrderService::class)->saveAsShipped($dto, $f['actor']);
        $this->assertSame(0, $order->taxInvoices()->count());
        $metadata = $this->metadata($order);
        $metadata['items'][0]['invoice_description'] = 'First custom listing';
        $metadata['items'][1]['invoice_description'] = 'Second custom listing';
        $stock = $this->stock($f);
        $invoice = app(MarketplaceOrderInvoiceService::class)->generate($order, $f['actor'], $metadata);
        $this->assertSame(['First custom listing', 'Second custom listing'], $invoice->items->pluck('description')->all());
        $this->assertSame('2700.00', $invoice->grand_total);
        $this->assertSame($stock, $this->stock($f));
    }

    public function test_outer_shipment_rollback_does_not_start_an_invoice_attempt(): void
    {
        $f = $this->fixture();
        $dto = $this->dto($f);
        $stock = $this->stock($f);
        // Preallocate using the established preparation API before nesting.
        $prepared = app(OrderService::class)->prepareReservation($dto, $f['actor']);
        $refs = app(OrderService::class)->preallocatePlainItemFulfillmentReferences($dto->orderDate);
        try {
            DB::transaction(function () use ($f, $prepared, $refs): void {
                $order = app(OrderService::class)->postPreparedReservation($prepared, $f['actor']);
                // Bind the canonical temporary line reference to its persisted ID.
                $id = $order->items()->sole()->id;
                foreach (['movement_references', 'posting_keys', 'upgrade_movement_references', 'upgrade_posting_keys', 'upgrade_execution_keys'] as $field) {
                    if (isset($refs[$field][0])) {
                        $refs[$field][$id] = $refs[$field][0];
                        unset($refs[$field][0]);
                    }
                }
                app(OrderService::class)->fulfill($order, (string) Str::uuid(), $f['actor'], $refs);
                throw new \RuntimeException('Synthetic outer rollback');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic outer rollback', $e->getMessage());
        }
        $this->assertSame($stock, $this->stock($f));
        $this->assertSame(0, Order::query()->where('idempotency_key', $f['key'])->count());
        $this->assertSame(0, TaxInvoice::query()->where('order_reference', $prepared->reference)->count());
    }

    public function test_manual_reservation_conversion_and_shipment_invoices_without_recreating_hold(): void
    {
        $f = $this->fixture();
        foreach ([InventoryPermission::View, InventoryPermission::Reserve] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($f['actor']->employee, $permission->value,
                EmployeePermissionEffect::Allow, 'Synthetic B6 reservation permission', $f['owner']);
        }
        $hold = app(ManualStockReservationService::class)->reserve(new ReserveInventoryData(
            $f['inventory']->id, 1, 'Synthetic B6 hold', (string) Str::uuid(), platformId: $f['platform']->id,
            sellingPrice: '1500.00', externalOrderNumber: 'B6-HOLD-'.$f['key'],
        ), $f['actor'])->source;
        $this->assertSame(0, $hold->converted_order_id ?? 0);
        $order = app(ManualReservationOrderConversion::class)->convert($hold->id, $f['actor'], ship: true,
            invoiceMetadata: ['invoice_customer_name' => 'Synthetic hold customer', 'invoice_customer_address' => 'Synthetic address', 'invoice_description' => 'Converted hold title']);
        $this->assertSame(1, $order->taxInvoices()->count());
        $this->assertSame($hold->id, $order->items()->sole()->reservation->id);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
        $stock = $this->stock($f);
        $again = app(ManualReservationOrderConversion::class)->convert($hold->id, $f['actor'], ship: true);
        $this->assertSame($order->id, $again->id);
        $this->assertSame($stock, $this->stock($f));
        $this->assertSame(1, $order->taxInvoices()->count());
    }

    public function test_reservation_conversion_without_customer_details_does_not_generate_invoice(): void
    {
        $f = $this->fixture();
        foreach ([InventoryPermission::View, InventoryPermission::Reserve] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($f['actor']->employee, $permission->value,
                EmployeePermissionEffect::Allow, 'Synthetic B6 reservation permission', $f['owner']);
        }
        $hold = app(ManualStockReservationService::class)->reserve(new ReserveInventoryData(
            $f['inventory']->id, 1, 'Synthetic B6 hold without customer details', (string) Str::uuid(), platformId: $f['platform']->id,
            sellingPrice: '1500.00', externalOrderNumber: 'B6-HOLD-'.$f['key'],
        ), $f['actor'])->source;
        $order = app(ManualReservationOrderConversion::class)->convert($hold->id, $f['actor'], ship: true);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame(0, $order->taxInvoices()->count());
        $this->assertNull($order->fresh()->invoice_customer_name);
        $this->assertNull($order->fresh()->invoice_customer_address);
        $this->assertSame('not_generated', app(MarketplaceOrderInvoiceService::class)->summary($order, $f['actor'])['status']);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
        $stock = $this->stock($f);
        app(MarketplaceOrderInvoiceService::class)->generate($order, $f['actor'], $this->metadata($order));
        $this->assertSame(1, $order->taxInvoices()->count());
        $this->assertSame($stock, $this->stock($f));
    }

    public function test_generate_later_rejects_another_orders_item_without_changing_metadata(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f, complete: false), $f['actor']);
        $other = $this->fixture();
        $otherOrder = app(OrderService::class)->saveAsShipped($this->dto($other, complete: false), $other['actor']);
        $metadata = $this->metadata($order);
        $metadata['items'][0]['id'] = $otherOrder->items()->sole()->id;
        $stock = $this->stock($f);
        try {
            app(MarketplaceOrderInvoiceService::class)->generate($order, $f['actor'], $metadata);
            $this->fail('Foreign invoice item accepted');
        } catch (ValidationException) {
            $this->assertSame($stock, $this->stock($f));
            $this->assertNull($order->fresh()->invoice_customer_name);
            $this->assertSame(0, $order->taxInvoices()->count());
        }
    }

    public function test_manual_no_platform_ignores_hidden_invoice_information(): void
    {
        $f = $this->fixture();
        $base = $this->dto($f);
        $dto = new SaveAndReserveOrderData($base->warehouseId, null, null, $base->orderDate, $base->handledByEmployeeId, null,
            $base->items, $base->idempotencyKey, invoiceCustomerName: 'Ignored customer', invoiceCustomerAddress: 'Ignored address');
        $order = app(OrderService::class)->saveAsShipped($dto, $f['actor']);
        $this->assertSame(0, $order->taxInvoices()->count());
        $this->assertNull($order->fresh()->invoice_customer_name);
        $this->assertNull($order->items()->sole()->invoice_description);
    }

    private function fixture(string $name = 'Amazon', bool $enabled = true): array
    {
        $owner = $this->user(EmployeeRole::Owner);
        app(CompanyProfileService::class)->save([
            'company_name_en' => 'Synthetic B6 Electronics Trading L.L.C',
            'company_name_ar' => 'شركة تجريبية للإلكترونيات', 'trn' => '000000000000000',
            'trade_license_number' => 'SYNTHETIC-B6', 'ded_registration_number' => 'SYNTHETIC-REG',
            'address_en' => 'Synthetic test address, Dubai', 'address_ar' => 'عنوان تجريبي دبي',
            'phone' => '+971500000000', 'mobile' => '+971500000000', 'email' => 'synthetic@example.test',
            'country' => 'United Arab Emirates', 'emirate' => 'Dubai',
            'legal_statement_en' => 'Synthetic QA only', 'legal_statement_ar' => 'للاختبار فقط',
        ], $owner);
        Storage::fake('public');
        Storage::disk('public')->put('b6/synthetic-stamp.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZQmcAAAAASUVORK5CYII='));
        app(InvoiceSettingsService::class)->settings()->forceFill(['company_stamp_path' => 'b6/synthetic-stamp.png'])->save();
        $actor = $this->user(EmployeeRole::Staff);
        $product = Product::factory()->create(['condition' => ProductCondition::New]);
        // Changing a display name must never determine invoice eligibility.
        // Records intentionally survive test cases; refreshed Faker caches do not.
        $platform = MarketplacePlatform::factory()->create(['name' => $name, 'normalized_name' => 'synthetic-b6-'.Str::uuid(), 'code' => 'b6_'.Str::lower(Str::random(15)), 'automatic_tax_invoice_enabled' => $enabled]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id,
            'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
            'available_quantity' => 5, 'reserved_quantity' => 0, 'average_cost' => '1000.0000']);
        $assignment = app(ResponsibilityAssignmentService::class)->create(new CreateResponsibilityAssignmentData(
            employeeId: $actor->employee->id, mode: ResponsibilityAssignmentMode::Scope, brandId: null, platformId: null,
            productId: $product->id, productInventoryId: null, assignedQuantity: null,
            effectiveAt: now()->subMinute()->toDateTimeString(), reason: 'Synthetic B6 responsibility', notes: null, idempotencyKey: (string) Str::uuid(),
        ), $owner);
        $f = compact('owner', 'actor', 'product', 'platform', 'inventory', 'assignment');
        foreach ([OrderPermission::Fulfill, OrderPermission::GenerateMarketplaceInvoice, OrderPermission::DownloadMarketplaceInvoice] as $permission) {
            $this->grant($f, $permission);
        }
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $account = $allocations->employeeAccount($actor->employee->id);
        $allocations->reconcile($inventory, $account, 4, $owner, 'Synthetic B6 allocation');

        return $f + ['account' => $account, 'key' => (string) Str::uuid()];
    }

    public function test_optional_customer_trn_is_snapshotted_and_does_not_change_catalog_or_paid_stamp(): void
    {
        foreach ([null, '', '100123456789012'] as $trn) {
            $f = $this->fixture();
            $order = app(OrderService::class)->saveAsShipped($this->dto($f, trn: $trn), $f['actor']);
            $invoice = $order->taxInvoices()->sole();
            $this->assertSame($trn ?: null, $order->fresh()->invoice_customer_trn);
            $this->assertSame($trn ?: null, $invoice->customer_trn);
            $this->assertSame('paid', $invoice->payment_status);
            $this->assertTrue($invoice->seller_snapshot['invoice_stamp_snapshot']['included']);
            $this->assertSame($f['product']->name, $f['product']->fresh()->name);
            if (filled($trn)) {
                $document = app(TaxInvoiceDocumentService::class);
                $html = view('invoices.tax-invoice', $document->printViewData($invoice))->render();
                $this->assertStringContainsString('Customer TRN:', $html);
                $this->assertStringContainsString($trn, $html);
                $this->assertStringStartsWith('%PDF-', $document->pdf($invoice)->output());
            }
            $order->forceFill(['invoice_customer_trn' => '100987654321098'])->save();
            $this->assertSame($trn ?: null, $invoice->fresh()->customer_trn);
        }
    }

    public function test_invalid_customer_trn_is_rejected_before_shipment(): void
    {
        foreach (['123', '10012345678901A', '1001234567890123'] as $trn) {
            $f = $this->fixture();
            $before = $this->stock($f);
            try {
                app(OrderService::class)->saveAsShipped($this->dto($f, trn: $trn), $f['actor']);
                $this->fail('Invalid TRN accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('invoice_customer_trn', $exception->errors());
            }
            $this->assertSame($before, $this->stock($f));
            $this->assertFalse(Order::query()->where('idempotency_key', $f['key'])->exists());
        }
    }

    public function test_multiple_product_lines_share_one_customer_trn_and_blank_title_still_blocks_only_invoice(): void
    {
        $f = $this->fixture();
        $dto = $this->dto($f, trn: '100123456789012');
        $second = Product::factory()->create(['condition' => ProductCondition::New]);
        $secondInventory = ProductInventory::factory()->create(['product_id' => $second->id, 'warehouse_id' => $dto->warehouseId,
            'available_quantity' => 3, 'reserved_quantity' => 0, 'average_cost' => '1000.0000']);
        app(InventoryAllocationService::class)->ensureShadowCoverage($secondInventory, $f['owner']);
        app(InventoryAllocationService::class)->reconcile($secondInventory, $f['account'], 2, $f['owner'], 'Multi-product invoice fixture.');
        app(ResponsibilityAssignmentService::class)->create(new CreateResponsibilityAssignmentData(
            employeeId: $f['actor']->employee->id, mode: ResponsibilityAssignmentMode::Scope, brandId: null, platformId: null,
            productId: $second->id, productInventoryId: null, assignedQuantity: null, effectiveAt: now()->subMinute()->toDateTimeString(),
            reason: 'Second product invoice responsibility', notes: null, idempotencyKey: (string) Str::uuid(),
        ), $f['owner']);
        $data = new SaveAndReserveOrderData($dto->warehouseId, $dto->platformId, $dto->externalOrderNumber, $dto->orderDate,
            $dto->handledByEmployeeId, $dto->notes,
            [new OrderItemData($f['product']->id, 1, '1500.00', invoiceDescription: 'First title'),
                new OrderItemData($second->id, 1, '1500.00', invoiceDescription: 'Second title')],
            $dto->idempotencyKey, invoiceCustomerName: $dto->invoiceCustomerName,
            invoiceCustomerAddress: $dto->invoiceCustomerAddress, invoiceCustomerTrn: $dto->invoiceCustomerTrn);
        $order = app(OrderService::class)->saveAsShipped($data, $f['actor']);
        $invoice = $order->taxInvoices()->sole();
        $this->assertSame('100123456789012', $invoice->customer_trn);
        $this->assertSame(2, $invoice->items()->count());
        $f = $this->fixture();
        $dto = $this->dto($f, trn: '100123456789012');
        $incomplete = new SaveAndReserveOrderData($dto->warehouseId, $dto->platformId, $dto->externalOrderNumber, $dto->orderDate,
            $dto->handledByEmployeeId, $dto->notes, [new OrderItemData($f['product']->id, 1, '1500.00', invoiceDescription: '')],
            $dto->idempotencyKey, invoiceCustomerName: $dto->invoiceCustomerName, invoiceCustomerAddress: $dto->invoiceCustomerAddress,
            invoiceCustomerTrn: $dto->invoiceCustomerTrn);
        $order = app(OrderService::class)->saveAsShipped($incomplete, $f['actor']);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame(0, $order->taxInvoices()->count());
    }

    #[DataProvider('platforms')]
    public function test_backdated_order_automatic_invoice_keeps_selected_date_and_actual_creation_time(string $platform): void
    {
        $f = $this->fixture($platform);
        $date = today()->subDays(7)->toDateString();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f, trn: '100123456789012', orderDate: $date), $f['actor']);
        $invoice = $order->taxInvoices()->sole();
        $this->assertSame($date, $invoice->invoice_date->toDateString());
        $this->assertSame(today()->toDateString(), $invoice->created_at->toDateString());
        $this->assertSame($order->fulfillment->fulfilled_at->toDateString(), $invoice->seller_snapshot['supply_date_snapshot']);
        $this->assertSame('100123456789012', $invoice->customer_trn);
        $this->assertSame('paid', $invoice->payment_status);
        $this->assertTrue($invoice->seller_snapshot['invoice_stamp_snapshot']['included']);
        $snapshot = $invoice->fresh()->getRawOriginal();
        $this->assertSame($invoice->id, app(MarketplaceOrderInvoiceService::class)->generate($order->fresh(), $f['actor'])->id);
        $this->assertSame($snapshot, $invoice->fresh()->getRawOriginal());
        $html = view('invoices.tax-invoice', app(TaxInvoiceDocumentService::class)->printViewData($invoice))->render();
        $this->assertStringContainsString('Invoice Date', $html);
        $this->assertSame(1, $order->taxInvoices()->count());
    }

    public static function unlinkedInvoiceReferences(): array
    {
        return [['order', false], ['external', false], ['order', true], ['external', true]];
    }

    #[DataProvider('unlinkedInvoiceReferences')]
    public function test_unlinked_issued_reference_blocks_duplicate_generation_without_guessing_association(string $reference, bool $padded): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f, complete: false), $f['actor']);
        $payload = ['customer_name' => 'Recorded customer', 'customer_address' => 'Recorded address',
            'order_reference' => $reference === 'order' ? $order->reference : $order->external_order_number,
            'invoice_date' => today()->toDateString(), 'idempotency_key' => (string) Str::uuid(),
            'items' => [['description' => 'Recorded invoice item', 'quantity' => 1, 'unit_price_including_vat' => '1500.00']]];
        if ($padded) {
            $payload['order_reference'] = '  '.mb_strtolower($payload['order_reference']).'  ';
        }
        $existing = app(TaxInvoiceService::class)->create($payload, $f['owner']);
        $this->assertNull($existing->source_order_id);
        $order->forceFill(['invoice_customer_name' => 'Synthetic customer', 'invoice_customer_address' => 'Synthetic address'])->save();
        $order->items()->sole()->forceFill(['invoice_description' => 'Required invoice title'])->save();
        $before = $order->fresh()->getRawOriginal();
        $invoiceBefore = $existing->fresh()->getRawOriginal();
        $items = $existing->items()->get()->toArray();
        $payments = $existing->paymentEvents()->get()->toArray();
        $stock = $this->stock($f);
        $number = DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value');
        $invoiceCount = TaxInvoice::count();
        app(MarketplaceOrderInvoiceService::class)->afterShipment($order->id);
        foreach (['order-action', 'invoice-module'] as $surface) {
            try {
                if ($surface === 'order-action') {
                    app(MarketplaceOrderInvoiceService::class)->generate($order, $f['actor'], $this->metadata($order));
                } else {
                    app(TaxInvoiceService::class)->create([...$payload, 'source_order_id' => $order->id, 'idempotency_key' => (string) Str::uuid()], $f['owner']);
                }
                $this->fail('Unlinked invoice reference must require review.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('authorized invoice review', $exception->errors()['invoice'][0]);
            }
        }
        $this->assertSame($invoiceCount, TaxInvoice::count());
        $this->assertSame($number, DB::table('reference_sequences')->where('key', 'tax_invoice')->value('next_value'));
        $this->assertSame($stock, $this->stock($f));
        $this->assertSame($before, $order->fresh()->getRawOriginal());
        $this->assertSame($invoiceBefore, $existing->fresh()->getRawOriginal());
        $this->assertSame($items, $existing->items()->get()->toArray());
        $this->assertSame($payments, $existing->paymentEvents()->get()->toArray());
        $this->assertSame(0, $order->taxInvoices()->count());
        $this->assertSame(0, $order->marketplaceInvoice()->count());
    }

    public static function invoiceActionSurfaces(): array
    {
        return [['workspace'], ['order-page'], ['orders-table']];
    }

    #[DataProvider('invoiceActionSurfaces')]
    public function test_generate_invoice_modal_renders_and_issues_once_with_blank_trn(string $surface): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f, complete: false), $f['actor']);
        $stock = $this->stock($f);
        $this->actingAs($f['actor']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        if ($surface === 'workspace') {
            app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
            $page = Livewire::test(SalesWorkspace::class)->mountAction('generateMarketplaceInvoice', arguments: ['orderId' => $order->id]);
        } elseif ($surface === 'order-page') {
            $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->mountAction('generateMarketplaceInvoice');
        } else {
            $order->forceFill(['invoice_customer_name' => 'Recorded customer'])->save();
            $page = Livewire::test(ListOrders::class);
            $listedOrder = $page->instance()->getTableRecord((string) $order->getKey());
            $this->assertNotNull($listedOrder);
            $summary = app(MarketplaceOrderInvoiceService::class)->summary($listedOrder, $f['actor']);
            $this->assertTrue($summary['can_generate'], json_encode(['summary' => $summary, 'listed' => $listedOrder->getAttributes()], JSON_THROW_ON_ERROR));
            $page->mountTableAction('generateMarketplaceInvoice', (string) $order->getKey())
                ->assertSet('mountedActions.0.name', 'generateMarketplaceInvoice');
            $this->assertSame('Recorded customer', $page->get('mountedActions.0.data.invoice_customer_name'));
        }
        $page->assertStatus(200)->assertSee($f['product']->name)
            ->fillForm([...$this->metadata($order), 'invoice_customer_trn' => '   '])
            ->set('mountedActions.0.data.items', ['invoice-line' => $this->metadata($order)['items'][0]]);
        if ($surface === 'orders-table') {
            $page->callMountedTableAction()->assertHasNoErrors();
        } else {
            $page->callMountedAction()->assertHasNoActionErrors();
        }
        $this->assertSame(1, $order->taxInvoices()->count());
        $invoice = $order->taxInvoices()->sole();
        $this->assertNull($invoice->customer_trn);
        $this->assertNull($order->fresh()->invoice_customer_trn);
        $this->assertSame($invoice->id, app(MarketplaceOrderInvoiceService::class)->generate($order, $f['actor'])->id);
        $this->assertSame(1, $order->taxInvoices()->count());
        $this->assertSame($stock, $this->stock($f));
        $this->assertSame(1, $invoice->paymentEvents()->count());
    }

    public function test_whitespace_trn_on_existing_order_is_normalized_before_automatic_invoice_snapshot(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveAsShipped($this->dto($f, complete: false), $f['actor']);
        $order->forceFill(['invoice_customer_name' => 'Synthetic customer', 'invoice_customer_address' => 'Synthetic address', 'invoice_customer_trn' => '   '])->save();
        $order->items()->sole()->forceFill(['invoice_description' => 'Recorded invoice title'])->save();
        app(MarketplaceOrderInvoiceService::class)->afterShipment($order->id);
        $this->assertNull($order->taxInvoices()->sole()->customer_trn);
    }

    public static function blankTrnForms(): array
    {
        return [['popup', null], ['popup', ''], ['popup', '   '], ['full-page', null], ['full-page', ''], ['full-page', '   ']];
    }

    #[DataProvider('blankTrnForms')]
    public function test_blank_trn_creation_forms_generate_eligible_invoice(string $surface, ?string $trn): void
    {
        $f = $this->fixture();
        $this->actingAs($f['actor']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $data = ['marketplace_platform_id' => $f['platform']->id, 'warehouse_id' => $f['inventory']->warehouse_id,
            'external_order_number' => 'B6-'.$f['key'], 'order_date' => today()->subDays(3)->toDateString(),
            'handled_by_employee_id' => $f['actor']->employee->id, 'idempotency_key' => $f['key'],
            'invoice_customer_name' => 'Synthetic customer', 'invoice_customer_address' => 'Synthetic address', 'invoice_customer_trn' => $trn,
            'items' => [['product_id' => $f['product']->id, 'quantity' => 1, 'selling_price' => '1500.00',
                'invoice_description' => 'Required product title', 'discount_total' => '0.00', 'vat_rate' => '0.0000', 'allocation_sources' => []]],
            'confirm_physical_shipment' => true];
        if ($surface === 'popup') {
            app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
            Livewire::test(SalesWorkspace::class)->mountAction('createSalesOrder')->fillForm($data)
                ->set('mountedActions.0.data.items', ['blank-trn-line' => $data['items'][0]])
                ->callMountedAction(arguments: ['mode' => 'shipped'])->assertHasNoActionErrors();
        } else {
            Livewire::test(CreateOrder::class)->fillForm($data)->call('create')->assertHasNoFormErrors();
        }
        $order = Order::where('idempotency_key', $f['key'])->sole();
        $invoice = $order->taxInvoices()->sole();
        $this->assertNull($invoice->customer_trn);
        $this->assertSame($data['order_date'], $invoice->invoice_date->toDateString());
        $this->assertSame('paid', $invoice->payment_status);
        $this->assertTrue($invoice->seller_snapshot['invoice_stamp_snapshot']['included']);
        $this->assertSame('Required product title', $invoice->items()->sole()->description);
    }

    private function dto(array $f, bool $complete = true, ?string $trn = null, ?string $orderDate = null): SaveAndReserveOrderData
    {
        return new SaveAndReserveOrderData($f['inventory']->warehouse_id, $f['platform']->id, 'B6-'.$f['key'], $orderDate ?? today()->toDateString(),
            $f['actor']->employee->id, 'Synthetic B6 QA', [new OrderItemData($f['product']->id, 1, '1500.00',
                invoiceDescription: $complete ? 'Marketplace custom title' : '  ')], $f['key'],
            invoiceCustomerName: $complete ? 'Synthetic customer' : ' ', invoiceCustomerAddress: $complete ? 'Synthetic Dubai address' : null,
            invoiceCustomerTrn: $trn);
    }

    private function metadata(Order $order): array
    {
        return ['invoice_customer_name' => 'Synthetic customer', 'invoice_customer_address' => 'Synthetic Dubai address',
            'items' => $order->items->map(fn ($item): array => ['id' => $item->id, 'invoice_description' => 'Late custom title'])->all()];
    }

    private function user(EmployeeRole $role): User
    {
        $user = User::factory()->create(['email' => Str::uuid().'@techpointzone.com']);
        Employee::factory()->for($user)->role($role)->create(['employee_id' => 'B6-'.Str::random(16), 'email' => $user->email, 'status' => true]);

        return $user->refresh();
    }

    private function grant(array $f, OrderPermission $permission, bool $allow = true): void
    {
        app(EmployeePermissionOverrideService::class)->change($f['actor']->employee, $permission->value,
            $allow ? EmployeePermissionEffect::Allow : EmployeePermissionEffect::Deny, 'Synthetic B6 permission', $f['owner']);
    }

    private function stock(array $f): array
    {
        return ['inventory' => $f['inventory']->fresh()->getRawOriginal(),
            'allocations' => DB::table('inventory_allocation_balances')->where('product_inventory_id', $f['inventory']->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'movements' => DB::table('stock_movements')->where('product_id', $f['product']->id)->count(),
            'reservations' => DB::table('inventory_reservations')->where('product_inventory_id', $f['inventory']->id)->count()];
    }
}
