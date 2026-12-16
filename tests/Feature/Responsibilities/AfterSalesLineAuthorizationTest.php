<?php

namespace Tests\Feature\Responsibilities;

use App\Actions\Orders\SaveAsShippedOrder;
use App\Contracts\EmployeePermissionOverrideResolver;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Returns\CreateCustomerReturnData;
use App\DTOs\Returns\InspectCustomerReturnItemData;
use App\Enums\ComplaintPermission;
use App\Enums\CustomerReturnPermission;
use App\Enums\EmployeePermissionEffect;
use App\Enums\OrderPermission;
use App\Enums\WarrantyRepairPermission;
use App\Exceptions\CustomerReturnException;
use App\Filament\Resources\Complaints\Pages\CreateComplaint;
use App\Filament\Resources\WarrantyRepairs\Pages\CreateWarrantyRepair;
use App\Models\EmployeePermissionOverride;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\Warehouse;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Orders\AfterSalesOrderReferenceService;
use App\Services\Returns\CustomerReturnReadService;
use App\Services\Returns\CustomerReturnService;
use App\Services\ServiceCases\ServiceCaseOrderContextService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class AfterSalesLineAuthorizationTest extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    private function fixture(): array
    {
        $f = $this->responsibilityFoundation(5);
        $actor = $f['employee']->user;
        $warehouse = $f['inventory']->warehouse;
        $other = Product::factory()->create();
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 5, 'average_cost' => '125.0000']);
        $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
            $warehouse->id, null, null, now()->toDateString(), $f['owner']->employee->id, null,
            [new OrderItemData($f['product']->id, 2, '500.00'), new OrderItemData($other->id, 2, '500.00')], (string) Str::uuid(),
        ), $f['owner'])->load('fulfillment.items');
        $this->grantInventoryResponsibility($actor->employee, $f['inventory'], $f['owner']);
        foreach ([OrderPermission::View, CustomerReturnPermission::View, CustomerReturnPermission::Create, CustomerReturnPermission::Receive,
            CustomerReturnPermission::Inspect, WarrantyRepairPermission::View, WarrantyRepairPermission::Create, ComplaintPermission::View, ComplaintPermission::Create] as $permission) {
            EmployeePermissionOverride::query()->create(['employee_id' => $actor->employee->id, 'permission_key' => $permission->value, 'effect' => EmployeePermissionEffect::Allow, 'granted_by_user_id' => $f['owner']->id]);
        }

        return $f + compact('actor', 'warehouse', 'other', 'order');
    }

    private function input(array $f, ?int $productId = null, ?string $key = null, int $quantity = 1): CreateCustomerReturnData
    {
        $item = $f['order']->fulfillment->items->firstWhere('product_id', $productId ?? $f['product']->id);

        return new CreateCustomerReturnData($f['order']->id, $f['warehouse']->id, [
            ['order_fulfillment_item_id' => $item->id, 'quantity' => $quantity, 'return_reason' => 'other'],
        ], $key ?? (string) Str::uuid());
    }

    public function test_after_sales_lookup_exposes_only_authorized_lines_without_opening_sales_or_rewriting_history(): void
    {
        $f = $this->fixture();
        $before = $f['order']->fresh()->getRawOriginal();
        $stock = DB::table('product_inventories')->get()->map(fn ($row) => (array) $row)->all();
        $references = app(AfterSalesOrderReferenceService::class);
        $this->assertArrayHasKey($f['order']->id, $references->options($f['actor'], $f['order']->reference));
        $order = $references->findAuthorized($f['actor'], $f['order']->id);
        $this->assertArrayNotHasKey('grand_total', $order->getAttributes());
        $this->assertArrayNotHasKey('notes', $order->getAttributes());
        $this->assertSame([$f['product']->id], $references->items($order, $f['actor'])->pluck('product_id')->all());
        $this->assertFalse(app(OrderAuthorization::class)->allows($f['actor'], OrderPermission::View, $f['order']));
        $context = app(ServiceCaseOrderContextService::class);
        $this->assertSame([$f['product']->id], array_keys($context->orderProducts($order->id, $f['actor'])));
        $this->assertSame(0, $context->productQuantity($order->id, $f['other']->id, $f['actor']));
        $this->assertSame($before, $f['order']->fresh()->getRawOriginal());
        $this->assertSame($stock, DB::table('product_inventories')->get()->map(fn ($row) => (array) $row)->all());
    }

    public function test_partial_return_list_detail_receive_and_inspection_share_return_scope(): void
    {
        $f = $this->fixture();
        $service = app(CustomerReturnService::class);
        $return = $service->create($this->input($f), $f['actor']);
        $this->assertSame([$return->id], app(CustomerReturnReadService::class)->query($f['actor'])->pluck('id')->all());
        foreach ([CustomerReturnPermission::View, CustomerReturnPermission::Receive, CustomerReturnPermission::Inspect] as $permission) {
            $this->assertTrue(app(CustomerReturnAuthorization::class)->allows($f['actor'], $permission, $return));
        }
        $service->receive($return, $f['actor']);
        $service->inspect($return->items()->sole(), new InspectCustomerReturnItemData(1, 0, (string) Str::uuid()), $f['actor']);
        $this->assertSame('completed', $return->fresh()->status->value);
        $this->assertSame(4, $f['inventory']->fresh()->available_quantity);
    }

    public function test_unauthorized_fulfillment_line_rolls_back_return_and_audit(): void
    {
        $f = $this->fixture();
        $before = DB::table('activity_logs')->count();
        try {
            app(CustomerReturnService::class)->create($this->input($f, $f['other']->id), $f['actor']);
            $this->fail('Unauthorized return line was accepted.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('customer_returns', 0);
            $this->assertSame($before, DB::table('activity_logs')->count());
        }
    }

    public function test_retry_is_exact_once_and_partial_returns_cannot_exceed_fulfillment(): void
    {
        $f = $this->fixture();
        $service = app(CustomerReturnService::class);
        $input = $this->input($f);
        $first = $service->create($input, $f['actor']);
        $this->assertSame($first->id, $service->create($input, $f['actor'])->id);
        $service->create($this->input($f), $f['actor']);
        $this->assertDatabaseCount('customer_returns', 2);
        $this->expectException(CustomerReturnException::class);
        $service->create($this->input($f), $f['actor']);
    }

    public function test_ended_scope_revokes_previously_opened_return_and_retry_access(): void
    {
        $f = $this->fixture();
        $input = $this->input($f);
        $return = app(CustomerReturnService::class)->create($input, $f['actor']);
        ResponsibilityAssignment::query()->where('employee_id', $f['actor']->employee->id)->get()->each(fn ($assignment) => $assignment->forceFill(['status' => 'inactive', 'ended_at' => now(), 'active_fingerprint' => null])->save());
        $this->assertFalse(app(CustomerReturnReadService::class)->query($f['actor'])->exists());
        $this->assertFalse(app(CustomerReturnAuthorization::class)->allows($f['actor'], CustomerReturnPermission::Receive, $return));
        $this->expectException(AuthorizationException::class);
        app(CustomerReturnService::class)->create($input, $f['actor']);
    }

    public function test_mobile_returns_and_case_creation_use_the_same_partial_order_scope(): void
    {
        $f = $this->fixture();
        $this->withToken($f['actor']->createToken('Disposable after-sales test')->plainTextToken);
        $base = '/api/mobile/v1/workspace';
        $response = $this->getJson($base.'/returns/options?order_id='.$f['order']->id)->assertOk();
        $this->assertStringNotContainsString($f['other']->name, $response->getContent());
        $this->getJson($base.'/after-sales/warranty/options?order_id='.$f['order']->id)->assertOk()
            ->assertJsonPath('data.context.product_id', $f['product']->id);
        $payload = ['order_id' => $f['order']->id, 'product_id' => $f['product']->id, 'warehouse_id' => $f['warehouse']->id,
            'source' => 'order', 'quantity' => 1, 'issue_description' => 'After-sales screen issue', 'received_at' => now()->toDateTimeString(), 'idempotency_key' => (string) Str::uuid()];
        $created = $this->postJson($base.'/warranty', $payload)->assertCreated();
        $this->postJson($base.'/warranty', $payload)->assertCreated()->assertJsonPath('data.id', $created->json('data.id'));
        $this->assertDatabaseCount('warranty_repairs', 1);
        $payload['product_id'] = $f['other']->id;
        $payload['idempotency_key'] = (string) Str::uuid();
        $this->postJson($base.'/warranty', $payload)->assertUnprocessable();
        $complaint = ['order_id' => $f['order']->id, 'product_id' => $f['product']->id, 'category' => 'product_not_working', 'description' => 'After-sales complaint', 'idempotency_key' => (string) Str::uuid()];
        $created = $this->postJson($base.'/cases/complaints', $complaint)->assertCreated();
        $this->postJson($base.'/cases/complaints', $complaint)->assertCreated()->assertJsonPath('data.id', $created->json('data.id'));
        $this->assertDatabaseCount('complaints', 1);
    }

    public function test_return_containing_unrelated_products_is_hidden_and_cannot_be_received(): void
    {
        $f = $this->fixture();
        $items = $f['order']->fulfillment->items->map(fn ($item) => ['order_fulfillment_item_id' => $item->id, 'quantity' => 1, 'return_reason' => 'other'])->all();
        $return = app(CustomerReturnService::class)->create(new CreateCustomerReturnData($f['order']->id, $f['warehouse']->id, $items, (string) Str::uuid()), $f['owner']);
        $this->assertFalse(app(CustomerReturnReadService::class)->query($f['actor'])->whereKey($return->id)->exists());
        $this->withToken($f['actor']->createToken('Disposable mixed-return test')->plainTextToken)
            ->getJson('/api/mobile/v1/workspace/returns/'.$return->id)->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(CustomerReturnService::class)->receive($return, $f['actor']);
    }

    public function test_generic_warranty_api_rejects_damaged_stock_sources_without_creating_records(): void
    {
        $f = $this->fixture();
        $stock = DB::table('product_inventories')->get()->map(fn ($row) => (array) $row)->all();
        $activityCount = DB::table('activity_logs')->count();
        foreach ([$f['owner'], $f['actor']] as $actor) {
            $this->app['auth']->forgetGuards();
            $this->withToken($actor->createToken('Disposable warranty-source test')->plainTextToken);
            $options = $this->getJson('/api/mobile/v1/workspace/after-sales/warranty/options?order_id='.$f['order']->id)->assertOk();
            $this->assertNotContains('damaged_item', $options->json('data.sources'));
            $this->assertContains('order', $options->json('data.sources'));
            $this->postJson('/api/mobile/v1/workspace/warranty', [
                'product_id' => $f['product']->id, 'warehouse_id' => $f['warehouse']->id,
                'source' => 'damaged_item', 'quantity' => 1, 'issue_description' => 'Invalid generic repair',
                'received_at' => now()->toDateTimeString(), 'idempotency_key' => (string) Str::uuid(),
            ])->assertUnprocessable()->assertJsonValidationErrors('source');
        }
        $this->assertDatabaseCount('warranty_repairs', 0);
        $this->assertSame($activityCount, DB::table('activity_logs')->count());
        $this->assertSame($stock, DB::table('product_inventories')->get()->map(fn ($row) => (array) $row)->all());
    }

    public function test_return_eligibility_requires_remaining_authorized_units_and_ignores_cancelled_returns(): void
    {
        $f = $this->fixture();
        $service = app(CustomerReturnService::class);
        $url = '/api/mobile/v1/workspace/returns/eligible-orders';
        $this->withToken($f['actor']->createToken('Disposable return-eligibility test')->plainTextToken);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $first = $service->create($this->input($f), $f['actor']);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $service->create($this->input($f), $f['actor']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->app['auth']->forgetGuards();
        $this->withToken($f['owner']->createToken('Disposable unrestricted return test')->plainTextToken)
            ->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $service->cancel($first, 'Genuine fixture cancellation', $f['owner']);
        $this->app['auth']->forgetGuards();
        $this->withToken($f['actor']->createToken('Disposable reopened return test')->plainTextToken)
            ->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        ResponsibilityAssignment::query()->where('employee_id', $f['actor']->employee->id)
            ->update(['status' => 'inactive', 'ended_at' => now(), 'active_fingerprint' => null]);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_changed_return_retry_payload_is_rejected_without_a_second_record(): void
    {
        $f = $this->fixture();
        $key = (string) Str::uuid();
        app(CustomerReturnService::class)->create($this->input($f, key: $key), $f['actor']);
        $this->expectException(CustomerReturnException::class);
        app(CustomerReturnService::class)->create($this->input($f, key: $key, quantity: 2), $f['actor']);
    }

    public function test_mobile_create_permissions_and_order_context_cannot_be_forged(): void
    {
        $f = $this->fixture();
        $this->withToken($f['actor']->createToken('Disposable forged-context test')->plainTextToken);
        $payload = ['order_id' => $f['order']->id, 'product_id' => $f['product']->id, 'warehouse_id' => $f['warehouse']->id,
            'source' => 'order', 'quantity' => 1, 'issue_description' => 'Issue', 'received_at' => now()->toDateTimeString(), 'idempotency_key' => (string) Str::uuid()];
        $payload['warehouse_id'] = Warehouse::factory()->create()->id;
        $this->postJson('/api/mobile/v1/workspace/warranty', $payload)->assertUnprocessable();
        EmployeePermissionOverride::query()->where('employee_id', $f['actor']->employee->id)
            ->where('permission_key', WarrantyRepairPermission::Create->value)->update(['effect' => EmployeePermissionEffect::Deny]);
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($f['actor']->employee->id);
        $payload['warehouse_id'] = $f['warehouse']->id;
        $this->postJson('/api/mobile/v1/workspace/warranty', $payload)->assertForbidden();
        $this->assertDatabaseCount('warranty_repairs', 0);
    }

    public function test_case_return_link_tracks_the_selected_product_without_exposing_unrelated_returns(): void
    {
        $f = $this->fixture();
        $return = app(CustomerReturnService::class)->create($this->input($f), $f['owner']);
        $context = app(ServiceCaseOrderContextService::class);
        $this->assertNull($context->context($f['order']->id, $f['owner'])['customer_return_id']);
        $this->assertSame($return->id, $context->returnId($f['order']->id, $f['product']->id, $f['owner']));
        $this->assertNull($context->returnId($f['order']->id, $f['other']->id, $f['owner']));
        $this->assertNull($context->returnId($f['order']->id, $f['other']->id, $f['actor']));
        $context->validateRelatedRecords(['order_id' => $f['order']->id, 'product_id' => $f['other']->id, 'warehouse_id' => $f['warehouse']->id], $f['owner']);

        foreach ([CreateComplaint::class,
            CreateWarrantyRepair::class] as $page) {
            Livewire::actingAs($f['owner'])->test($page)
                ->set('data.order_id', $f['order']->id)
                ->assertSet('data.customer_return_id', null)
                ->set('data.product_id', $f['product']->id)
                ->assertSet('data.customer_return_id', $return->id)
                ->set('data.product_id', $f['other']->id)
                ->assertSet('data.customer_return_id', null)
                ->set('data.product_id', null)
                ->assertSet('data.customer_return_id', null);
        }
    }
}
