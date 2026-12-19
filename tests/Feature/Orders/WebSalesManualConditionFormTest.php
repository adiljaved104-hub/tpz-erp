<?php

namespace Tests\Feature\Orders;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\DTOs\Responsibilities\DeactivateResponsibilityAssignmentData;
use App\Enums\EmployeeRole;
use App\Enums\OrderPermission;
use App\Enums\ProductCondition;
use App\Enums\WebSalesChannel;
use App\Enums\WebSalesDeliveryType;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\WebSalesOrders\Pages\CreateWebSalesOrder;
use App\Models\Employee;
use App\Models\EmployeePermissionOverride;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\ResponsibilityAssignmentWarehouse;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Orders\WebSalesService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Non-transactional fixtures: the production reference guard stays enabled. */
class WebSalesManualConditionFormTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('tpz_web_sales_condition_test', DB::connection()->getDatabaseName());
        $this->assertStringStartsWith('8.4.', DB::selectOne('SELECT VERSION() AS version')->version);
        $this->assertSame(0, DB::transactionLevel());
        config(['reference_sequences.enforce_transaction_guard' => true]);
        $this->withoutVite();
        Exceptions::fake()->throwOnReport();
        Repeater::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public static function conditionsAndEntryPoints(): array
    {
        $cases = [];
        foreach (ProductCondition::cases() as $condition) {
            foreach (['standalone', 'workspace'] as $entry) {
                $cases[$entry.'-'.$condition->value] = [$entry, $condition];
            }
        }

        return $cases;
    }

    #[DataProvider('conditionsAndEntryPoints')]
    public function test_real_forms_create_manual_sourcing_for_every_condition_without_stock_effects(string $entry, ProductCondition $condition): void
    {
        $actor = $this->actor();
        $data = $this->data($condition);
        $inventory = ProductInventory::factory()->create([
            'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
            'available_quantity' => 18, 'reserved_quantity' => 0, 'average_cost' => '1000.0000',
        ]);
        app(InventoryAllocationService::class)->ensureShadowCoverage($inventory, $actor);
        $before = $this->stockState();

        if ($entry === 'workspace') {
            Livewire::test(SalesWorkspace::class)->assertOk()->call('setTab', 'webSales')
                ->callAction('createWorkspaceWebSale', $data)->assertHasNoActionErrors()
                ->assertNotified('Web Sale confirmed');
        } else {
            Livewire::test(CreateWebSalesOrder::class)->assertOk()->fillForm($data)
                ->call('create')->assertOk()->assertHasNoFormErrors();
        }

        $order = Order::query()->where('idempotency_key', $data['idempotency_key'])->sole();
        $line = $order->manualSourcingLines()->sole();
        $product = $order->items()->sole()->product;
        $this->assertSame($actor->id, $order->created_by_user_id);
        $this->assertSame($actor->employee->id, $order->handled_by_employee_id);
        $this->assertSame('pending_review', $order->status->value);
        $this->assertSame('MAIN', $order->warehouse->code);
        $this->assertSame('courier', $order->delivery_type->value);
        $this->assertSame('runway', $order->courier_name);
        $this->assertSame('8500.00', $order->grand_total);
        $this->assertSame($condition, $product->condition);
        $this->assertSame($condition->value, $line->condition);
        $this->assertSame('pending_sourcing', $line->status->value);
        $this->assertSame('7900.0000', $line->actual_unit_cost);
        $this->assertSame('2026-11-25', $line->purchased_on->toDateString());
        $this->assertNull($line->supplier_id);
        $this->assertNull($line->metadata['supplier_name']);
        $this->assertSame(1, (int) $line->quantity);
        $this->assertSame($before, $this->stockState());

        $retry = app(WebSalesService::class)->createConfirmed(CreateWebSalesOrder::makeOrderData($data), $actor);
        $this->assertSame($order->id, $retry->id);
        $this->assertSame(1, Order::query()->where('idempotency_key', $data['idempotency_key'])->count());
        $this->assertSame(1, $order->manualSourcingLines()->count());
        $this->assertSame($before, $this->stockState());
    }

    public function test_mapper_accepts_only_supported_enum_and_string_conditions_and_preserves_adjacent_enums(): void
    {
        foreach (ProductCondition::cases() as $condition) {
            foreach ([$condition, $condition->value] as $value) {
                $data = $this->data($condition);
                $data['items'][0]['manual_condition'] = $value;
                $data['web_sales_channel'] = WebSalesChannel::WhatsApp;
                $data['delivery_type'] = WebSalesDeliveryType::Courier;
                $dto = CreateWebSalesOrder::makeOrderData($data);
                $this->assertSame($condition->value, $dto->items[0]->manualCondition);
                $this->assertSame(WebSalesChannel::WhatsApp, $dto->channel);
                $this->assertSame(WebSalesDeliveryType::Courier, $dto->deliveryType);
            }
        }
        $data['items'][0]['manual_condition'] = null;
        $this->assertNull(CreateWebSalesOrder::makeOrderData($data)->items[0]->manualCondition);
        foreach (['', 'New', 'openbox', 'invalid', 42, false, [], WebSalesChannel::WhatsApp] as $invalid) {
            $data['items'][0]['manual_condition'] = $invalid;
            try {
                CreateWebSalesOrder::makeOrderData($data);
                $this->fail('Invalid product conditions must not reach the DTO.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('items', $exception->errors());
            }
        }
    }

    public function test_invalid_condition_has_form_feedback_and_no_partial_records(): void
    {
        $actor = $this->actor();
        $data = $this->data(ProductCondition::New);
        $data['items'][0]['manual_condition'] = 'not-a-condition';
        $before = $this->stockState();
        Livewire::test(CreateWebSalesOrder::class)->fillForm($data)->call('create')
            ->assertHasFormErrors(['items.0.manual_condition']);
        $this->assertSame(0, Order::query()->where('idempotency_key', $data['idempotency_key'])->count());
        $this->assertSame(0, Product::query()->where('created_by_user_id', $actor->id)->count());
        $this->assertSame($before, $this->stockState());
    }

    public function test_ended_responsibility_blocks_creation_without_stock_changes(): void
    {
        $actor = $this->actor();
        $data = $this->data(ProductCondition::New);
        $assignment = ResponsibilityAssignment::query()->where('employee_id', $actor->employee->id)->sole();
        app(ResponsibilityAssignmentService::class)->deactivate(
            $assignment,
            new DeactivateResponsibilityAssignmentData('Synthetic ended responsibility'),
            Employee::factory()->role(EmployeeRole::Owner)->create(['employee_id' => 'COND-'.Str::uuid()])->user,
        );
        // An active catalog product is used so denial has no new-product side effects.
        $product = Product::factory()->create(['condition' => ProductCondition::New]);
        $data['items'][0]['product_id'] = $product->id;
        $before = $this->stockState();
        try {
            app(WebSalesService::class)->createConfirmed(CreateWebSalesOrder::makeOrderData($data), $actor);
            $this->fail('Ended responsibility must not authorize manual sourcing.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }
        $this->assertSame(0, Order::query()->where('idempotency_key', $data['idempotency_key'])->count());
        $this->assertSame($before, $this->stockState());
    }

    public function test_explicit_create_denial_still_blocks_the_form(): void
    {
        $actor = $this->actor();
        EmployeePermissionOverride::query()->create([
            'employee_id' => $actor->employee->id, 'permission_key' => 'web_sales.create',
            'effect' => 'deny', 'reason' => 'Synthetic denial regression',
            'granted_by_user_id' => Employee::factory()->role(EmployeeRole::Owner)->create(['employee_id' => 'COND-'.Str::uuid()])->user_id,
        ]);
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($actor->employee->id);
        Exceptions::fake();
        $before = $this->stockState();
        Livewire::test(CreateWebSalesOrder::class)->assertForbidden();
        $this->assertSame($before, $this->stockState());
    }

    public function test_complete_sale_and_unreceived_stock_guards_remain_effective(): void
    {
        $actor = $this->actor();
        EmployeePermissionOverride::query()->create([
            'employee_id' => $actor->employee->id, 'permission_key' => 'order.fulfill',
            'effect' => 'allow', 'reason' => 'Synthetic fulfillment regression',
            'granted_by_user_id' => Employee::factory()->role(EmployeeRole::Owner)->create(['employee_id' => 'COND-'.Str::uuid()])->user_id,
        ]);
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($actor->employee->id);
        $this->assertTrue(app(OrderAuthorization::class)->allows($actor, OrderPermission::Fulfill));
        $data = $this->data(ProductCondition::Renewed);
        $data['web_sales_channel'] = 'walk_in';
        $data['delivery_type'] = 'shop_pickup';
        $before = $this->stockState();
        // Renewed items deliberately hide Complete Sale and must follow QC.
        Livewire::test(CreateWebSalesOrder::class)->fillForm($data)
            ->assertDontSee('Complete Sale');
        $this->assertFalse(Order::query()->where('idempotency_key', $data['idempotency_key'])->exists());
        $this->assertSame($before, $this->stockState());

        // Use an eligible condition to actually reach the unreceived-stock guard.
        $data['items'][0]['manual_condition'] = ProductCondition::New->value;
        Livewire::test(CreateWebSalesOrder::class)->fillForm($data)
            ->callAction(TestAction::make('completeSale')->schemaComponent('form-actions', 'content'))
            ->assertNotified('Web Sale could not be saved');
        $this->assertFalse(Order::query()->where('idempotency_key', $data['idempotency_key'])->exists());
        $this->assertSame($before, $this->stockState());
    }

    private function actor(): User
    {
        $actor = User::factory()->create(['email' => 'condition-'.Str::uuid().'@techpointzone.com']);
        Employee::factory()->for($actor)->role(EmployeeRole::Staff)->create(['email' => $actor->email, 'employee_id' => 'COND-'.Str::uuid()]);
        $actor = User::with('employee')->findOrFail($actor->id);
        $assignment = ResponsibilityAssignment::factory()->create(['employee_id' => $actor->employee->id]);
        ResponsibilityAssignmentWarehouse::query()->create([
            'assignment_id' => $assignment->id,
            'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
        ]);
        ProductBrand::query()->firstOrCreate(['normalized_name' => 'apple'], ['name' => 'Apple', 'status' => true]);
        ProductCategory::query()->firstOrCreate(['normalized_name' => 'macbooks'], ['name' => 'MacBooks', 'status' => true]);
        $this->actingAs($actor);
        app(NavigationPreferenceService::class)->setWorkspaceMode($actor, true);

        return $actor;
    }

    private function data(ProductCondition $condition): array
    {
        $key = (string) Str::uuid();

        return [
            'idempotency_key' => $key, 'customer_name' => 'Synthetic Anas-equivalent test',
            'customer_phone' => '0000000000', 'customer_address' => 'Synthetic test only',
            'web_sales_channel' => 'whatsapp', 'delivery_type' => 'courier', 'courier_name' => 'runway', 'tracking_number' => 'TEST-'.$key,
            'items' => [[
                'source_type' => 'manual_sourced', 'product_id' => null,
                'manual_description' => 'MacBook Pro 14-inch M6, 24GB RAM, 1TB SSD, Space Black, US English keyboard (MHWU4), with 96W charger - TEST '.$key,
                'manual_brand' => 'Apple', 'manual_category' => 'MacBooks', 'manual_model' => 'M6', 'manual_condition' => $condition->value,
                'supplier_id' => null, 'supplier_name' => null, 'quantity' => 1, 'selling_price' => '8500.00',
                'actual_unit_cost' => '7900.00', 'purchase_currency' => 'AED', 'purchased_on' => '2026-11-25', 'source_mode' => 'supplier_direct',
            ]],
        ];
    }

    private function stockState(): array
    {
        return collect(['product_inventories', 'inventory_allocation_balances', 'inventory_allocation_events', 'inventory_reservations', 'stock_movements', 'purchases', 'purchase_receipts', 'order_fulfillments'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }
}
