<?php

namespace Tests\Feature\Orders;

use App\DTOs\Inventory\MoveToDamagedData;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\WebSalesOrderData;
use App\DTOs\Responsibilities\CreateResponsibilityAssignmentData;
use App\DTOs\Responsibilities\DeactivateResponsibilityAssignmentData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\OrderStatus;
use App\Enums\ProductCondition;
use App\Enums\ResponsibilityAssignmentMode;
use App\Enums\WebSalesChannel;
use App\Enums\WebSalesDeliveryType;
use App\Enums\WebSalesPermission;
use App\Exceptions\InventoryInvariantException;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\WebSalesOrders\Pages\CreateWebSalesOrder;
use App\Filament\Resources\WebSalesOrders\Pages\ViewWebSalesOrder;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\InventoryAllocationBalance;
use App\Models\Order;
use App\Models\OrderFulfillment;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\QcCertificate;
use App\Models\QcOrderAssignment;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Authorization\WebSalesAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\InventoryService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Orders\WebSalesService;
use App\Services\Qc\QcInspectionService;
use App\Services\ReferenceSequenceService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

/** No outer test transaction: production reference enforcement stays on throughout shipping. */
class RenewedDirectShipmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('tpz_renewed_direct_ship_test', DB::connection()->getDatabaseName());
        $this->assertStringStartsWith('8.4.', DB::selectOne('SELECT VERSION() AS version')->version);
        $this->assertSame(0, DB::transactionLevel());
        config(['reference_sequences.enforce_transaction_guard' => true]);
        $this->withoutVite();
        Exceptions::fake()->throwOnReport();
    }

    public function test_new_permission_is_default_off_for_staff_and_admin_and_old_qc_exception_does_not_grant_it(): void
    {
        $f = $this->fixture();
        $auth = app(WebSalesAuthorization::class);
        $admin = $this->user(EmployeeRole::Admin);
        foreach ([$f['actor'], $admin] as $user) {
            $this->assertFalse($auth->allows($user, WebSalesPermission::RenewedDirectShip, $f['order']));
        }
        $adminFixture = [...$f, 'actor' => $admin];
        $this->permission($adminFixture, WebSalesPermission::RenewedDirectShip->value);
        $this->assertTrue($auth->allows($admin, WebSalesPermission::RenewedDirectShip, $f['order']));
        $this->permission($adminFixture, WebSalesPermission::RenewedDirectShip->value, false);
        $this->assertFalse($auth->allows($admin, WebSalesPermission::RenewedDirectShip, $f['order']));
        $this->permission($f, 'qc.release_without_qc');
        $this->assertFalse($auth->allows($f['actor'], WebSalesPermission::RenewedDirectShip, $f['order']));
        $this->assertTrue($auth->allows($f['owner'], WebSalesPermission::RenewedDirectShip, $f['order']));
        $before = $this->snapshot($f);
        $this->reject(fn () => $this->ship($f), AuthorizationException::class);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_authorized_non_owner_ships_without_fake_qc_and_preserves_costing_and_holder_identity(): void
    {
        $f = $this->fixture(override: true);
        $qc = $this->qcCounts();
        $before = $this->snapshot($f);
        $order = $this->ship($f);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame($before['movements'] + 1, $this->snapshot($f)['movements']);
        $balance = InventoryAllocationBalance::query()->where('account_id', $f['account_id'])->where('product_inventory_id', $f['inventory']->id)->sole();
        $this->assertSame(3, $balance->allocated_quantity);
        $this->assertSame(0, $balance->reserved_quantity);
        $this->assertSame('1000.0000', $order->fulfillment->items()->sole()->inventory_unit_cost);
        $this->assertSame($qc, $this->qcCounts());
        $this->assertSame(0, $order->taxInvoices()->count());
        $audit = $this->audit($order);
        $this->assertSame($f['actor']->id, $audit->actor_user_id);
        $this->assertSame($f['actor']->employee->id, $audit->properties['employee_id']);
        $this->assertSame('web', $audit->properties['source']);
        $this->assertSame('pending_qc', $audit->properties['qc_readiness']['status']);
        $this->assertSame(1, $audit->properties['items'][0]['quantity']);
        $this->assertSame($order->reference, $audit->properties['order_reference']);
        $this->reject(fn () => $audit->update(['description' => 'not permitted']), \LogicException::class);
    }

    public function test_normal_shipping_still_requires_qc_even_when_actor_has_the_new_override_permission(): void
    {
        $f = $this->fixture(override: true);
        $before = $this->snapshot($f);
        $this->reject(fn () => app(WebSalesService::class)->ship($f['order'], (string) Str::uuid(), $f['actor']), AuthorizationException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(0, $this->snapshot($f)['override_audits']);
    }

    public function test_reason_is_required_and_explicit_deny_and_fulfillment_permissions_are_enforced(): void
    {
        $f = $this->fixture(override: true);
        $before = $this->snapshot($f);
        $this->reject(fn () => $this->ship($f, reason: '  '), ValidationException::class);
        $this->permission($f, WebSalesPermission::RenewedDirectShip->value, false);
        $this->reject(fn () => $this->ship($f), AuthorizationException::class);
        $this->permission($f, WebSalesPermission::RenewedDirectShip->value);
        $this->permission($f, 'order.fulfill', false);
        $this->reject(fn () => $this->ship($f), AuthorizationException::class);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_ended_responsibility_blocks_shipping_despite_retained_reservation_and_allocation(): void
    {
        $f = $this->fixture(override: true);
        app(ResponsibilityAssignmentService::class)->deactivate($f['assignment'], new DeactivateResponsibilityAssignmentData('Synthetic responsibility end'), $f['owner']);
        $before = $this->snapshot($f);
        $this->reject(fn () => $this->ship($f), AuthorizationException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(4, InventoryAllocationBalance::query()->where('account_id', $f['account_id'])->where('product_inventory_id', $f['inventory']->id)->value('allocated_quantity'));
    }

    public function test_repeated_same_key_returns_one_fulfillment_and_one_audit_without_extra_deduction(): void
    {
        $f = $this->fixture(override: true);
        $key = (string) Str::uuid();
        $first = $this->ship($f, $key);
        $before = $this->snapshot($f);
        $second = app(WebSalesService::class)->directShipRenewed($first->fresh(), $key, 'Repeated approved synthetic retry', $f['actor']);
        $this->assertSame($first->fulfillment->id, $second->fulfillment->id);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(1, $before['fulfillments']);
        $this->assertSame(1, $before['override_audits']);
    }

    public function test_a_normal_shipment_cannot_be_replayed_as_a_recorded_qc_override(): void
    {
        $f = $this->fixture(override: true, condition: ProductCondition::New);
        $key = (string) Str::uuid();
        $order = app(WebSalesService::class)->ship($f['order'], $key, $f['actor']);
        $before = $this->snapshot($f);
        $this->reject(fn () => app(WebSalesService::class)->directShipRenewed($order, $key, 'Cannot relabel an existing shipment', $f['actor']), ValidationException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(0, $before['override_audits']);
    }

    public function test_inventory_failure_after_posting_rolls_back_fulfillment_stock_ledger_and_override_audit(): void
    {
        $f = $this->fixture(override: true);
        $before = $this->snapshot($f);
        $sequences = DB::table('reference_sequences')->pluck('next_value', 'key')->all();
        $real = app(InventoryService::class);
        $this->mock(InventoryService::class, function ($mock) use ($real): void {
            $mock->shouldReceive('fulfillOrderItem')->once()->andReturnUsing(function (...$arguments) use ($real): never {
                $real->fulfillOrderItem(...$arguments);
                throw new RuntimeException('Synthetic failure after stock posting');
            });
        });
        $this->reject(fn () => $this->ship($f), RuntimeException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(OrderStatus::Reserved, $f['order']->fresh()->status);
        $afterSequences = DB::table('reference_sequences')->pluck('next_value', 'key')->all();
        $this->assertTrue(collect($afterSequences)->contains(fn ($value, $key): bool => (int) $value > (int) ($sequences[$key] ?? 0)), 'Reference values reserved before the failed transaction must not roll back or be reused.');
    }

    public function test_known_failed_rework_qc_remains_blocked_without_mutation(): void
    {
        $f = $this->fixture(override: true);
        $inspection = app(QcInspectionService::class)->start([
            'product_id' => $f['product']->id, 'warehouse_id' => $f['inventory']->warehouse_id,
            'serial' => 'SYNTHETIC-RDS-'.Str::random(12), 'features' => [], 'idempotency_key' => (string) Str::uuid(),
        ], $f['owner']);
        $inspection->update(['order_id' => $f['order']->id, 'order_item_id' => $f['order']->items()->sole()->id, 'status' => 'rework_required']);
        $before = $this->snapshot($f);
        $this->reject(fn () => $this->ship($f), ValidationException::class);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_override_does_not_accept_an_existing_cross_warehouse_qc_assignment(): void
    {
        $f = $this->fixture(override: true);
        $otherWarehouse = Warehouse::factory()->create();
        $inspection = app(QcInspectionService::class)->start([
            'product_id' => $f['product']->id, 'warehouse_id' => $otherWarehouse->id,
            'serial' => 'SYNTHETIC-RDS-LOCATION-'.Str::random(10), 'features' => [], 'idempotency_key' => (string) Str::uuid(),
        ], $f['owner']);
        // Deliberately inconsistent synthetic legacy linkage: the override may
        // waive incomplete QC, but must not accept a device from another location.
        $certificate = QcCertificate::query()->create([
            'inspection_id' => $inspection->id, 'device_id' => $inspection->device_id, 'version' => 1,
            'public_token' => bin2hex(random_bytes(32)), 'snapshot' => [], 'certified_at' => now(),
        ]);
        QcOrderAssignment::query()->create([
            'order_id' => $f['order']->id, 'order_item_id' => $f['order']->items()->sole()->id,
            'qc_device_id' => $inspection->device_id, 'active_device_id' => $inspection->device_id,
            'qc_certificate_id' => $certificate->id, 'certificate_version' => 1,
            'assigned_by_user_id' => $f['owner']->id, 'assigned_at' => now(),
        ]);
        $before = $this->snapshot($f);
        $this->reject(fn () => $this->ship($f), ValidationException::class);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_new_product_condition_does_not_gain_a_qc_override_path(): void
    {
        $f = $this->fixture(override: true, condition: ProductCondition::New);
        $this->assertFalse(app(WebSalesService::class)->canDirectShipRenewed($f['order'], $f['actor']));
        $before = $this->snapshot($f);
        $this->reject(fn () => $this->ship($f), ValidationException::class);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_mobile_action_requires_confirmation_and_reason_and_audits_mobile_source(): void
    {
        $f = $this->fixture(override: true);
        $url = '/api/mobile/v1/workspace/orders/'.$f['order']->id;
        $this->withToken($f['actor']->createToken('Renewed direct QA')->plainTextToken);
        $detail = $this->getJson($url)->assertOk();
        $this->assertContains('direct-ship-qc-override', array_column($detail->json('data.actions'), 'key'));
        $before = $this->snapshot($f);
        $data = ['idempotency_key' => (string) Str::uuid(), 'reason' => 'Authorized mobile synthetic direct shipment'];
        $this->postJson($url.'/direct-ship-qc-override', $data)->assertUnprocessable();
        $this->assertSame($before, $this->snapshot($f));
        $this->postJson($url.'/direct-ship-qc-override', $data + ['confirmed' => true])->assertOk()->assertJsonPath('data.status', 'fulfilled');
        $this->assertSame('mobile', $this->audit($f['order'])->properties['source']);
    }

    public function test_mobile_and_web_reauthorize_and_hide_unauthorized_override_actions(): void
    {
        $f = $this->fixture();
        $this->withToken($f['actor']->createToken('Denied direct QA')->plainTextToken);
        $url = '/api/mobile/v1/workspace/orders/'.$f['order']->id;
        $detail = $this->getJson($url)->assertOk();
        $this->assertNotContains('direct-ship-qc-override', array_column($detail->json('data.actions'), 'key'));
        $this->postJson($url.'/direct-ship-qc-override', ['idempotency_key' => (string) Str::uuid(), 'reason' => 'Forbidden request', 'confirmed' => true])->assertForbidden();
        Livewire::actingAs($f['actor'])->test(ViewWebSalesOrder::class, ['record' => $f['order']->id])->assertActionHidden('directShipRenewed');
        $this->assertSame(0, $this->snapshot($f)['fulfillments']);
    }

    public function test_filament_confirmation_uses_the_authorized_existing_shipment_service(): void
    {
        $f = $this->fixture(override: true);
        Livewire::actingAs($f['actor'])->test(ViewWebSalesOrder::class, ['record' => $f['order']->id])
            ->assertActionVisible('directShipRenewed')
            ->callAction('directShipRenewed', data: ['idempotency_key' => (string) Str::uuid(), 'reason' => 'Authorized synthetic Filament shipment'])
            ->assertHasNoActionErrors()->assertNotified('Shipped (QC Override)');
        $this->assertSame(OrderStatus::Fulfilled, $f['order']->fresh()->status);
        $this->assertSame(1, $this->snapshot($f)['override_audits']);
    }

    public function test_workspace_popup_requires_reason_before_direct_shipment(): void
    {
        $f = $this->fixture(override: true);
        $this->actingAs($f['actor']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
        Livewire::test(SalesWorkspace::class)->call('openOrderQuickView', 'webSales', $f['order']->id)
            ->assertSee('Ship with QC Override')->call('prepareQuickViewWebSale', 'direct_ship_qc_override')
            ->call('submitQuickViewWebSale')->assertHasErrors(['webSaleQcOverrideReason' => 'required'])
            ->set('webSaleQcOverrideReason', 'Authorized synthetic Workspace shipment')
            ->call('submitQuickViewWebSale')->assertHasNoErrors()->assertNotified('Shipped (QC Override)');
        $this->assertSame(OrderStatus::Fulfilled, $f['order']->fresh()->status);
    }

    public function test_concurrent_requests_share_one_fulfillment_and_one_inventory_deduction(): void
    {
        $f = $this->fixture(override: true);
        $key = (string) Str::uuid();
        $command = [PHP_BINARY, base_path('tests/Support/RenewedDirectShipmentWorker.php'), (string) $f['order']->id, (string) $f['actor']->id, $key];
        $first = new Process($command, base_path(), timeout: 60);
        $second = new Process($command, base_path(), timeout: 60);
        $first->start();
        $second->start();
        $first->wait();
        $second->wait();
        $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
        $this->assertTrue($second->isSuccessful(), $second->getErrorOutput());
        $this->assertSame(json_decode($first->getOutput(), true)['fulfillment_id'], json_decode($second->getOutput(), true)['fulfillment_id']);
        $this->assertSame(1, $this->snapshot($f)['fulfillments']);
        $this->assertSame(1, $this->snapshot($f)['override_audits']);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
    }

    public function test_supplier_direct_keeps_its_separate_permission_and_receipt_cost_without_consuming_warehouse_stock(): void
    {
        $f = $this->fixture(override: true);
        $supplier = Supplier::factory()->create();
        $f['order'] = app(WebSalesService::class)->createConfirmed(new WebSalesOrderData(
            'Synthetic direct renewed QA', '+971 50 000 0000', WebSalesChannel::WhatsApp,
            WebSalesDeliveryType::Courier, 'Synthetic Courier', 'RDS-DIRECT-'.Str::random(10),
            [new OrderItemData(productId: $f['product']->id, quantity: 1, sellingPrice: '1500.00',
                sourceType: 'manual_sourced', supplierId: $supplier->id, sourceMode: 'supplier_direct',
                actualUnitCost: '900.00', purchaseCurrency: 'AED', purchasedOn: today()->toDateString())], (string) Str::uuid(),
        ), $f['actor']);
        $before = $this->snapshot($f);
        $this->reject(fn () => $this->ship($f), AuthorizationException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->permission($f, WebSalesPermission::SupplierDirectShip->value);
        $order = $this->ship($f);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame($before['stock'], $f['inventory']->fresh()->getAttributes());
        $this->assertSame($before['allocations'], $this->snapshot($f)['allocations']);
        $this->assertSame('900.0000', $order->fulfillment->items()->sole()->inventory_unit_cost);
        $this->assertSame('direct_to_customer', $order->manualSourcingLines()->sole()->purchaseReceipt->custody_mode);
        $this->assertSame(0, $order->taxInvoices()->count());
        $this->assertSame(1, $this->snapshot($f)['override_audits']);
    }

    public function test_released_reservation_and_damaged_stock_cannot_be_shipped_through_the_override(): void
    {
        $f = $this->fixture(override: true);
        $inventory = app(InventoryService::class);
        $reference = app(ReferenceSequenceService::class)->nextStockMovementReference();
        DB::transaction(fn () => $inventory->releaseOrderReservation($f['order']->items()->sole()->reservation, $f['owner'], $reference,
            (string) Str::uuid(), (string) Str::uuid(), 'Synthetic released reservation'));
        $inventory->markDamaged(new MoveToDamagedData($f['inventory']->id, 5, 'Synthetic damaged stock', (string) Str::uuid()), $f['owner']);
        $this->assertSame(0, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(5, $f['inventory']->fresh()->damaged_quantity);
        $before = $this->snapshot($f);
        $this->reject(fn () => $this->ship($f), InventoryInvariantException::class);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_creation_override_reserves_and_ships_once_and_preserves_delivery_lifecycle(): void
    {
        $f = $this->fixture(override: true);
        $data = new WebSalesOrderData('Creation QC customer', '+971500000001', WebSalesChannel::Website,
            WebSalesDeliveryType::Courier, 'Courier', null,
            [new OrderItemData($f['product']->id, 1, '1500.00')], (string) Str::uuid());
        $service = app(WebSalesService::class);
        $order = $service->createAndDirectShipRenewed($data, $f['actor'], 'Owner approved physical shipment without QR', true);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame(WebSalesChannel::Website, $order->web_sales_channel);
        $this->assertNull($order->delivered_at);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(1, $f['inventory']->fresh()->reserved_quantity); // The earlier order remains reserved.
        $before = $this->snapshot($f);
        $this->assertSame($order->id, $service->createAndDirectShipRenewed($data, $f['actor'], 'Owner approved physical shipment without QR', true)->id);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(1, $order->fulfillment()->count());
        $this->assertSame(1, $this->audits($order)->count());
        $differentChannel = new WebSalesOrderData($data->customerName, $data->customerPhone, WebSalesChannel::WalkIn,
            WebSalesDeliveryType::ShopPickup, null, null, $data->items, $data->idempotencyKey);
        $this->reject(fn () => $service->createAndDirectShipRenewed($differentChannel, $f['actor'], 'Physical dispatch approved', true), HttpException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertNotNull($service->deliver($order, $f['actor'])->delivered_at);
    }

    public function test_creation_override_requires_web_capability_reason_and_explicit_confirmation(): void
    {
        $f = $this->fixture();
        $data = new WebSalesOrderData('Creation QC customer', '+971500000001', WebSalesChannel::Website,
            WebSalesDeliveryType::Courier, 'Courier', null,
            [new OrderItemData($f['product']->id, 1, '1500.00')], (string) Str::uuid());
        $service = app(WebSalesService::class);
        $before = $this->snapshot($f);
        $this->reject(fn () => $service->createAndDirectShipRenewed($data, $f['actor'], 'Physical dispatch approved', true), AuthorizationException::class);
        $this->permission($f, WebSalesPermission::RenewedDirectShip->value);
        $this->reject(fn () => $service->createAndDirectShipRenewed($data, $f['actor'], '', true), ValidationException::class);
        $this->reject(fn () => $service->createAndDirectShipRenewed($data, $f['actor'], 'Physical dispatch approved', false), ValidationException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertFalse(Order::query()->where('idempotency_key', $data->idempotencyKey)->exists());
    }

    public function test_creation_form_surfaces_required_waiver_fields_without_creating_order(): void
    {
        $f = $this->fixture(override: true);
        $this->actingAs($f['actor']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $key = (string) Str::uuid();
        Livewire::test(CreateWebSalesOrder::class)->fillForm([
            'customer_name' => 'QC creation form customer', 'customer_phone' => '+971500000001',
            'web_sales_channel' => WebSalesChannel::Website->value, 'delivery_type' => WebSalesDeliveryType::Courier->value,
            'courier_name' => 'Courier', 'idempotency_key' => $key,
        ])->set('data.items', ['line' => ['product_id' => $f['product']->id, 'source_type' => 'existing_product', 'quantity' => 1, 'selling_price' => '1500.00']])
            ->assertSee('Save as Shipped (QC Override)')
            ->callAction(TestAction::make('saveDirectShipQcOverride')->schemaComponent('form-actions', 'content'))
            ->assertHasErrors(['data.qc_override_reason', 'data.confirm_qc_override']);
        $this->assertFalse(Order::query()->where('idempotency_key', $key)->exists());
        $this->assertSame(5, $f['inventory']->fresh()->available_quantity);
    }

    public function test_creation_controls_follow_product_condition_and_override_permission(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['actor']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::test(CreateWebSalesOrder::class)
            ->set('data.items', ['line' => ['product_id' => $f['product']->id, 'source_type' => 'existing_product']]);
        $component->assertDontSee('Save as Shipped (QC Override)')->assertDontSee('Complete Sale');
        $this->permission($f, WebSalesPermission::RenewedDirectShip->value);
        Livewire::test(CreateWebSalesOrder::class)
            ->set('data.items', ['line' => ['product_id' => $f['product']->id, 'source_type' => 'existing_product']])
            ->assertSee('Save as Shipped (QC Override)')->assertSee('QC Override Reason');
        $f['product']->update(['condition' => ProductCondition::New]);
        Livewire::test(CreateWebSalesOrder::class)
            ->set('data.items', ['line' => ['product_id' => $f['product']->id, 'source_type' => 'existing_product']])
            ->assertDontSee('Save as Shipped (QC Override)')->assertSee('Complete Sale');
    }

    private function fixture(bool $override = false, ProductCondition $condition = ProductCondition::Renewed): array
    {
        $owner = $this->user(EmployeeRole::Owner);
        $actor = $this->user(EmployeeRole::Staff);
        $product = Product::factory()->create(['condition' => $condition]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id,
            'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
            'available_quantity' => 5, 'reserved_quantity' => 0, 'average_cost' => '1000.0000']);
        $assignment = app(ResponsibilityAssignmentService::class)->create(new CreateResponsibilityAssignmentData(
            employeeId: $actor->employee->id, mode: ResponsibilityAssignmentMode::Scope, brandId: null, platformId: null,
            productId: $product->id, productInventoryId: null, assignedQuantity: null, effectiveAt: now()->subMinute()->toDateTimeString(),
            reason: 'Synthetic current renewed shipment responsibility', notes: null, idempotencyKey: (string) Str::uuid(),
        ), $owner);
        $f = compact('owner', 'actor', 'product', 'inventory', 'assignment');
        $this->permission($f, 'order.fulfill');
        if ($override) {
            $this->permission($f, WebSalesPermission::RenewedDirectShip->value);
        }
        $allocation = app(InventoryAllocationService::class);
        $allocation->ensureShadowCoverage($inventory, $owner);
        $account = $allocation->employeeAccount($actor->employee->id);
        $allocation->reconcile($inventory, $account, 4, $owner, 'Synthetic holder allocation');
        $f['account_id'] = $account->id;
        $f['order'] = app(WebSalesService::class)->createConfirmed(new WebSalesOrderData(
            'Synthetic Renewed Direct QA', '+971 50 000 0000', WebSalesChannel::Website,
            WebSalesDeliveryType::Courier, 'Synthetic Courier', 'SYNTHETIC-RDS-'.Str::random(10),
            [new OrderItemData($product->id, 1, '1500.00')], (string) Str::uuid(),
        ), $actor);

        return $f;
    }

    private function ship(array $f, ?string $key = null, string $reason = 'Explicit synthetic renewed shipment approval'): Order
    {
        return app(WebSalesService::class)->directShipRenewed($f['order'], $key ?? (string) Str::uuid(), $reason, $f['actor']);
    }

    private function snapshot(array $f): array
    {
        return [
            'stock' => $f['inventory']->fresh()->getAttributes(),
            'allocations' => DB::table('inventory_allocation_balances')->where('product_inventory_id', $f['inventory']->id)->orderBy('account_id')->get()->map(fn ($row) => (array) $row)->all(),
            'movements' => DB::table('stock_movements')->where('product_id', $f['product']->id)->count(),
            'allocation_events' => DB::table('inventory_allocation_events')->where('product_inventory_id', $f['inventory']->id)->count(),
            'fulfillments' => OrderFulfillment::query()->where('order_id', $f['order']->id)->count(),
            'override_audits' => $this->audits($f['order'])->count(),
            'reservations' => DB::table('inventory_reservations')->whereIn('order_item_id', $f['order']->items()->select('id'))->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    private function audits(Order $order)
    {
        return ActivityLog::query()->where('event', 'web_sales.renewed_direct_shipped_qc_override')->where('subject_type', $order->getMorphClass())->where('subject_id', $order->id);
    }

    private function audit(Order $order): ActivityLog
    {
        return $this->audits($order)->sole();
    }

    private function qcCounts(): array
    {
        return collect(['qc_devices', 'qc_inspections', 'qc_certificates', 'qc_order_assignments'])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }

    private function permission(array $f, string $key, bool $allow = true): void
    {
        app(EmployeePermissionOverrideService::class)->change($f['actor']->employee, $key, $allow ? EmployeePermissionEffect::Allow : EmployeePermissionEffect::Deny, 'Synthetic renewed direct QA', $f['owner']);
    }

    private function user(EmployeeRole $role): User
    {
        $user = User::factory()->create(['email' => Str::uuid().'@techpointzone.com']);
        Employee::factory()->for($user)->role($role)->create(['employee_id' => 'RDS-'.Str::random(20), 'email' => $user->email, 'status' => true]);

        return $user->refresh();
    }

    private function reject(callable $operation, string $expected): void
    {
        try {
            $operation();
            $this->fail('The unsafe operation was unexpectedly accepted.');
        } catch (Throwable $exception) {
            $this->assertInstanceOf($expected, $exception);
        }
    }
}
