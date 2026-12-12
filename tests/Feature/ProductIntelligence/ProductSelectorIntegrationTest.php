<?php

namespace Tests\Feature\ProductIntelligence;

use App\DTOs\ProductIntelligence\ProductMatchRequest;
use App\Enums\EmployeeRole;
use App\Enums\InventoryItemType;
use App\Enums\ProductMatchContext;
use App\Filament\Resources\Quotations\Pages\CreateQuotation;
use App\Filament\Resources\WebSalesOrders\Pages\CreateWebSalesOrder;
use App\Models\Employee;
use App\Models\InventoryReservation;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ProductIntelligence\ProductMatchService;
use App\Services\ProductIntelligence\ProductSearchOptions;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ProductSelectorIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    public function test_web_sales_uses_bounded_stock_aware_product_intelligence_and_excludes_components(): void
    {
        $owner = $this->owner();
        $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $warehouse->forceFill(['is_default' => true, 'status' => true])->save();
        $product = Product::factory()->create(['sku' => 'TPZ-WEB-840', 'name' => 'HP EliteBook 840 G8 i5 16GB 512GB']);
        $component = Product::factory()->create(['sku' => 'RAM-WEB-16', 'name' => '16GB DDR4 RAM', 'inventory_item_type' => InventoryItemType::Component]);
        ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 3]);
        ProductInventory::factory()->create(['product_id' => $component->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 10]);
        $this->actingAs($owner);

        $field = collect(Livewire::test(CreateWebSalesOrder::class)->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($field): bool => $field->getName() === 'product_id');

        $this->assertInstanceOf(Select::class, $field);
        $this->assertSame([], $field->getOptions());
        $results = $field->getSearchResults('HP 840 G8 16 512');
        $this->assertArrayHasKey($product->id, $results);
        // B6.1 already labels the scoped stock hint this way; pinned Staging
        // reproduces the former stale capitalization/wording assertion.
        $this->assertStringContainsString('Available sellable: 3', $results[$product->id]);
        $this->assertArrayNotHasKey($component->id, $field->getSearchResults('RAM-WEB-16'));
    }

    public function test_quotation_uses_shared_advisory_search_without_reserving_stock_or_components(): void
    {
        $owner = $this->owner();
        $brand = ProductBrand::factory()->create(['name' => 'Lenovo', 'normalized_name' => 'lenovo']);
        $product = Product::factory()->create(['sku' => 'TPZ-QT-T14', 'name' => 'Lenovo ThinkPad T14 Gen 2 i5 16GB 512GB', 'brand' => 'Lenovo', 'brand_id' => $brand->id, 'model' => 'T14 Gen 2', 'ram' => '16GB', 'storage' => '512GB']);
        $component = Product::factory()->create(['sku' => 'SSD-QT-512', 'name' => '512GB NVMe SSD', 'inventory_item_type' => InventoryItemType::Component]);
        $this->actingAs($owner);

        $field = collect(Livewire::test(CreateQuotation::class)->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($field): bool => $field->getName() === 'product_id');
        $results = $field->getSearchResults('Lenovo T14 Gen 2 16/512');

        $this->assertArrayHasKey($product->id, $results);
        $this->assertStringContainsString('Model: T14GEN2', $results[$product->id]);
        $this->assertArrayNotHasKey($component->id, $field->getSearchResults('SSD-QT-512'));
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_operational_identifier_search_keeps_duplicate_detection_and_original_identity_unchanged(): void
    {
        $owner = $this->owner();
        $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $product = Product::factory()->create([
            'name' => 'Original catalog name', 'internal_display_title' => 'Verified internal alias',
            'manufacturer_part_number' => 'B7PN998877', 'upc' => '001234567890',
            'model' => 'Verified model', 'processor_model' => 'Core i7', 'ram' => '16GB',
            'storage' => '512GB SSD', 'graphics' => 'Intel Iris Xe',
        ]);
        $before = $product->refresh()->getRawOriginal();
        foreach (['001234567890', 'B7PN998877', 'Verified internal alias'] as $search) {
            $options = app(ProductSearchOptions::class)->search($search, ProductMatchContext::OrderDraft, $owner, $warehouse->id);
            $this->assertArrayHasKey($product->id, $options, $search);
            $this->assertStringContainsString('Verified internal alias', $options[$product->id]);
            $this->assertStringContainsString('P/N: B7PN998877 | UPC: 001234567890', $options[$product->id]);
        }
        $matcher = app(ProductMatchService::class);
        $normal = $matcher->match(new ProductMatchRequest('Original catalog name', ProductMatchContext::ProductCreation, $owner));
        $flagged = $matcher->match(new ProductMatchRequest('Original catalog name', ProductMatchContext::ProductCreation, $owner, includeOperationalMetadata: true));
        $this->assertSame($normal->toJson(), $flagged->toJson());
        $this->assertSame($before, $product->refresh()->getRawOriginal());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_exact_sku_survives_candidate_limit_and_cannot_expand_responsibility_scope(): void
    {
        $foundation = $this->responsibilityFoundation();
        $staff = $foundation['employee']->user;
        app(ResponsibilityAssignmentService::class)->create(
            $this->assignmentData($foundation), $foundation['owner'],
        );
        config(['product_matching.candidate_limit' => 3]);
        foreach (range(1, 4) as $number) {
            Product::factory()->create(['sku' => 'TPZ-00000'.$number, 'name' => 'Unrelated laptop', 'brand_id' => $foundation['brand']->id, 'brand' => $foundation['brand']->name]);
        }
        $exact = Product::factory()->create(['sku' => 'TPZ-000364', 'name' => 'Lenovo ThinkBook 16 G8 IAL',
            'brand_id' => $foundation['brand']->id, 'brand' => $foundation['brand']->name]);
        $request = new ProductMatchRequest(query: 'TPZ-000364', context: ProductMatchContext::OrderDraft, user: $staff,
            warehouseId: $foundation['inventory']->warehouse_id, platformId: $foundation['platform']->id);
        $results = app(ProductMatchService::class)->match($request);
        $this->assertSame($exact->id, $results->first()?->productId);
        $this->assertLessThanOrEqual(3, app(ProductMatchService::class)->lastMetrics()['candidate_count']);
        $otherBrand = ProductBrand::factory()->create(['name' => 'Other authorized scope', 'normalized_name' => 'other-authorized-scope']);
        $hidden = Product::factory()->create(['sku' => 'TPZ-HIDDEN-364', 'brand_id' => $otherBrand->id, 'brand' => $otherBrand->name]);
        $denied = app(ProductMatchService::class)->match(new ProductMatchRequest(query: $hidden->sku,
            context: ProductMatchContext::OrderDraft, user: $staff, warehouseId: $foundation['inventory']->warehouse_id,
            platformId: $foundation['platform']->id));
        $this->assertFalse($denied->contains(fn ($result): bool => $result->productId === $hidden->id));
        $this->assertSame(0, InventoryReservation::where('product_id', $exact->id)->count());
    }

    private function owner(): User
    {
        $email = 'selector-owner-'.Str::lower(Str::random(8)).'@example.com';
        $user = User::factory()->create(['email' => $email]);
        Employee::factory()->for($user)->role(EmployeeRole::Owner)->create(['email' => $email]);

        return $user->refresh();
    }
}
