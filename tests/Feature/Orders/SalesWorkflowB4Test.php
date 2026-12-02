<?php

namespace Tests\Feature\Orders;

use App\DTOs\Orders\CancelOrderData;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Orders\WebSalesOrderData;
use App\DTOs\Responsibilities\CreateResponsibilityAssignmentData;
use App\DTOs\Responsibilities\DeactivateResponsibilityAssignmentData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Enums\ProductCondition;
use App\Enums\ResponsibilityAssignmentMode;
use App\Enums\WebSalesChannel;
use App\Enums\WebSalesDeliveryType;
use App\Enums\WebSalesPermission;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Orders\Schemas\OrderForm;
use App\Filament\Resources\TaxInvoices\Pages\ListTaxInvoices;
use App\Filament\Resources\WebSalesOrders\Pages\ViewWebSalesOrder;
use App\Filament\Resources\WebSalesOrders\WebSalesOrderResource;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\InventoryService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Orders\OrderAmendmentService;
use App\Services\Orders\OrderReadService;
use App\Services\Orders\OrderService;
use App\Services\Orders\SalesOrderQueryService;
use App\Services\Orders\WebSalesReadService;
use App\Services\Orders\WebSalesService;
use App\Services\Qc\RenewedQcDispatchService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

/** Committed synthetic fixtures, with production reference protection throughout creation. */
class SalesWorkflowB4Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('tpz_platform_direct_ship_test', DB::connection()->getDatabaseName());
        $this->assertStringStartsWith('8.4.', DB::selectOne('SELECT VERSION() AS version')->version);
        $this->assertSame(0, DB::transactionLevel());
        config(['reference_sequences.enforce_transaction_guard' => true]);
        Exceptions::fake()->throwOnReport();
        $this->withoutVite();
    }

    public function test_creation_override_posts_once_through_existing_reservation_and_fulfillment(): void
    {
        $f = $this->fixture();
        $order = $this->createOverride($f);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame(1, $order->fulfillment()->count());
        $this->assertSame(1, $order->items()->sole()->reservations()->count());
        $this->assertSame(0, $order->taxInvoices()->count());
        $this->assertSame(3, DB::table('inventory_allocation_balances')->where('product_inventory_id', $f['inventory']->id)->where('account_id', $f['account']->id)->value('allocated_quantity'));
        $this->assertSame(1, ActivityLog::query()->where('subject_id', $order->id)->where('event', 'order.platform_renewed_direct_shipped_qc_override')->count());
        $before = $this->snapshot($f);
        $this->assertSame($order->id, $this->createOverride($f)->id);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_creation_failure_after_stock_posting_rolls_back_order_reservation_and_ledger(): void
    {
        $f = $this->fixture();
        $before = $this->snapshot($f);
        $real = app(InventoryService::class);
        $this->mock(InventoryService::class, function ($mock) use ($real): void {
            $mock->shouldReceive('reserveOrderItem')->once()->andReturnUsing(fn (...$arguments) => $real->reserveOrderItem(...$arguments));
            $mock->shouldReceive('fulfillOrderItem')->once()->andReturnUsing(function (...$arguments) use ($real): never {
                $real->fulfillOrderItem(...$arguments);
                throw new RuntimeException('Synthetic B4 post-stock failure');
            });
        });
        $this->reject(fn () => $this->createOverride($f), RuntimeException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(0, Order::query()->where('idempotency_key', $f['key'])->count());
    }

    public function test_permission_scope_confirmation_reason_and_non_renewed_fail_without_partial_records(): void
    {
        $f = $this->fixture();
        $before = $this->snapshot($f);
        foreach ([OrderPermission::RenewedDirectShip, OrderPermission::Create, OrderPermission::View, OrderPermission::Fulfill, OrderPermission::Reserve] as $permission) {
            $this->grant($f, $permission->value, false);
            $this->reject(fn () => $this->createOverride($f), AuthorizationException::class);
            $this->grant($f, $permission->value);
        }
        $this->reject(fn () => app(OrderService::class)->saveAndDirectShipRenewed($this->dto($f), $f['actor'], '', true), ValidationException::class);
        $this->reject(fn () => app(OrderService::class)->saveAndDirectShipRenewed($this->dto($f), $f['actor'], 'Synthetic approval', false), ValidationException::class);
        $f['product']->update(['condition' => ProductCondition::New]);
        $this->reject(fn () => $this->createOverride($f), ValidationException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(0, Order::query()->where('idempotency_key', $f['key'])->count());
        $f['product']->update(['condition' => ProductCondition::Renewed]);
        app(ResponsibilityAssignmentService::class)->deactivate($f['assignment'], new DeactivateResponsibilityAssignmentData('Synthetic B4 ended responsibility'), $f['owner']);
        $this->reject(fn () => $this->createOverride($f), ValidationException::class);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_normal_save_as_shipped_remains_blocked_for_renewed(): void
    {
        $f = $this->fixture();
        $before = $this->snapshot($f);
        $this->reject(fn () => app(OrderService::class)->saveAsShipped($this->dto($f), $f['actor']), ValidationException::class);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_creation_override_rejects_web_manual_and_another_employees_stock_sources(): void
    {
        $f = $this->fixture();
        $other = $this->user(EmployeeRole::Staff);
        $allocations = app(InventoryAllocationService::class);
        $otherAccount = $allocations->employeeAccount($other->employee->id);
        $allocations->reconcile($f['inventory'], $otherAccount, 1, $f['owner'], 'Synthetic other holder stock');
        $before = $this->snapshot($f);
        foreach ([null, WebSalesChannel::Website->value] as $web) {
            $dto = new SaveAndReserveOrderData($f['inventory']->warehouse_id, $web === null ? null : $f['platform']->id, 'SYNTHETIC-B4-'.$f['key'],
                today()->toDateString(), $f['actor']->employee->id, null, [new OrderItemData($f['product']->id, 1, '1500.00')], $f['key'], webSalesChannel: $web);
            $this->reject(fn () => app(OrderService::class)->saveAndDirectShipRenewed($dto, $f['actor'], 'Synthetic invalid channel attempt', true), ValidationException::class);
        }
        $dto = new SaveAndReserveOrderData($f['inventory']->warehouse_id, $f['platform']->id, 'SYNTHETIC-B4-'.$f['key'], today()->toDateString(),
            $f['actor']->employee->id, null, [new OrderItemData($f['product']->id, 1, '1500.00', allocationSources: [$otherAccount->id => 1])], $f['key']);
        $this->reject(fn () => app(OrderService::class)->saveAndDirectShipRenewed($dto, $f['actor'], 'Synthetic unauthorized holder attempt', true), ValidationException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(0, Order::query()->where('idempotency_key', $f['key'])->count());
    }

    public static function creationForms(): array
    {
        return [['popup'], ['full-page']];
    }

    #[DataProvider('creationForms')]
    public function test_actual_creation_forms_ship_only_through_explicit_override(string $form): void
    {
        $f = $this->fixture();
        $this->actingAs($f['actor']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        if ($form === 'popup') {
            app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
            $this->popup($f)
                ->callMountedAction(arguments: ['mode' => 'qc_override'])->assertHasNoActionErrors()->assertNotified('Shipped (QC Override)');
        } else {
            $action = ['name' => 'saveDirectShipQcOverride', 'context' => ['schemaComponent' => 'content.form-actions']];
            Livewire::test(CreateOrder::class)->fillForm($this->formData($f))->mountAction($action)->callMountedAction()->assertHasNoFormErrors();
        }
        $this->assertSame(OrderStatus::Fulfilled, Order::query()->where('idempotency_key', $f['key'])->sole()->status);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
    }

    public function test_popup_domain_validation_stays_visible_and_preserves_repeater_data(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['actor']);
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
        $before = $this->snapshot($f);
        $this->popup($f)
            ->callMountedAction(arguments: ['mode' => 'shipped'])
            ->assertActionMounted('createSalesOrder')->assertHasActionErrors(['items'])->assertNotified('Order could not be saved')
            ->assertMountedActionModalSee('Stock Reservations')
            ->assertSet('mountedActions.0.data.items.b4-line.product_id', $f['product']->id);
        $this->assertSame($before, $this->snapshot($f));
    }

    #[DataProvider('creationForms')]
    public function test_creation_ui_removes_drafts_while_internal_drafts_remain_stock_neutral(string $form): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        $data = $this->formData($f);
        $data['handled_by_employee_id'] = $f['owner']->employee->id;
        $data['items'][0]['allocation_sources'] = [['account_id' => $f['account']->id, 'quantity' => 1]];
        $before = $this->snapshot($f);
        if ($form === 'popup') {
            app(NavigationPreferenceService::class)->setWorkspaceMode($f['owner'], true);
            $this->popup($f, $data)->set('activeTab', 'orders')
                ->assertMountedActionModalDontSee('Save Draft');
        } else {
            Livewire::test(CreateOrder::class)->fillForm($data)->assertDontSee('Save Draft');
        }
        $this->assertFalse(Order::query()->where('idempotency_key', $f['key'])->exists());
        app(OrderService::class)->saveDraft($this->dto($f), $f['actor']);
        $order = Order::query()->where('idempotency_key', $f['key'])->sole();
        $this->assertSame(OrderStatus::Draft, $order->status);
        $this->assertSame(0, $order->items()->sole()->reservations()->count());
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_historical_override_outcome_does_not_falsify_operational_qc_or_pending_queue(): void
    {
        foreach ([false, true] as $web) {
            $f = $this->fixture();
            if ($web) {
                $this->grant($f, WebSalesPermission::RenewedDirectShip->value);
                $order = app(WebSalesService::class)->createConfirmed(new WebSalesOrderData('Synthetic B4 Web', '+971500000000', WebSalesChannel::Website,
                    WebSalesDeliveryType::Courier, 'Synthetic Courier', 'SYNTHETIC-B4', [new OrderItemData($f['product']->id, 1, '1500.00')], $f['key']), $f['actor']);
                $order = app(WebSalesService::class)->directShipRenewed($order, (string) Str::uuid(), 'Synthetic Web historical reason', $f['actor']);
                app(WebSalesService::class)->deliver($order, $f['actor']);
            } else {
                $order = $this->createOverride($f);
            }
            $dispatch = app(RenewedQcDispatchService::class);
            $this->assertSame('pending_qc', $dispatch->readiness($order)['status']);
            $this->assertSame(0, $dispatch->readiness($order)['assigned']);
            $this->assertSame('Shipped (QC Override)', $dispatch->shipmentOutcome($order->fresh(), $f['actor'])['label']);
            $this->assertSame('shipped_qc_override', $dispatch->presentation($order, $f['actor'])['status']);
            $this->assertSame(0, $dispatch->presentation($order, $f['actor'])['assigned']);
            $this->assertNotEmpty($dispatch->shipmentOutcome($order, $f['actor'])['reason']);
            $this->assertFalse($dispatch->queueQuery($f['owner'])->whereKey($order)->exists());
            Livewire::actingAs($f['actor'])->test($web ? ViewWebSalesOrder::class : ViewOrder::class, ['record' => $order->id])->assertSee('Shipped (QC Override)');
            $this->grant($f, $web ? WebSalesPermission::RenewedDirectShip->value : OrderPermission::RenewedDirectShip->value, false);
            $this->assertNull($dispatch->shipmentOutcome($order, $f['actor'])['reason']);
            $this->assertNull($dispatch->shipmentOutcome($order, $this->user(EmployeeRole::Staff)));
        }
    }

    public function test_standard_channel_lists_direct_urls_quick_view_and_mobile_are_isolated(): void
    {
        $f = $this->fixture();
        $standard = app(OrderService::class)->saveDraft($this->dto($f), $f['actor']);
        $f['key'] = (string) Str::uuid();
        $web = app(WebSalesService::class)->createConfirmed(new WebSalesOrderData('Synthetic B4 channel', '+971500000000', WebSalesChannel::Website,
            WebSalesDeliveryType::Courier, 'Synthetic Courier', 'B4', [new OrderItemData($f['product']->id, 1, '1500.00')], $f['key']), $f['actor']);
        $this->assertTrue(app(OrderReadService::class)->orders($f['actor'])->whereKey($web)->exists());
        $this->assertFalse(app(OrderReadService::class)->standardOrders($f['actor'])->whereKey($web)->exists());
        $this->assertTrue(app(OrderReadService::class)->standardOrders($f['actor'])->whereKey($standard)->exists());
        $this->assertTrue(app(WebSalesReadService::class)->orders($f['actor'])->whereKey($web)->exists());
        $this->actingAs($f['actor']);
        $this->assertFalse(OrderResource::canView($web));
        $this->assertSame(WebSalesOrderResource::getUrl('view', ['record' => $web]), OrderResource::getUrl('view', ['record' => $web]));
        $this->get(route('filament.admin.resources.orders.view', ['record' => $web]))->assertNotFound();
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
        $this->withToken($f['actor']->createToken('B4 channel QA')->plainTextToken);
        $this->getJson('/api/mobile/v1/workspace/orders')->assertOk()->assertJsonMissing(['id' => $web->id, 'title' => $web->reference]);
        $this->getJson('/api/mobile/v1/workspace/orders?sale_type=web')->assertOk()->assertJsonMissing(['id' => $standard->id, 'title' => $standard->reference]);
        $this->grant($f, WebSalesPermission::ViewRevenue->value, false);
        $this->getJson('/api/mobile/v1/workspace/orders/'.$web->id)->assertOk()->assertJsonMissingPath('data.fields.grand_total')->assertJsonMissingPath('data.items.0.selling_price');
        $this->grant($f, WebSalesPermission::View->value, false);
        $this->getJson('/api/mobile/v1/workspace/orders?sale_type=web')->assertForbidden();
        $this->getJson('/api/mobile/v1/workspace/orders/'.$web->id)->assertForbidden();
        // An intentionally thrown Livewire request can leave its test broker's
        // exception handler installed, so exercise it after the HTTP assertions.
        $this->reject(fn () => Livewire::test(SalesWorkspace::class)->call('openOrderQuickView', 'orders', $web->id), NotFoundHttpException::class);
    }

    public function test_mobile_creation_override_requires_confirmation_and_posts_the_same_audit(): void
    {
        $f = $this->fixture();
        $this->withToken($f['actor']->createToken('B4 creation QA')->plainTextToken);
        $data = $this->formData($f) + ['mode' => 'qc_override', 'reason' => 'Synthetic Mobile B4 approval'];
        $this->grant($f, OrderPermission::RenewedDirectShip->value, false);
        $this->postJson('/api/mobile/v1/workspace/orders', $data + ['confirmed' => true])->assertForbidden();
        $this->assertSame(0, Order::query()->where('idempotency_key', $f['key'])->count());
        $this->grant($f, OrderPermission::RenewedDirectShip->value);
        $this->postJson('/api/mobile/v1/workspace/orders', $data)->assertUnprocessable();
        $response = $this->postJson('/api/mobile/v1/workspace/orders', $data + ['confirmed' => true])->assertOk()->assertJsonPath('data.status', 'fulfilled');
        $this->assertSame('mobile', ActivityLog::query()->where('event', 'order.platform_renewed_direct_shipped_qc_override')->where('subject_id', $response->json('data.id'))->sole()->properties['source']);
    }

    public function test_popup_normal_shipment_requires_confirmation_and_retains_data_on_failure(): void
    {
        $f = $this->fixture();
        $f['product']->update(['condition' => ProductCondition::New]);
        $this->actingAs($f['actor']);
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
        $data = $this->formData($f);
        $data['confirm_physical_shipment'] = false;
        $before = $this->snapshot($f);
        $component = $this->popup($f, $data)->callMountedAction(arguments: ['mode' => 'shipped'])
            ->assertActionMounted('createSalesOrder')->assertHasActionErrors(['confirm_physical_shipment'])
            ->assertNotified('Order could not be saved');
        $this->assertSame($before, $this->snapshot($f));
        $component->set('mountedActions.0.data.confirm_physical_shipment', true)->callMountedAction(arguments: ['mode' => 'shipped'])
            ->assertHasNoActionErrors()->assertNotified('Sales Order created and shipped');
        $this->assertSame(OrderStatus::Fulfilled, Order::query()->where('idempotency_key', $f['key'])->sole()->status);
    }

    public function test_concurrent_creation_clicks_create_one_order_and_deduction(): void
    {
        $f = $this->fixture();
        $command = [PHP_BINARY, base_path('tests/Support/SalesWorkflowB4Worker.php'), (string) $f['actor']->id,
            (string) $f['product']->id, (string) $f['inventory']->warehouse_id, (string) $f['platform']->id, $f['key']];
        $first = new Process($command, base_path(), timeout: 60);
        $second = new Process($command, base_path(), timeout: 60);
        $first->start();
        $second->start();
        $first->wait();
        $second->wait();
        $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
        $this->assertTrue($second->isSuccessful(), $second->getErrorOutput());
        $this->assertSame(json_decode($first->getOutput(), true)['id'], json_decode($second->getOutput(), true)['id']);
        $this->assertSame(1, Order::query()->where('idempotency_key', $f['key'])->count());
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
    }

    public static function deniedWebDraftPermissions(): array
    {
        return [[WebSalesPermission::View->value], [WebSalesPermission::Update->value]];
    }

    #[DataProvider('deniedWebDraftPermissions')]
    public function test_web_draft_update_requires_web_permissions_in_mobile_and_shared_service(string $denied): void
    {
        $f = $this->fixture();
        $order = $this->webDraft($f);
        $this->grant($f, OrderPermission::UpdateDraft->value);
        $this->grant($f, $denied, false);
        $this->assertTrue(app(OrderAuthorization::class)->allows($f['actor'], OrderPermission::UpdateDraft, $order));
        $before = $this->orderSnapshot($f, $order);
        $this->withToken($f['actor']->createToken('B4 draft denial')->plainTextToken);
        $payload = $this->webUpdatePayload($f);
        $payload['items'][0]['product_id'] = Product::factory()->create()->id;
        $payload['items'][0]['quantity'] = 3;
        $payload['items'][0]['selling_price'] = '999.00';
        $this->putJson('/api/mobile/v1/workspace/orders/'.$order->id, $payload)->assertForbidden();
        $this->assertSame($before, $this->orderSnapshot($f, $order));
        $this->reject(fn () => app(OrderService::class)->saveDraft($this->webDraftData($f, quantity: 3), $f['actor'], $order), AuthorizationException::class);
        $this->assertSame($before, $this->orderSnapshot($f, $order));
    }

    public static function crossChannelUpdates(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('crossChannelUpdates')]
    public function test_existing_drafts_cannot_change_between_standard_and_web_channels(bool $web): void
    {
        $f = $this->fixture();
        $order = $web ? $this->webDraft($f) : app(OrderService::class)->saveDraft($this->dto($f), $f['actor']);
        $before = $this->orderSnapshot($f, $order);
        $this->withToken($f['actor']->createToken('B4 channel edit denial')->plainTextToken);
        $payload = $this->webUpdatePayload($f);
        $payload['web_sales_channel'] = $web ? null : WebSalesChannel::Website->value;
        $payload['items'][0]['quantity'] = 2;
        $this->putJson('/api/mobile/v1/workspace/orders/'.$order->id, $payload)->assertUnprocessable()->assertJsonValidationErrors(['web_sales_channel']);
        $this->assertSame($before, $this->orderSnapshot($f, $order));
        $data = $web ? $this->dto($f) : $this->webDraftData($f);
        $this->reject(fn () => app(OrderService::class)->saveDraft($data, $f['actor'], $order), ValidationException::class);
        $this->assertSame($before, $this->orderSnapshot($f, $order));
    }

    public function test_web_update_omitted_channel_is_preserved_and_authorized_web_channel_edits_work(): void
    {
        $f = $this->fixture();
        $order = $this->webDraft($f);
        $stock = $this->snapshot($f);
        $this->withToken($f['actor']->createToken('B4 authorized draft edit')->plainTextToken);
        $payload = $this->webUpdatePayload($f);
        unset($payload['web_sales_channel']);
        $payload['items'][0]['quantity'] = 2;
        $this->putJson('/api/mobile/v1/workspace/orders/'.$order->id, $payload)->assertOk();
        $this->assertSame(WebSalesChannel::Website, $order->fresh()->web_sales_channel);
        $this->assertSame(2, $order->items()->sole()->ordered_quantity);
        $payload['web_sales_channel'] = WebSalesChannel::WhatsApp->value;
        $this->putJson('/api/mobile/v1/workspace/orders/'.$order->id, $payload)->assertOk();
        $this->assertSame(WebSalesChannel::WhatsApp, $order->fresh()->web_sales_channel);
        $this->assertSame($stock, $this->snapshot($f));
    }

    public function test_standard_draft_update_is_independent_of_web_denials(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveDraft($this->dto($f), $f['actor']);
        $this->grant($f, WebSalesPermission::View->value, false);
        $this->grant($f, WebSalesPermission::Update->value, false);
        $before = $this->snapshot($f);
        $this->withToken($f['actor']->createToken('B4 standard draft edit')->plainTextToken);
        $payload = $this->formData($f);
        $payload['items'][0]['quantity'] = 2;
        $this->putJson('/api/mobile/v1/workspace/orders/'.$order->id, $payload)->assertOk();
        $this->assertNull($order->fresh()->web_sales_channel);
        $this->assertSame(2, $order->items()->sole()->ordered_quantity);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_web_update_revalidates_revoked_permission_under_the_order_lock(): void
    {
        $f = $this->fixture();
        $order = $this->webDraft($f);
        $this->grant($f, WebSalesPermission::Update->value);
        $before = $this->orderSnapshot($f, $order);
        $revoked = false;
        DB::listen(function ($query) use ($f, &$revoked): void {
            if (! $revoked && str_contains(strtolower($query->sql), 'from `orders`') && str_contains(strtolower($query->sql), 'for update')) {
                $revoked = true;
                DB::table('employee_permission_overrides')->where('employee_id', $f['actor']->employee->id)
                    ->where('permission_key', WebSalesPermission::Update->value)->update(['effect' => EmployeePermissionEffect::Deny->value]);
            }
        });
        $this->reject(fn () => app(OrderService::class)->saveDraft($this->webDraftData($f, quantity: 2), $f['actor'], $order), AuthorizationException::class);
        $this->assertTrue($revoked);
        $this->assertSame($before, $this->orderSnapshot($f, $order));
    }

    public static function webMutationActions(): array
    {
        $cases = [];
        foreach (['reserve', 'fulfill', 'cancel', 'amend', 'correct-shipped'] as $action) {
            $cases[$action.' view denied'] = [$action, WebSalesPermission::View->value];
            $cases[$action.' action denied'] = [$action, $action === 'cancel' ? WebSalesPermission::Cancel->value : WebSalesPermission::Update->value];
        }

        return $cases;
    }

    #[DataProvider('webMutationActions')]
    public function test_mobile_web_mutations_require_channel_permissions_before_any_changes(string $action, string $denied): void
    {
        $f = $this->fixture();
        $f['product']->update(['condition' => ProductCondition::New]);
        $order = $this->webDraft($f);
        if ($action !== 'reserve') {
            $order = app(OrderService::class)->reserveDraft($order, $f['actor']);
        }
        if ($action === 'correct-shipped') {
            $order = app(WebSalesService::class)->ship($order, (string) Str::uuid(), $f['actor']);
        }
        $this->grant($f, $denied, false);
        $before = $this->orderSnapshot($f, $order);
        $this->withToken($f['actor']->createToken('B4 Web action denial')->plainTextToken);
        $payload = ['idempotency_key' => (string) Str::uuid(), 'reason' => 'Synthetic B4 action review', 'external_order_number' => 'SYNTHETIC-ACTION-'.Str::uuid()];
        $this->postJson('/api/mobile/v1/workspace/orders/'.$order->id.'/'.$action, $payload)->assertForbidden();
        $this->assertSame($before, $this->orderSnapshot($f, $order));
        $this->reject(fn () => match ($action) {
            'reserve' => app(OrderService::class)->reserveDraft($order, $f['actor']),
            'fulfill' => app(OrderService::class)->fulfill($order, $payload['idempotency_key'], $f['actor']),
            'cancel' => app(OrderService::class)->cancel($order, new CancelOrderData($payload['reason'], $payload['idempotency_key']), $f['actor']),
            'amend' => app(OrderAmendmentService::class)->amend($order, $payload, $f['actor']),
            'correct-shipped' => app(OrderAmendmentService::class)->correctShipped($order, $payload, $f['actor']),
        }, AuthorizationException::class);
        $this->assertSame($before, $this->orderSnapshot($f, $order));
        if ($denied !== WebSalesPermission::View->value) {
            $keys = array_column($this->getJson('/api/mobile/v1/workspace/orders/'.$order->id)->assertOk()->json('data.actions'), 'key');
            $this->assertNotContains($action, $keys);
        }
        // The same valid request succeeds once the independent permission is restored.
        $this->grant($f, $denied);
        $url = '/api/mobile/v1/workspace/orders/'.$order->id.'/'.$action;
        $this->postJson($url, $payload)->assertOk();
        if ($action === 'cancel') {
            $after = $this->orderSnapshot($f, $order);
            $this->postJson($url, $payload)->assertOk();
            $this->assertSame($after, $this->orderSnapshot($f, $order));
        }
    }

    #[DataProvider('creationForms')]
    public function test_b5_dynamic_override_controls_follow_products_platform_and_clear_stale_state(string $form): void
    {
        $f = $this->fixture();
        $new = Product::factory()->create(['condition' => ProductCondition::New]);
        app(ResponsibilityAssignmentService::class)->create(new CreateResponsibilityAssignmentData(employeeId: $f['actor']->employee->id, mode: ResponsibilityAssignmentMode::Scope,
            brandId: null, platformId: null, productId: $new->id, productInventoryId: null, assignedQuantity: null, effectiveAt: now()->subMinute()->toDateTimeString(), reason: 'Synthetic B5 scope', notes: null, idempotencyKey: (string) Str::uuid()), $f['owner']);
        $this->actingAs($f['actor']);
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
        $component = $form === 'popup' ? $this->popup($f) : Livewire::test(CreateOrder::class)->fillForm($this->formData($f));
        $prefix = $form === 'popup' ? 'mountedActions.0.data' : 'data';
        $line = $form === 'popup' ? 'b4-line' : '0';
        $schema = $form === 'popup' ? $component->instance()->getSchema($component->instance()->getMountedActionSchemaName()) : $component->instance()->form;
        $this->assertStringContainsString('QC Override Reason', $schema->toHtml());
        $component->set($prefix.'.qc_override_reason', 'Synthetic stale B5 reason')->set($prefix.'.confirm_qc_override', true)
            ->set($prefix.'.items.'.$line.'.product_id', $new->id)
            ->assertSet($prefix.'.qc_override_reason', null)->assertSet($prefix.'.confirm_qc_override', false);
        $state = $form === 'popup' ? $component->get('mountedActions')[0]['data'] : $component->get('data');
        $this->assertFalse(OrderForm::eligibleQcOverride($state, $f['actor']));
        $component->set($prefix.'.items.'.$line.'.product_id', $f['product']->id)->set($prefix.'.qc_override_reason', 'Another synthetic reason')
            ->set($prefix.'.confirm_qc_override', true)->set($prefix.'.marketplace_platform_id', null)
            ->assertSet($prefix.'.qc_override_reason', null)->assertSet($prefix.'.confirm_qc_override', false);
        if ($form === 'popup') {
            $component->assertMountedActionModalDontSee('Save Draft')->assertMountedActionModalDontSee('Save as Shipped (QC Override)');
        } else {
            $component->assertDontSee('Save Draft')->assertDontSee('Save as Shipped (QC Override)');
        }
        $this->assertSame(0, Order::query()->where('idempotency_key', $f['key'])->count());
    }

    public function test_b5_smart_search_and_filters_use_authorized_snapshots_before_pagination(): void
    {
        $f = $this->fixture();
        $f['product']->brandRelation->update(['name' => 'Dell B5 Synthetic']);
        $f['product']->update(['name' => 'Dell Latitude 5310 Synthetic B5', 'model' => '5310']);
        $f['platform']->update(['name' => 'Amazon B5 Synthetic']);
        $order = app(OrderService::class)->saveDraft($this->dto($f), $f['actor']);
        $f['product']->update(['name' => 'Current catalog title changed']);
        $service = app(SalesOrderQueryService::class);
        foreach (['Dell 5310', 'Amazon Dell', 'Dell Renewed', $f['product']->sku, $order->reference] as $term) {
            $this->assertTrue($service->search(app(OrderReadService::class)->standardOrders($f['actor']), $term)->whereKey($order)->exists(), $term);
        }
        $query = $service->search(app(OrderReadService::class)->standardOrders($f['actor']), 'Amazon Dell');
        $this->assertTrue($service->filters($query, $f['actor'], ['platform' => (string) $f['platform']->id, 'brand' => $f['product']->brand_id, 'condition' => 'renewed', 'handler' => $f['actor']->employee->id, 'qc' => 'pending_qc'])->whereKey($order)->exists());
        $other = $this->fixture();
        app(OrderService::class)->saveDraft($this->dto($other), $other['actor']);
        $options = $service->options($f['actor']);
        $this->assertArrayHasKey($f['platform']->id, $options['platform']);
        $this->assertArrayNotHasKey($other['platform']->id, $options['platform']);
        $this->assertArrayNotHasKey($other['actor']->employee->id, $options['handler']);
        $this->actingAs($f['actor']);
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
        Livewire::test(ListOrders::class)->searchTable('Amazon Dell')->assertCanSeeTableRecords([$order])
            ->filterTable('platform', 'manual')->assertCanNotSeeTableRecords([$order])
            ->call('removeTableFilters')->assertSet('tableSearch', '')->assertCanSeeTableRecords([$order]);
        Livewire::test(SalesWorkspace::class)->set('activeTab', 'orders')->set('search', 'Amazon Dell')->set('conditionFilter', 'renewed')->assertSee($order->reference)
            ->set('platformFilter', 'manual')->assertDontSee($order->reference)->call('clearFilters')->assertSet('search', '')->assertSet('conditionFilter', '')->assertSee($order->reference);
    }

    public function test_b5_default_sort_is_newest_first_and_manual_sort_and_clear_are_preserved(): void
    {
        $f = $this->fixture();
        $first = app(OrderService::class)->saveDraft($this->dto($f), $f['actor']);
        $f['key'] = (string) Str::uuid();
        $second = app(OrderService::class)->saveDraft($this->dto($f), $f['actor']);
        $this->actingAs($f['actor']);
        Livewire::test(ListOrders::class)->assertCanSeeTableRecords([$second, $first], inOrder: true)
            ->sortTable('reference', 'asc')->assertCanSeeTableRecords([$first, $second], inOrder: true)
            ->call('removeTableFilters')->assertCanSeeTableRecords([$second, $first], inOrder: true);
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['actor'], true);
        $component = Livewire::test(SalesWorkspace::class)->set('activeTab', 'orders');
        $rows = $component->viewData('orders');
        $this->assertSame([$second->id, $first->id], $rows->getCollection()->modelKeys());
        $this->actingAs($f['owner']);
        $invoices = Livewire::test(ListTaxInvoices::class)->assertSuccessful();
        $this->assertSame('invoice_date', $invoices->instance()->getTable()->getDefaultSortColumn());
        $this->assertSame('desc', $invoices->instance()->getTable()->getDefaultSortDirection());
    }

    public function test_b5_historical_qc_missing_evidence_never_becomes_pending_dispatch_or_a_fake_pass(): void
    {
        $f = $this->fixture();
        $order = app(OrderService::class)->saveDraft($this->dto($f), $f['actor']);
        $order->update(['status' => OrderStatus::Fulfilled]); // Synthetic legacy history without a QC audit/certificate.
        $dispatch = app(RenewedQcDispatchService::class);
        $this->assertSame('QC Not Recorded', $dispatch->presentation($order->fresh(), $f['actor'])['label']);
        $this->assertSame(0, $dispatch->presentation($order->fresh(), $f['actor'])['assigned']);
        $this->assertSame('pending_qc', $dispatch->readiness($order)['status']);
        $this->assertFalse($dispatch->queueQuery($f['owner'])->whereKey($order)->exists());
        $this->assertSame(0, ActivityLog::query()->where('subject_type', $order->getMorphClass())->where('subject_id', $order->id)->where('event', 'order.platform_renewed_direct_shipped_qc_override')->count());
        $f['product']->update(['condition' => ProductCondition::New]);
        $this->assertSame('Not Required', $dispatch->presentation($order->fresh(), $f['actor'])['label']);
    }

    private function webDraftData(array $f, int $quantity = 1): SaveAndReserveOrderData
    {
        return new SaveAndReserveOrderData($f['inventory']->warehouse_id, $f['platform']->id, 'SYNTHETIC-B4-'.$f['key'], today()->toDateString(),
            $f['actor']->employee->id, 'Synthetic Web draft', [new OrderItemData($f['product']->id, $quantity, '1500.00')], $f['key'],
            webSalesChannel: WebSalesChannel::Website->value, customerName: 'Synthetic Web customer', customerPhone: '+971500000000', deliveryType: WebSalesDeliveryType::ShopPickup->value);
    }

    private function webDraft(array $f): Order
    {
        return app(OrderService::class)->saveDraft($this->webDraftData($f), $f['actor']);
    }

    private function webUpdatePayload(array $f): array
    {
        return $this->formData($f) + ['web_sales_channel' => WebSalesChannel::Website->value,
            'customer_name' => 'Synthetic Web customer', 'customer_phone' => '+971500000000', 'delivery_type' => WebSalesDeliveryType::ShopPickup->value];
    }

    private function orderSnapshot(array $f, Order $order): array
    {
        return ['order' => $order->fresh()->getRawOriginal(), 'items' => $order->items()->orderBy('id')->get()->map(fn ($item) => $item->getRawOriginal())->all(),
            'product' => $f['product']->fresh()->getRawOriginal(), 'stock' => $this->snapshot($f),
            'fulfillments' => $order->fulfillment()->count(), 'amendments' => DB::table('order_amendments')->where('order_id', $order->id)->count(),
            'audit' => ActivityLog::query()->where('subject_type', $order->getMorphClass())->where('subject_id', $order->id)->count()];
    }

    private function fixture(): array
    {
        $owner = $this->user(EmployeeRole::Owner);
        $actor = $this->user(EmployeeRole::Staff);
        $product = Product::factory()->create(['condition' => ProductCondition::Renewed]);
        $platform = MarketplacePlatform::factory()->create(['code' => 'b5-'.Str::lower(Str::random(16))]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
            'available_quantity' => 5, 'reserved_quantity' => 0, 'average_cost' => '1000.0000']);
        $assignment = app(ResponsibilityAssignmentService::class)->create(new CreateResponsibilityAssignmentData(employeeId: $actor->employee->id, mode: ResponsibilityAssignmentMode::Scope,
            brandId: null, platformId: null, productId: $product->id, productInventoryId: null, assignedQuantity: null, effectiveAt: now()->subMinute()->toDateTimeString(),
            reason: 'Synthetic B4 scope', notes: null, idempotencyKey: (string) Str::uuid()), $owner);
        $f = compact('owner', 'actor', 'product', 'platform', 'inventory', 'assignment');
        $this->grant($f, OrderPermission::Fulfill->value);
        $this->grant($f, OrderPermission::RenewedDirectShip->value);
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $account = $allocations->employeeAccount($actor->employee->id);
        $allocations->reconcile($inventory, $account, 4, $owner, 'Synthetic B4 stock fixture');

        return $f + ['account' => $account, 'key' => (string) Str::uuid()];
    }

    private function dto(array $f): SaveAndReserveOrderData
    {
        return new SaveAndReserveOrderData($f['inventory']->warehouse_id, $f['platform']->id, 'SYNTHETIC-B4-'.$f['key'], today()->toDateString(),
            $f['actor']->employee->id, 'Synthetic B4 QA', [new OrderItemData($f['product']->id, 1, '1500.00')], $f['key']);
    }

    private function popup(array $f, ?array $data = null)
    {
        $data ??= $this->formData($f);
        $items = $data['items'];
        $reason = $data['qc_override_reason'] ?? null;
        $confirmed = $data['confirm_qc_override'] ?? false;
        unset($data['items'], $data['qc_override_reason'], $data['confirm_qc_override']);

        // Match the browser: select eligible products before filling visible QC controls.
        return Livewire::test(SalesWorkspace::class)->mountAction('createSalesOrder')->fillForm($data)
            ->set('mountedActions.0.data.items', ['b4-line' => $items[0]])
            ->set('mountedActions.0.data.qc_override_reason', $reason)
            ->set('mountedActions.0.data.confirm_qc_override', $confirmed);
    }

    private function formData(array $f): array
    {
        return ['warehouse_id' => $f['inventory']->warehouse_id, 'marketplace_platform_id' => $f['platform']->id,
            'external_order_number' => 'SYNTHETIC-B4-'.$f['key'], 'order_date' => today()->toDateString(), 'handled_by_employee_id' => $f['actor']->employee->id,
            'idempotency_key' => $f['key'], 'items' => [['product_id' => $f['product']->id, 'quantity' => 1, 'selling_price' => '1500.00', 'discount_total' => '0.00', 'vat_rate' => '0.0000']],
            'qc_override_reason' => 'Synthetic authorized B4 shipment', 'confirm_qc_override' => true, 'confirm_physical_shipment' => true];
    }

    private function createOverride(array $f): Order
    {
        return app(OrderService::class)->saveAndDirectShipRenewed($this->dto($f), $f['actor'], 'Synthetic authorized B4 shipment', true);
    }

    private function grant(array $f, string $permission, bool $allow = true): void
    {
        app(EmployeePermissionOverrideService::class)->change($f['actor']->employee, $permission, $allow ? EmployeePermissionEffect::Allow : EmployeePermissionEffect::Deny, 'Synthetic B4 permissions', $f['owner']);
    }

    private function user(EmployeeRole $role): User
    {
        $user = User::factory()->create(['email' => Str::uuid().'@techpointzone.com']);
        Employee::factory()->for($user)->role($role)->create(['employee_id' => 'QA-B4-'.Str::random(16), 'email' => $user->email, 'status' => true]);

        return $user->refresh();
    }

    private function snapshot(array $f): array
    {
        return ['stock' => $f['inventory']->fresh()->getAttributes(), 'movements' => DB::table('stock_movements')->where('product_id', $f['product']->id)->count(),
            'allocations' => DB::table('inventory_allocation_balances')->where('product_inventory_id', $f['inventory']->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'events' => DB::table('inventory_allocation_events')->where('product_inventory_id', $f['inventory']->id)->count(),
            'reservations' => DB::table('inventory_reservations')->where('product_inventory_id', $f['inventory']->id)->count()];
    }

    private function reject(callable $operation, string $expected): void
    {
        try {
            $operation();
            $this->fail('Unsafe operation accepted');
        } catch (Throwable $exception) {
            $this->assertInstanceOf($expected, $exception);
        }
    }
}
