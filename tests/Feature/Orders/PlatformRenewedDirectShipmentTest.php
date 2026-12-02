<?php

namespace Tests\Feature\Orders;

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
use App\Exceptions\InvalidOrderTransitionException;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\InventoryAllocationBalance;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\QcCertificate;
use App\Models\QcOrderAssignment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\InventoryService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Orders\OrderService;
use App\Services\Orders\WebSalesService;
use App\Services\Qc\QcInspectionService;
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
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

/** Non-transactional synthetic fixtures; the production reference guard remains enabled. */
class PlatformRenewedDirectShipmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('tpz_platform_direct_ship_test', DB::connection()->getDatabaseName());
        $this->assertStringStartsWith('8.4.', DB::selectOne('SELECT VERSION() AS version')->version);
        $this->assertSame(0, DB::transactionLevel());
        config(['reference_sequences.enforce_transaction_guard' => true]);
        $this->withoutVite();
        Exceptions::fake()->throwOnReport();
    }

    public static function marketplaces(): array
    {
        return array_map(fn (string $name): array => [$name], ['Amazon', 'Noon', 'Carrefour', 'Sharaf DG', 'Microless', 'New Configured Marketplace']);
    }

    #[DataProvider('marketplaces')]
    public function test_configured_platforms_share_fulfillment_and_distinct_audit(string $name): void
    {
        $f = $this->fixture(name: $name);
        $beforeQc = $this->qcCounts();
        $result = $this->ship($f);
        $this->assertSame(OrderStatus::Fulfilled, $result->status);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $balance = InventoryAllocationBalance::query()->where('account_id', $f['account_id'])->where('product_inventory_id', $f['inventory']->id)->sole();
        $this->assertSame(3, $balance->allocated_quantity);
        $this->assertSame(0, $balance->reserved_quantity);
        $audit = $this->audits($result)->sole();
        $this->assertSame($f['platform']->id, $audit->properties['marketplace_platform_id']);
        $this->assertSame($f['platform']->name, $audit->properties['marketplace_name']);
        $this->assertSame($f['actor']->employee->id, $audit->properties['employee_id']);
        $this->assertSame('pending_qc', $audit->properties['qc_readiness']['status']);
        $this->assertSame($beforeQc, $this->qcCounts());
        $this->assertSame(0, $result->taxInvoices()->count());
        $this->assertSame('1000.0000', $result->fulfillment->items()->sole()->inventory_unit_cost);
        $this->assertSame(0, ActivityLog::query()->where('subject_id', $result->id)->where('event', 'web_sales.renewed_direct_shipped_qc_override')->count());
    }

    public function test_default_denial_admin_grant_block_and_normal_permissions(): void
    {
        $f = $this->fixture(grant: false);
        $before = $this->snapshot($f);
        $this->reject(fn () => $this->ship($f), AuthorizationException::class);
        $admin = $this->user(EmployeeRole::Admin);
        $adminFixture = [...$f, 'actor' => $admin];
        $auth = app(OrderAuthorization::class);
        $this->assertFalse($auth->allows($admin, OrderPermission::RenewedDirectShip, $f['order']));
        $this->permission($adminFixture, OrderPermission::RenewedDirectShip->value);
        $this->assertTrue($auth->allows($admin, OrderPermission::RenewedDirectShip, $f['order']));
        $this->permission($adminFixture, OrderPermission::RenewedDirectShip->value, false);
        $this->assertFalse($auth->allows($admin, OrderPermission::RenewedDirectShip, $f['order']));
        app(EmployeePermissionOverrideService::class)->change($admin->employee, OrderPermission::RenewedDirectShip->value, null, 'Synthetic Role Default reset', $f['owner']);
        $this->assertFalse($auth->allows($admin, OrderPermission::RenewedDirectShip, $f['order']));
        $this->assertTrue($auth->allows($f['owner'], OrderPermission::RenewedDirectShip, $f['order']));
        $this->permission($f, OrderPermission::RenewedDirectShip->value);
        foreach (['order.view', 'order.fulfill', OrderPermission::RenewedDirectShip->value] as $key) {
            $this->permission($f, $key, false);
            $this->reject(fn () => $this->ship($f), AuthorizationException::class);
            $this->permission($f, $key);
        }
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_channel_permissions_are_independent_even_at_shared_service_entry(): void
    {
        $platform = $this->fixture(grant: false);
        $this->permission($platform, WebSalesPermission::RenewedDirectShip->value);
        $before = $this->snapshot($platform);
        $this->reject(fn () => $this->ship($platform), AuthorizationException::class);
        $this->reject(fn () => app(WebSalesService::class)->directShipRenewed($platform['order'], (string) Str::uuid(), 'Wrong channel permission', $platform['actor']), AuthorizationException::class);
        $this->assertSame($before, $this->snapshot($platform));
        $web = $this->fixture(web: true);
        $before = $this->snapshot($web);
        $this->reject(fn () => $this->ship($web), AuthorizationException::class);
        $this->reject(fn () => app(WebSalesService::class)->directShipRenewed($web['order'], (string) Str::uuid(), 'Wrong channel permission', $web['actor']), AuthorizationException::class);
        $this->assertSame($before, $this->snapshot($web));
    }

    public function test_permission_is_checked_again_after_the_order_lock(): void
    {
        $f = $this->fixture();
        $before = $this->snapshot($f);
        $revoked = false;
        DB::listen(function ($query) use ($f, &$revoked): void {
            if (! $revoked && str_contains(strtolower($query->sql), 'from `orders`') && str_contains(strtolower($query->sql), 'for update')) {
                $revoked = true;
                // Simulate a different request changing the grant: deliberately
                // do not invalidate this request's memoized resolver here.
                DB::table('employee_permission_overrides')->where('employee_id', $f['actor']->employee->id)
                    ->where('permission_key', OrderPermission::RenewedDirectShip->value)->update(['effect' => EmployeePermissionEffect::Deny->value]);
            }
        });
        $this->reject(fn () => $this->ship($f), AuthorizationException::class);
        $this->assertTrue($revoked);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_manual_without_platform_non_renewed_and_normal_qr_path_cannot_use_the_override(): void
    {
        $f = $this->fixture();
        $service = app(OrderService::class);
        // Even the override holder still needs the normal technician QR workflow
        // when using ordinary fulfillment rather than the explicit override.
        $before = $this->snapshot($f);
        $this->reject(fn () => $service->fulfill($f['order'], (string) Str::uuid(), $f['actor']), AuthorizationException::class);
        $this->assertSame($before, $this->snapshot($f));
        $f['order']->update(['marketplace_platform_id' => null]);
        $this->assertFalse($service->canDirectShipRenewedPlatform($f['order']->fresh(), $f['owner']));
        $this->reject(fn () => $service->fulfillRenewedDirect($f['order']->fresh(), (string) Str::uuid(), $f['owner'], 'Synthetic non-Platform denial', 'web'), AuthorizationException::class);
        $f['order']->update(['marketplace_platform_id' => $f['platform']->id]);
        $f['product']->update(['condition' => ProductCondition::New]);
        $this->assertFalse($service->canDirectShipRenewedPlatform($f['order']->fresh(), $f['actor']));
        $this->reject(fn () => $this->ship($f), ValidationException::class);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_reassignment_removes_predecessor_access_without_moving_allocations(): void
    {
        $f = $this->fixture();
        app(ResponsibilityAssignmentService::class)->deactivate($f['assignment'], new DeactivateResponsibilityAssignmentData('Synthetic reassignment'), $f['owner']);
        $before = $this->snapshot($f);
        $this->reject(fn () => $this->ship($f), AuthorizationException::class);
        $successor = $this->user(EmployeeRole::Staff);
        $next = [...$f, 'actor' => $successor];
        $this->permission($next, 'order.fulfill');
        $this->permission($next, OrderPermission::RenewedDirectShip->value);
        $this->assign($successor, $f['product'], $f['platform'], $f['owner']);
        $this->assertTrue(app(OrderService::class)->canDirectShipRenewedPlatform($f['order']->fresh(), $successor));
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_failed_rework_and_cross_warehouse_qc_stay_blocked(): void
    {
        foreach ([false, true] as $wrongWarehouse) {
            $f = $this->fixture();
            $inspection = app(QcInspectionService::class)->start([
                'product_id' => $f['product']->id, 'warehouse_id' => $wrongWarehouse ? Warehouse::factory()->create()->id : $f['inventory']->warehouse_id,
                'serial' => 'SYNTHETIC-B3-'.Str::random(12), 'features' => [], 'idempotency_key' => (string) Str::uuid(),
            ], $f['owner']);
            if (! $wrongWarehouse) {
                $inspection->update(['order_id' => $f['order']->id, 'order_item_id' => $f['order']->items()->sole()->id, 'status' => 'rework_required']);
            } else {
                // Inconsistent synthetic legacy link, never created by shipment code.
                $certificate = QcCertificate::query()->create(['inspection_id' => $inspection->id, 'device_id' => $inspection->device_id,
                    'version' => 1, 'public_token' => bin2hex(random_bytes(32)), 'snapshot' => [], 'certified_at' => now()]);
                QcOrderAssignment::query()->create(['order_id' => $f['order']->id, 'order_item_id' => $f['order']->items()->sole()->id,
                    'qc_device_id' => $inspection->device_id, 'active_device_id' => $inspection->device_id, 'qc_certificate_id' => $certificate->id,
                    'certificate_version' => 1, 'assigned_by_user_id' => $f['owner']->id, 'assigned_at' => now()]);
            }
            $before = $this->snapshot($f);
            $this->reject(fn () => $this->ship($f), ValidationException::class);
            $this->assertSame($before, $this->snapshot($f));
        }
    }

    public function test_repeat_and_concurrent_confirmation_post_once(): void
    {
        $f = $this->fixture();
        $key = (string) Str::uuid();
        $command = [PHP_BINARY, base_path('tests/Support/PlatformDirectShipmentWorker.php'), (string) $f['order']->id, (string) $f['actor']->id, $key];
        $first = new Process($command, base_path(), timeout: 60);
        $second = new Process($command, base_path(), timeout: 60);
        $first->start();
        $second->start();
        $first->wait();
        $second->wait();
        $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
        $this->assertTrue($second->isSuccessful(), $second->getErrorOutput());
        $this->assertSame(json_decode($first->getOutput(), true)['fulfillment_id'], json_decode($second->getOutput(), true)['fulfillment_id']);
        $before = $this->snapshot($f);
        $this->ship($f, $key);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(1, $before['fulfillments']);
        $this->assertSame(1, $before['audits']);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
        $this->reject(fn () => $this->ship($f), InvalidOrderTransitionException::class);
        $this->assertSame($before, $this->snapshot($f));
    }

    public function test_post_stock_failure_rolls_back_the_entire_shipment(): void
    {
        $f = $this->fixture();
        $before = $this->snapshot($f);
        $real = app(InventoryService::class);
        $this->mock(InventoryService::class, function ($mock) use ($real): void {
            $mock->shouldReceive('fulfillOrderItem')->once()->andReturnUsing(function (...$arguments) use ($real): never {
                $real->fulfillOrderItem(...$arguments);
                throw new RuntimeException('Synthetic B3 post-stock failure');
            });
        });
        $this->reject(fn () => $this->ship($f), RuntimeException::class);
        $this->assertSame($before, $this->snapshot($f));
        $this->assertSame(OrderStatus::Reserved, $f['order']->fresh()->status);
    }

    public function test_mobile_platform_confirmation_and_web_permission_isolation(): void
    {
        $f = $this->fixture(grant: false);
        $this->permission($f, WebSalesPermission::RenewedDirectShip->value);
        $this->withToken($f['actor']->createToken('B3 Mobile QA')->plainTextToken);
        $url = '/api/mobile/v1/workspace/orders/'.$f['order']->id;
        $response = $this->getJson($url)->assertOk();
        $this->assertNotContains('direct-ship-qc-override', array_column($response->json('data.actions'), 'key'));
        $data = ['idempotency_key' => (string) Str::uuid(), 'reason' => 'Authorized synthetic Mobile Platform shipment'];
        $this->postJson($url.'/direct-ship-qc-override', $data + ['confirmed' => true])->assertForbidden();
        $this->permission($f, OrderPermission::RenewedDirectShip->value);
        $response = $this->getJson($url)->assertOk();
        $this->assertContains('direct-ship-qc-override', array_column($response->json('data.actions'), 'key'));
        $this->postJson($url.'/direct-ship-qc-override', $data)->assertUnprocessable();
        $this->postJson($url.'/direct-ship-qc-override', $data + ['confirmed' => true])->assertOk()->assertJsonPath('data.status', 'fulfilled');
        $this->assertSame('mobile', $this->audits($f['order'])->sole()->properties['source']);
    }

    public function test_filament_detail_and_workspace_use_the_same_confirmation(): void
    {
        $f = $this->fixture();
        Livewire::actingAs($f['actor'])->test(ViewOrder::class, ['record' => $f['order']->id])
            ->assertActionVisible('directShipRenewed')->callAction('directShipRenewed', data: [
                'idempotency_key' => (string) Str::uuid(), 'reason' => 'Authorized synthetic Platform detail shipment',
            ])->assertHasNoActionErrors()->assertNotified('Shipped (QC Override)');
        $this->assertSame(OrderStatus::Fulfilled, $f['order']->fresh()->status);
        $next = $this->fixture();
        $this->actingAs($next['actor']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($next['actor'], true);
        Livewire::test(SalesWorkspace::class)->call('openOrderQuickView', 'orders', $next['order']->id)
            ->assertSee('Ship with QC Override')->call('prepareQuickViewWebSale', 'direct_ship_qc_override')
            ->call('submitQuickViewWebSale')->assertHasErrors(['webSaleQcOverrideReason' => 'required'])
            ->set('webSaleQcOverrideReason', 'Authorized synthetic Platform Workspace shipment')
            ->call('submitQuickViewWebSale')->assertHasNoErrors()->assertNotified('Shipped (QC Override)');
        $this->assertSame(OrderStatus::Fulfilled, $next['order']->fresh()->status);
    }

    private function fixture(bool $grant = true, bool $web = false, string $name = 'Configured Platform'): array
    {
        $owner = $this->user(EmployeeRole::Owner);
        $actor = $this->user(EmployeeRole::Staff);
        $platform = MarketplacePlatform::factory()->create(['name' => $name.' Synthetic '.Str::random(10)]);
        $product = Product::factory()->create(['condition' => ProductCondition::Renewed]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id,
            'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
            'available_quantity' => 5, 'reserved_quantity' => 0, 'average_cost' => '1000.0000']);
        $assignment = $this->assign($actor, $product, $web ? null : $platform, $owner);
        $f = compact('owner', 'actor', 'platform', 'product', 'inventory', 'assignment');
        $this->permission($f, 'order.fulfill');
        if ($grant) {
            $this->permission($f, OrderPermission::RenewedDirectShip->value);
        }
        $allocation = app(InventoryAllocationService::class);
        $allocation->ensureShadowCoverage($inventory, $owner);
        $account = $allocation->employeeAccount($actor->employee->id);
        $allocation->reconcile($inventory, $account, 4, $owner, 'Synthetic B3 holder allocation');
        $f['account_id'] = $account->id;
        $items = [new OrderItemData($product->id, 1, '1500.00')];
        $f['order'] = $web ? app(WebSalesService::class)->createConfirmed(new WebSalesOrderData(
            'Synthetic Web channel isolation', '+971 50 000 0000', WebSalesChannel::Website, WebSalesDeliveryType::Courier,
            'Synthetic Courier', 'B3-'.Str::random(10), $items, (string) Str::uuid(),
        ), $actor) : app(OrderService::class)->saveAndReserve(new SaveAndReserveOrderData(
            $inventory->warehouse_id, $platform->id, 'SYNTHETIC-B3-'.Str::uuid(), today()->toDateString(),
            $actor->employee->id, 'Synthetic B3 fixture', $items, (string) Str::uuid(),
        ), $actor);

        return $f;
    }

    private function assign(User $actor, Product $product, ?MarketplacePlatform $platform, User $owner)
    {
        return app(ResponsibilityAssignmentService::class)->create(new CreateResponsibilityAssignmentData(
            employeeId: $actor->employee->id, mode: ResponsibilityAssignmentMode::Scope, brandId: null, platformId: $platform?->id,
            productId: $product->id, productInventoryId: null, assignedQuantity: null, effectiveAt: now()->subMinute()->toDateTimeString(),
            reason: 'Synthetic B3 responsibility', notes: null, idempotencyKey: (string) Str::uuid(),
        ), $owner);
    }

    private function ship(array $f, ?string $key = null): Order
    {
        return app(OrderService::class)->fulfillRenewedDirect($f['order']->fresh(), $key ?? (string) Str::uuid(), $f['actor'], 'Authorized synthetic Platform shipment', 'web');
    }

    private function permission(array $f, string $key, bool $allow = true): void
    {
        app(EmployeePermissionOverrideService::class)->change($f['actor']->employee, $key, $allow ? EmployeePermissionEffect::Allow : EmployeePermissionEffect::Deny, 'Synthetic B3 QA', $f['owner']);
    }

    private function user(EmployeeRole $role): User
    {
        $user = User::factory()->create(['email' => Str::uuid().'@techpointzone.com']);
        Employee::factory()->for($user)->role($role)->create(['employee_id' => 'QA-B3-'.Str::random(16), 'email' => $user->email, 'status' => true]);

        return $user->refresh();
    }

    private function audits(Order $order)
    {
        return ActivityLog::query()->where('event', 'order.platform_renewed_direct_shipped_qc_override')->where('subject_type', $order->getMorphClass())->where('subject_id', $order->id);
    }

    private function snapshot(array $f): array
    {
        return ['stock' => $f['inventory']->fresh()->getAttributes(),
            'allocations' => DB::table('inventory_allocation_balances')->where('product_inventory_id', $f['inventory']->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'movements' => DB::table('stock_movements')->where('product_id', $f['product']->id)->count(),
            'events' => DB::table('inventory_allocation_events')->where('product_inventory_id', $f['inventory']->id)->count(),
            'fulfillments' => $f['order']->fulfillment()->count(), 'audits' => $this->audits($f['order'])->count(),
            'reservations' => DB::table('inventory_reservations')->whereIn('order_item_id', $f['order']->items()->select('id'))->get()->map(fn ($row) => (array) $row)->all()];
    }

    private function qcCounts(): array
    {
        return collect(['qc_devices', 'qc_inspections', 'qc_certificates', 'qc_order_assignments'])->mapWithKeys(fn ($table): array => [$table => DB::table($table)->count()])->all();
    }

    private function reject(callable $action, string $expected): void
    {
        try {
            $action();
            $this->fail('Unsafe shipment unexpectedly accepted.');
        } catch (Throwable $exception) {
            $this->assertInstanceOf($expected, $exception);
        }
    }
}
