<?php

namespace Tests\Feature\Orders;

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\OrderPermission;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\Employee;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductHardwareProfile;
use App\Models\ProductInventory;
use App\Models\SalesConfiguration;
use App\Models\StockMovement;
use App\Models\UpgradeRecipe;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Orders\OrderService;
use App\Services\Qc\QcOrderDemandService;
use DOMDocument;
use DOMXPath;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery\MockInterface;
use ReflectionMethod;
use Tests\TestCase;

class OrderFilamentTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_selector_uses_compact_server_side_search_guidance_and_stock_labels(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        $product->update([
            'name' => 'A deliberately long laptop product title for compact order search results',
        ]);
        ProductInventory::query()->where('product_id', $product->id)->update(['reserved_quantity' => 3]);
        $this->actingAs($owner);

        $component = Livewire::test(CreateOrder::class);
        $this->assertSame($warehouse->id, (int) $component->instance()->form->getRawState()['warehouse_id']);
        $productField = collect($component->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($field): bool => $field->getName() === 'product_id');

        $this->assertInstanceOf(Select::class, $productField);
        $this->assertSame('Search SKU, title, model or manufacturer identifier', $productField->getPlaceholder());
        $this->assertSame('Type at least 2 characters to search active Products in your authorized scope.', (string) $productField->getSearchPrompt());
        $this->assertSame('No active Products found within your authorized Responsibility and fulfilment scope.', (string) $productField->getNoSearchResultsMessage());
        $this->assertSame([], $productField->getSearchResults('T'));

        $results = $productField->getSearchResults('deliberately');
        $this->assertArrayHasKey($product->id, $results);
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$results[$product->id]);
        $xpath = new DOMXPath($dom);
        $option = $xpath->query('//span[contains(@class, "tpz-b74-product-option")]')->item(0);
        $this->assertNotNull($option);
        $this->assertSame($product->name, $option->getAttribute('title'));
        $text = preg_replace('/\s+/u', ' ', $option->textContent);
        $this->assertStringContainsString($product->sku, $text);
        $this->assertStringContainsString('A deliberately long laptop product title', $text);
        $this->assertStringContainsString('Available: 7 | Reserved: 3', $text);
        $this->assertSame(1, $xpath->query('//span[contains(@class, "tpz-b74-option-stock")]')->length);
        $component->assertDontSee('Save Draft');
    }

    public function test_save_draft_is_inventory_neutral_and_includes_qc_pending_products(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        $product->update(['condition' => 'renewed']);
        ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->update([
            'available_quantity' => 0,
            'reserved_quantity' => 0,
            'qc_pending_quantity' => 5,
            'qc_pending_value' => '500.0000',
        ]);
        $inventoryBefore = ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->firstOrFail()->only([
            'available_quantity', 'reserved_quantity', 'qc_pending_quantity', 'qc_pending_value',
        ]);
        $movementCount = StockMovement::query()->count();
        $this->actingAs($owner);

        $component = Livewire::test(CreateOrder::class);
        $productField = collect($component->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($field): bool => $field->getName() === 'product_id');
        $results = $productField->getSearchResults($product->sku);
        $this->assertArrayHasKey($product->id, $results);
        $this->assertStringContainsString('Available: 0 | Reserved: 0 | QC Pending: 5', $results[$product->id]);
        $this->assertStringContainsString('<em>Awaiting QC</em>', $results[$product->id]);
        $this->assertStringContainsString('tpz-b74-product-option--unavailable', $results[$product->id]);
        $component->set('data.items.0.product_id', $product->id)
            ->assertSee('QC Pending: 5 — Awaiting QC');

        $component->assertDontSee('Save Draft');
        $this->internalDraft($this->validFormData($owner, $product, $warehouse), $owner);

        $order = Order::query()->sole();
        $this->assertSame('draft', $order->status->value);
        $this->assertSame(1, $order->items()->sole()->ordered_quantity);
        $this->assertSame($inventoryBefore, ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->firstOrFail()->only([
            'available_quantity', 'reserved_quantity', 'qc_pending_quantity', 'qc_pending_value',
        ]));
        $this->assertSame($movementCount, StockMovement::query()->count());
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertSame(['units_needed' => 1, 'orders_affected' => 1], app(QcOrderDemandService::class)->calculate($owner));
    }

    public function test_save_draft_succeeds_with_zero_sellable_qc_pending_product_without_reserving_stock(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->update([
            'available_quantity' => 0,
            'reserved_quantity' => 0,
            'qc_pending_quantity' => 5,
        ]);
        $this->actingAs($owner);

        $this->internalDraft($this->validFormData($owner, $product, $warehouse), $owner);

        $this->assertSame('draft', Order::query()->sole()->status->value);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('product_inventories', [
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'available_quantity' => 0,
            'reserved_quantity' => 0,
            'qc_pending_quantity' => 5,
        ]);
    }

    public function test_save_draft_allows_active_plain_product_without_an_inventory_row(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->delete();
        $this->actingAs($owner);

        $this->internalDraft($this->validFormData($owner, $product, $warehouse), $owner);

        $this->assertSame('draft', Order::query()->sole()->status->value);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_save_draft_preserves_upgraded_configuration_without_reserving_inventory(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        [$configuration, $recipe] = $this->validConfiguration($owner, $product, '16GB / 512GB');
        $this->actingAs($owner);
        $component = Livewire::test(CreateOrder::class)
            ->fillForm($this->validFormData($owner, $product, $warehouse))
            ->set('data.items.0.upgraded_configuration', true);
        $state = $component->instance()->form->getRawState()['items'][0];
        $this->assertSame($configuration->id, (int) $state['sales_configuration_id']);
        $this->assertSame($recipe->id, (int) $state['upgrade_recipe_id']);

        $this->internalDraft((array) $component->instance()->form->getRawState(), $owner);

        $order = Order::query()->sole();
        $this->assertSame($configuration->id, $order->items()->sole()->upgradeSelection->sales_configuration_id);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_upgrade_fields_are_progressive_and_a_sole_valid_configuration_is_selected_automatically(): void
    {
        [$owner, $product] = $this->foundation();
        [$configuration, $recipe] = $this->validConfiguration($owner, $product, '16GB / 512GB');
        $this->actingAs($owner);

        $component = Livewire::test(CreateOrder::class)
            ->assertDontSee('Target RAM')
            ->assertDontSee('Advanced Configuration')
            ->set('data.items.0.product_id', $product->id)
            ->set('data.items.0.upgraded_configuration', true)
            ->assertSee('Target RAM')
            ->assertSee('Target Storage')
            ->assertSee('Selected Configuration')
            ->assertSee('16GB / 512GB')
            ->assertSee('Advanced Configuration');

        $state = $component->instance()->form->getRawState()['items'][0];
        $this->assertSame($configuration->id, (int) $state['sales_configuration_id']);
        $this->assertSame($recipe->id, (int) $state['upgrade_recipe_id']);
        $component->assertDontSee('Select a valid configuration');
    }

    public function test_multiple_valid_configurations_remain_selectable_and_upgrade_fields_hide_when_disabled(): void
    {
        [$owner, $product] = $this->foundation();
        [$first] = $this->validConfiguration($owner, $product, '16GB / 512GB');
        [$second] = $this->validConfiguration($owner, $product, '32GB / 1TB');
        $this->actingAs($owner);

        $component = Livewire::test(CreateOrder::class)
            ->set('data.items.0.product_id', $product->id)
            ->set('data.items.0.upgraded_configuration', true)
            ->assertSee('Valid Configuration')
            ->assertSee('2 valid current configuration(s) match the selected targets.');

        $state = $component->instance()->form->getRawState()['items'][0];
        $this->assertNull($state['sales_configuration_id']);

        $component->set('data.items.0.sales_configuration_id', $second->id);
        $this->assertSame($second->id, (int) $component->instance()->form->getRawState()['items'][0]['sales_configuration_id']);

        $component->set('data.items.0.upgraded_configuration', false)
            ->assertDontSee('Target RAM')
            ->assertDontSee('Advanced Configuration');
        $state = $component->instance()->form->getRawState()['items'][0];
        $this->assertNull($state['sales_configuration_id']);
        $this->assertNull($state['upgrade_recipe_id']);
        $this->assertDatabaseHas('sales_configurations', ['id' => $first->id]);
    }

    public function test_create_page_offers_shipped_and_cancel_without_draft_creation(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        $this->actingAs($owner);

        Livewire::test(CreateOrder::class)
            ->assertSee('Platform')
            ->assertSee('External / Marketplace Order Number')
            ->assertSee('Handled By')
            ->assertSee('Add Product')
            ->assertDontSee('Save Draft')
            ->assertSee('Save as Shipped')
            ->assertSee('Cancel')
            ->assertDontSee('Save & Reserve')
            ->assertSeeHtml('wire:submit="create"')
            ->assertDontSee('Average Cost')
            ->assertDontSee('COGS')
            ->fillForm($this->validFormData($owner, $product, $warehouse, quantity: 2))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertSame('fulfilled', Order::query()->sole()->status->value);
    }

    public function test_save_as_shipped_action_posts_through_the_same_simple_form(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        ProductInventory::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->update(['average_cost' => '100.0000']);
        $this->actingAs($owner);

        $component = Livewire::test(CreateOrder::class)
            ->fillForm($this->validFormData($owner, $product, $warehouse));
        $saveAsShipped = ['name' => 'saveAsShipped', 'context' => ['schemaComponent' => 'content.form-actions']];

        $component->mountAction($saveAsShipped)
            ->assertActionMounted($saveAsShipped);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_fulfillments', 0);

        $component->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame('fulfilled', Order::query()->sole()->status->value);
        $this->assertDatabaseCount('order_fulfillments', 1);
        $this->assertDatabaseCount('inventory_reservations', 0);

        $component->callMountedAction();
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_fulfillments', 1);
    }

    public function test_domain_field_errors_are_mapped_to_filament_form_paths_and_state_is_preserved(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        $platform = MarketplacePlatform::factory()->create();
        $this->actingAs($owner);

        $this->mock(OrderService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('saveAsShipped')->once()->andThrow(ValidationException::withMessages([
                'items.0.product_id' => 'The selected Product is not available.',
                'items.0.quantity' => 'The requested quantity is not available.',
                'marketplace_platform_id' => 'The selected Platform is not available.',
            ]));
        });

        $data = $this->validFormData($owner, $product, $warehouse, platform: $platform, quantity: 3);

        Livewire::test(CreateOrder::class)
            ->fillForm($data)
            ->call('create')
            ->assertHasErrors([
                'data.items.0.product_id',
                'data.items.0.quantity',
                'data.marketplace_platform_id',
            ])
            ->assertFormSet([
                'marketplace_platform_id' => $platform->id,
                'handled_by_employee_id' => $owner->employee->id,
                'items.0.product_id' => $product->id,
                'items.0.quantity' => 3,
                'items.0.selling_price' => '300.00',
            ]);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_save_draft_does_not_require_available_stock(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        $this->actingAs($owner);

        $this->internalDraft($this->validFormData($owner, $product, $warehouse, quantity: 11), $owner);

        $order = Order::query()->sole();
        $this->assertSame('draft', $order->status->value);
        $this->assertSame(11, $order->items()->sole()->ordered_quantity);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_responsibility_scope_failure_is_visible_on_the_product_field(): void
    {
        [, $product, $warehouse] = $this->foundation();
        $staff = User::factory()->create();
        Employee::factory()->for($staff)->role(EmployeeRole::Staff)->create(['email' => $staff->email]);
        $this->actingAs($staff->refresh());

        Livewire::test(CreateOrder::class)
            ->fillForm($this->validFormData($staff, $product, $warehouse))
            ->call('create')
            ->assertHasErrors(['data.items.0.product_id']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_unavailable_fulfilment_location_business_rule_is_shown_on_the_field(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        $this->actingAs($owner);

        $this->mock(OrderService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('saveAsShipped')->once()->andThrow(ValidationException::withMessages([
                'warehouse_id' => 'The selected Warehouse is not available.',
            ]));
        });

        Livewire::test(CreateOrder::class)
            ->fillForm($this->validFormData($owner, $product, $warehouse))
            ->call('create')
            ->assertHasErrors(['data.warehouse_id']);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_save_as_shipped_validation_failure_is_visible_and_creates_nothing(): void
    {
        [$owner, $product, $warehouse] = $this->foundation();
        $this->actingAs($owner);
        $saveAsShipped = ['name' => 'saveAsShipped', 'context' => ['schemaComponent' => 'content.form-actions']];

        Livewire::test(CreateOrder::class)
            ->fillForm($this->validFormData($owner, $product, $warehouse, quantity: 11))
            ->mountAction($saveAsShipped)
            ->callMountedAction()
            ->assertNotified('Order could not be saved');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_fulfillments', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_save_as_shipped_handler_is_not_publicly_invokable_by_livewire(): void
    {
        $method = new ReflectionMethod(CreateOrder::class, 'createShipped');

        $this->assertFalse($method->isPublic());
    }

    public function test_orders_resource_and_direct_pages_are_server_side_authorized(): void
    {
        [$owner] = $this->foundation();
        $inactive = User::factory()->create();
        Employee::factory()->for($inactive)->role(EmployeeRole::Staff)->inactive()->create(['email' => $inactive->email]);

        $this->actingAs($owner);
        $this->assertTrue(OrderResource::canViewAny());
        Livewire::test(ListOrders::class)->assertOk();

        $this->actingAs($inactive->refresh());
        $this->assertFalse(OrderResource::canViewAny());
        Livewire::test(CreateOrder::class)->assertForbidden();
    }

    public function test_staff_does_not_receive_the_fulfilment_action_by_default(): void
    {
        $this->foundation();
        $staff = User::factory()->create();
        Employee::factory()->for($staff)->role(EmployeeRole::Staff)->create(['email' => $staff->email]);
        $this->actingAs($staff->refresh());

        Livewire::test(CreateOrder::class)
            ->assertDontSee('Save Draft')
            ->assertDontSee('Save as Shipped');
    }

    public function test_explicitly_granted_staff_and_manager_receive_fulfilment_without_financial_fields(): void
    {
        $this->foundation();
        $staff = User::factory()->create();
        Employee::factory()->for($staff)->role(EmployeeRole::Staff)->create(['email' => $staff->email]);
        $manager = User::factory()->create();
        Employee::factory()->for($manager)->role(EmployeeRole::Manager)->create(['email' => $manager->email]);
        $this->grantFulfillTo($staff, $manager);

        foreach ([$staff->refresh(), $manager->refresh()] as $user) {
            $this->actingAs($user);

            Livewire::test(CreateOrder::class)
                ->assertSee('Save as Shipped')
                ->assertDontSee('Average Cost')
                ->assertDontSee('COGS')
                ->assertDontSee('Profit');
        }
    }

    private function internalDraft(array $data, User $actor): Order
    {
        return app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $data['warehouse_id'], $data['marketplace_platform_id'] ?? null, $data['external_order_number'] ?? null,
            $data['order_date'], $data['handled_by_employee_id'] ?? null, null,
            array_map(fn ($item) => new OrderItemData($item['product_id'], $item['quantity'], $item['selling_price'],
                salesConfigurationId: $item['sales_configuration_id'] ?? null, upgradeRecipeId: $item['upgrade_recipe_id'] ?? null), array_values($data['items'])),
            $data['idempotency_key'] ?? (string) Str::uuid(),
        ), $actor);
    }

    /** @return array{User, Product, Warehouse} */
    private function foundation(): array
    {
        $owner = User::factory()->create();
        Employee::factory()->for($owner)->role(EmployeeRole::Owner)->create(['email' => $owner->email]);
        $warehouse = Warehouse::query()->where('status', true)->where('is_default', true)->sole();
        $product = Product::factory()->create(['selling_price' => '300.00']);
        ProductInventory::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'available_quantity' => 10,
            'average_cost' => '100.0000',
        ]);

        return [$owner->refresh(), $product, $warehouse];
    }

    /** @return array<string, mixed> */
    private function validFormData(
        User $actor,
        Product $product,
        Warehouse $warehouse,
        ?MarketplacePlatform $platform = null,
        int $quantity = 1,
    ): array {
        return [
            'confirm_physical_shipment' => true,
            'warehouse_id' => $warehouse->id,
            'marketplace_platform_id' => $platform?->id,
            'external_order_number' => $platform === null ? null : 'TEST-ORDER-1',
            'order_date' => now()->toDateString(),
            'handled_by_employee_id' => $actor->employee->id,
            'items' => [[
                'product_id' => $product->id,
                'quantity' => $quantity,
                'selling_price' => '300.00',
            ]],
        ];
    }

    private function grantFulfillTo(User ...$users): void
    {
        $owner = Employee::query()->where('role', EmployeeRole::Owner->value)->sole()->user;

        foreach ($users as $user) {
            app(EmployeePermissionOverrideService::class)->change(
                $user->employee,
                OrderPermission::Fulfill->value,
                EmployeePermissionEffect::Allow,
                null,
                $owner,
            );
        }
    }

    /** @return array{SalesConfiguration, UpgradeRecipe} */
    private function validConfiguration(User $owner, Product $product, string $name): array
    {
        $profile = ProductHardwareProfile::query()->firstOrCreate(
            ['product_id' => $product->id],
            [
                'profile_version' => 1,
                'ram_upgradeable' => true,
                'max_supported_ram_mb' => 65536,
                'storage_upgradeable' => true,
                'created_by_user_id' => $owner->id,
                'updated_by_user_id' => $owner->id,
            ],
        );
        $profile->slots()->firstOrCreate(
            ['slot_key' => 'RAM-1'],
            [
                'subsystem' => 'ram',
                'interface_type' => 'DDR4',
                'is_soldered' => false,
                'is_occupied' => true,
                'base_capacity_value' => 8,
                'base_capacity_unit' => 'gb',
                'position' => 1,
            ],
        );
        $configuration = SalesConfiguration::query()->create([
            'product_id' => $product->id,
            'hardware_profile_version' => 1,
            'display_name' => $name,
            'target_ram_mb' => 8192,
            'suggested_selling_addon' => '100.00',
            'active' => true,
            'created_by_user_id' => $owner->id,
            'updated_by_user_id' => $owner->id,
        ]);
        $recipe = UpgradeRecipe::query()->create([
            'sales_configuration_id' => $configuration->id,
            'hardware_profile_version' => 1,
            'name' => "{$name} preferred build",
            'preferred' => true,
            'priority' => 1,
            'labour_unit_cost' => '0.0000',
            'active' => true,
            'created_by_user_id' => $owner->id,
            'updated_by_user_id' => $owner->id,
        ]);

        return [$configuration, $recipe];
    }
}
