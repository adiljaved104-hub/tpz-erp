<?php

namespace Tests\Feature\Responsibilities;

use App\DTOs\Orders\CancelOrderData;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Orders\WebSalesOrderData;
use App\DTOs\Responsibilities\DeactivateResponsibilityAssignmentData;
use App\DTOs\Responsibilities\TransferResponsibilityAssignmentData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\OrderPermission;
use App\Enums\ProductCondition;
use App\Enums\ProductMatchContext;
use App\Enums\ProductPermission;
use App\Enums\ResponsibilityAssignmentMode;
use App\Enums\ResponsibilityAssignmentStatus;
use App\Enums\WebSalesChannel;
use App\Enums\WebSalesDeliveryType;
use App\Enums\WebSalesPermission;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\WebSalesOrders\Pages\ViewWebSalesOrder;
use App\Filament\Resources\WebSalesOrders\WebSalesOrderResource;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ResponsibilityAssignment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Authorization\ProductAuthorization;
use App\Services\Authorization\WebSalesAuthorization;
use App\Services\Orders\OrderReadService;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Orders\OrderService;
use App\Services\Orders\WebSalesReadService;
use App\Services\Orders\WebSalesService;
use App\Services\ProductIntelligence\ProductSearchOptions;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ResponsibilityOperationalAccessB1Test extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    private function fixture(): array
    {
        $f = $this->responsibilityFoundation(0);
        $category = ProductCategory::factory()->create(['name' => 'Synthetic Accessories']);
        $f['product']->update(['category_id' => $category->id, 'condition' => ProductCondition::New]);
        $f['successor'] = $this->responsibilityUser(EmployeeRole::Staff);
        foreach ([$f['employee'], $f['successor']->employee] as $employee) {
            app(EmployeePermissionOverrideService::class)->change($employee, ProductPermission::View->value,
                EmployeePermissionEffect::Allow, 'Synthetic B1 catalog module permission', $f['owner']);
        }

        return $f;
    }

    private function assign(array $f, array $overrides = []): ResponsibilityAssignment
    {
        return app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f, overrides: array_merge([
            'categoryId' => $f['product']->category_id,
            'platformId' => $f['platform']->id,
            'condition' => ProductCondition::New,
        ], $overrides)), $f['owner']);
    }

    private function draft(array $f, ?User $creator = null, array $overrides = []): Order
    {
        return app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(...array_merge([
            'warehouseId' => $f['inventory']->warehouse_id,
            'platformId' => $f['platform']->id,
            'externalOrderNumber' => null,
            'orderDate' => now()->toDateString(),
            'handledByEmployeeId' => $f['employee']->id,
            'notes' => 'Synthetic B1 responsibility fixture',
            'items' => [new OrderItemData($f['product']->id, 1, '100.00')],
            'idempotencyKey' => (string) Str::uuid(),
            'webSalesChannel' => WebSalesChannel::Website->value,
            'customerName' => 'Synthetic B1 customer',
            'customerPhone' => '0000000000',
            'deliveryType' => WebSalesDeliveryType::ShopPickup->value,
        ], $overrides)), $creator ?? $f['owner']);
    }

    private function transfer(array $f, ResponsibilityAssignment $assignment): ResponsibilityAssignment
    {
        return app(ResponsibilityAssignmentService::class)->transfer($assignment,
            new TransferResponsibilityAssignmentData($f['successor']->employee->id, 'Synthetic B1 handover', (string) Str::uuid()), $f['owner']);
    }

    public function test_successor_sees_existing_and_future_orders_without_rewriting_attribution_or_stock(): void
    {
        $f = $this->fixture();
        $former = $f['employee']->user;
        $assignment = $this->assign($f);
        $order = $this->draft($f, $former);
        $snapshot = $order->getRawOriginal();
        $inventory = $f['inventory']->fresh()->getRawOriginal();
        $this->assertTrue(app(WebSalesReadService::class)->canAccess($former, $order));
        $successor = $this->transfer($f, $assignment);

        $this->assertSame(ResponsibilityAssignmentStatus::Transferred, $assignment->fresh()->status);
        $this->assertSame($assignment->id, $successor->predecessor_assignment_id);
        $this->assertFalse(app(WebSalesReadService::class)->canAccess($former, $order));
        $this->assertTrue(app(WebSalesReadService::class)->canAccess($f['successor'], $order));
        $this->assertTrue(app(OrderAuthorization::class)->allows($f['successor'], OrderPermission::UpdateDraft, $order));
        $futureProduct = Product::factory()->create(['brand_id' => $f['brand']->id, 'category_id' => $f['product']->category_id]);
        $future = $this->draft($f, overrides: ['items' => [new OrderItemData($futureProduct->id, 1, '100.00')]]);
        $this->assertTrue(app(ProductAuthorization::class)->allows($f['successor'], ProductPermission::View, $futureProduct));
        $this->assertFalse(app(ProductAuthorization::class)->allows($former, ProductPermission::View, $futureProduct));
        $this->assertEqualsCanonicalizing([$order->id, $future->id], app(WebSalesReadService::class)->orders($f['successor'])->pluck('orders.id')->all());
        $this->assertSame($snapshot, $order->fresh()->getRawOriginal());
        $this->assertSame($inventory, $f['inventory']->fresh()->getRawOriginal());
        $this->assertDatabaseCount('inventory_allocation_events', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertFalse(app(OrderAuthorization::class)->allows($former, OrderPermission::View, $order));
    }

    public function test_all_populated_dimensions_match_on_the_same_assignment(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        $this->assign($f, ['productId' => $f['product']->id, 'warehouseId' => $f['inventory']->warehouse_id]);
        $scope = app(OrderResponsibilityScopeService::class);
        $this->assertTrue($scope->canAccessProduct($staff, $f['product']->id, $f['platform']->id, $f['inventory']->warehouse_id));
        $this->assertFalse($scope->canAccessProduct($staff, $f['product']->id, MarketplacePlatform::factory()->create()->id, $f['inventory']->warehouse_id));
        $this->assertFalse($scope->canAccessProduct($staff, $f['product']->id, $f['platform']->id, Warehouse::factory()->create()->id));
        foreach (['brand_id' => ProductBrand::factory()->create()->id, 'category_id' => ProductCategory::factory()->create()->id,
            'condition' => ProductCondition::Renewed] as $field => $value) {
            $original = $f['product']->getAttribute($field);
            $f['product']->update([$field => $value]);
            $this->assertFalse($scope->canAccessProduct($staff, $f['product']->id, $f['platform']->id, $f['inventory']->warehouse_id), $field);
            $f['product']->update([$field => $original]);
        }
        $other = Product::factory()->create(['brand_id' => $f['brand']->id, 'category_id' => $f['product']->category_id]);
        $this->assertFalse($scope->canAccessProduct($staff, $other->id, $f['platform']->id, $f['inventory']->warehouse_id));
    }

    public function test_successor_can_edit_existing_web_order_but_former_handler_cannot(): void
    {
        $f = $this->fixture();
        $former = $f['employee']->user;
        $assignment = $this->assign($f);
        $order = $this->draft($f, $former);
        $this->transfer($f, $assignment);
        app(WebSalesService::class)->updateDetails($order, ['customer_name' => 'Synthetic successor edit', 'customer_phone' => '0000000000'], $f['successor']);
        $this->assertSame('Synthetic successor edit', $order->fresh()->customer_name);
        $this->assertSame($former->id, $order->fresh()->created_by_user_id);
        $this->assertSame($f['employee']->id, $order->fresh()->handled_by_employee_id);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->expectException(AuthorizationException::class);
        app(WebSalesService::class)->updateDetails($order, ['customer_name' => 'Denied former handler'], $former);
    }

    public function test_hp_accessories_amazon_acceptance_negatives_and_platform_neutral_catalog(): void
    {
        $f = $this->fixture();
        $this->assign($f, ['employeeId' => $f['successor']->employee->id]);
        $matching = $this->draft($f);
        $outsideCategory = Product::factory()->create(['brand_id' => $f['brand']->id]);
        $outsideBrand = Product::factory()->create(['brand_id' => ProductBrand::factory()->create()->id, 'category_id' => $f['product']->category_id]);
        foreach ([$outsideCategory, $outsideBrand] as $product) {
            $this->draft($f, overrides: ['items' => [new OrderItemData($product->id, 1, '100.00')]]);
            $this->assertFalse(app(ProductAuthorization::class)->allows($f['successor'], ProductPermission::View, $product));
        }
        $this->draft($f, overrides: ['platformId' => MarketplacePlatform::factory()->create()->id]);
        $this->assertSame([$matching->id], app(OrderReadService::class)->orders($f['successor'])->pluck('id')->all());
        $this->assertTrue(app(ProductAuthorization::class)->allows($f['successor'], ProductPermission::View, $f['product']));
        $this->assertSame(0, $f['inventory']->fresh()->available_quantity);
    }

    public function test_overlapping_grants_are_not_combined_and_valid_other_scope_survives_deactivation(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        $assignment = $this->assign($f);
        $noon = MarketplacePlatform::factory()->create();
        $other = $this->assign($f, ['platformId' => $noon->id]);
        $amazonOrder = $this->draft($f, $staff);
        $noonOrder = $this->draft($f, $staff, ['platformId' => $noon->id]);
        app(ResponsibilityAssignmentService::class)->deactivate($assignment,
            new DeactivateResponsibilityAssignmentData('Synthetic B1 deactivation'), $f['owner']);
        $this->assertFalse(app(WebSalesReadService::class)->canAccess($staff, $amazonOrder));
        $this->assertTrue(app(WebSalesReadService::class)->canAccess($staff, $noonOrder));
        $this->assertNotNull($other->fresh());
        $this->assign($f, ['brandId' => ProductBrand::factory()->create()->id, 'platformId' => $f['platform']->id]);
        $this->assertFalse(app(WebSalesReadService::class)->canAccess($staff, $amazonOrder));
    }

    public function test_no_active_assignment_then_new_assignment_does_not_restore_old_scope(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        $assignment = $this->assign($f);
        $old = $this->draft($f, $staff);
        $assignment->forceFill(['status' => ResponsibilityAssignmentStatus::Superseded, 'ended_at' => now(), 'active_fingerprint' => null])->save();
        $this->assertSame(0, app(OrderReadService::class)->orders($staff)->count());
        $this->assertFalse(app(ProductAuthorization::class)->allows($staff, ProductPermission::View, $f['product']));
        $nextPlatform = MarketplacePlatform::factory()->create();
        $this->assign($f, ['platformId' => $nextPlatform->id]);
        $new = $this->draft($f, overrides: ['platformId' => $nextPlatform->id]);
        $this->assertFalse(app(WebSalesReadService::class)->canAccess($staff, $old));
        $this->assertTrue(app(WebSalesReadService::class)->canAccess($staff, $new));
    }

    public function test_future_assignments_and_empty_or_mixed_scope_orders_are_denied(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        $future = ResponsibilityAssignment::factory()->create(['employee_id' => $f['employee']->id, 'effective_at' => now()->addDay()]);
        $future->brandScope()->create(['product_brand_id' => $f['brand']->id]);
        $this->assertFalse(app(ProductAuthorization::class)->allows($staff, ProductPermission::View, $f['product']));
        $order = $this->draft($f);
        $this->assertFalse(app(OrderAuthorization::class)->allows($staff, OrderPermission::View, $order));
        $future->forceFill(['status' => ResponsibilityAssignmentStatus::Inactive, 'ended_at' => now(), 'active_fingerprint' => null])->save();
        $this->assign($f);
        $outside = Product::factory()->create(['brand_id' => ProductBrand::factory()->create()->id]);
        $mixed = $this->draft($f, overrides: ['items' => [new OrderItemData($f['product']->id, 1, '100.00'), new OrderItemData($outside->id, 1, '100.00')]]);
        $empty = $order->replicate();
        $empty->reference = 'B1-EMPTY-'.Str::random(8);
        $empty->idempotency_key = (string) Str::uuid();
        $empty->save();
        $this->assertSame([$order->id], app(OrderReadService::class)->orders($staff)->pluck('id')->all());
        $this->assertFalse(app(OrderAuthorization::class)->allows($staff, OrderPermission::View, $mixed));
        $this->assertFalse(app(OrderAuthorization::class)->allows($staff, OrderPermission::View, $empty));
    }

    public function test_quantity_catalog_scope_cannot_bypass_additional_dimensions(): void
    {
        $f = $this->fixture();
        $f['inventory']->update(['available_quantity' => 5]);
        $staff = $f['employee']->user;
        $assignment = app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f, ResponsibilityAssignmentMode::Quantity), $f['owner']);
        $this->assertTrue(app(ProductAuthorization::class)->allows($staff, ProductPermission::View, $f['product']));
        $assignment->categoryScope()->create(['product_category_id' => ProductCategory::factory()->create()->id]);
        $this->assertFalse(app(ProductAuthorization::class)->allows($staff, ProductPermission::View, $f['product']));
    }

    public function test_direct_routes_search_and_previously_opened_livewire_records_recheck_scope(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        $assignment = $this->assign($f);
        $order = $this->draft($f, $staff);
        // Each resource now has its own channel boundary. Keep the full B1
        // revocation coverage using matching records rather than opening a Web
        // order through the standard Sales resource.
        $standard = $this->draft($f, $staff, ['webSalesChannel' => null]);
        $this->actingAs($staff);
        $productPage = Livewire::test(ViewProduct::class, ['record' => $f['product']->id])->assertOk();
        $orderPage = Livewire::test(ViewOrder::class, ['record' => $standard->id])->assertOk();
        $webPage = Livewire::test(ViewWebSalesOrder::class, ['record' => $order->id])->assertOk();
        $search = app(ProductSearchOptions::class);
        $this->assertContains($f['product']->id, array_keys($search->search($f['product']->sku, ProductMatchContext::OrderDraft, $staff, $f['inventory']->warehouse_id, $f['platform']->id)));
        $this->transfer($f, $assignment);
        $this->assertSame([], $search->search($f['product']->sku, ProductMatchContext::OrderDraft, $staff, $f['inventory']->warehouse_id, $f['platform']->id));
        foreach ([$productPage, $orderPage, $webPage] as $page) {
            $page->call('$refresh')->assertForbidden();
        }
        $this->get(ProductResource::getUrl('view', ['record' => $f['product']], panel: 'employee'))->assertNotFound();
        $this->get(OrderResource::getUrl('view', ['record' => $standard], panel: 'employee'))->assertNotFound();
        $this->get(WebSalesOrderResource::getUrl('view', ['record' => $order], panel: 'employee'))->assertNotFound();
    }

    public function test_permissions_financial_isolation_and_owner_admin_access_remain_independent(): void
    {
        $f = $this->fixture();
        $this->assign($f, ['employeeId' => $f['successor']->employee->id]);
        $order = $this->draft($f);
        $query = app(WebSalesReadService::class)->orders($f['successor']);
        $row = $query->firstOrFail();
        $this->assertArrayNotHasKey('cogs_total', $row->getAttributes());
        $this->assertArrayNotHasKey('gross_profit', $row->getAttributes());
        $overrides = app(EmployeePermissionOverrideService::class);
        $overrides->change($f['successor']->employee, WebSalesPermission::View->value, EmployeePermissionEffect::Deny, 'Synthetic B1 denial', $f['owner']);
        $this->assertFalse(app(WebSalesAuthorization::class)->allows($f['successor'], WebSalesPermission::View, $order));
        $this->assertTrue(app(OrderAuthorization::class)->allows($f['owner'], OrderPermission::View, $order));
        $this->assertTrue(app(OrderAuthorization::class)->allows($this->responsibilityUser(EmployeeRole::Admin), OrderPermission::View, $order));
        $this->expectException(AuthorizationException::class);
        app(WebSalesReadService::class)->orders($f['successor']);
    }

    public function test_creator_cannot_replay_an_old_creation_key_after_responsibility_transfer(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        app(EmployeePermissionOverrideService::class)->change($f['employee'], OrderPermission::Fulfill->value,
            EmployeePermissionEffect::Allow, 'Synthetic B1 fulfilment permission', $f['owner']);
        app(EmployeePermissionOverrideService::class)->change($f['employee'], WebSalesPermission::ViewAll->value,
            EmployeePermissionEffect::Allow, 'Synthetic B1 module grant cannot replace responsibility', $f['owner']);
        $assignment = $this->assign($f);
        $order = $this->draft($f, $staff);
        $this->transfer($f, $assignment);
        $data = new SaveAndReserveOrderData($order->warehouse_id, $order->marketplace_platform_id, null, $order->order_date->toDateString(),
            $f['employee']->id, null, [new OrderItemData($f['product']->id, 1, '100.00')], $order->idempotency_key);
        foreach (['saveAndReserve', 'saveAsShipped'] as $method) {
            try {
                app(OrderService::class)->{$method}($data, $staff);
                $this->fail('Creation-key replay must recheck current responsibility.');
            } catch (AuthorizationException) {
                $this->assertDatabaseCount('orders', 1);
            }
        }
        $this->expectException(AuthorizationException::class);
        app(WebSalesService::class)->createConfirmed(new WebSalesOrderData('Synthetic customer', '0000000000', WebSalesChannel::Website,
            WebSalesDeliveryType::ShopPickup, null, null, $data->items, $order->idempotency_key), $staff);
    }

    public function test_cancel_retry_preserves_idempotency_without_retaining_ended_scope_access(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        $assignment = $this->assign($f);
        $order = $this->draft($f, $staff);
        $data = new CancelOrderData('Synthetic B1 cancellation', (string) Str::uuid());
        $service = app(OrderService::class);
        $service->cancel($order, $data, $staff);
        $this->assertSame($order->id, $service->cancel($order->fresh(), $data, $staff)->id);
        $this->transfer($f, $assignment);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->expectException(AuthorizationException::class);
        $service->cancel($order->fresh(), $data, $staff);
    }
}
