<?php

namespace Tests\Feature\ProductIntelligence;

use App\Actions\Products\CreateProduct;
use App\Actions\Products\UpdateProduct;
use App\DTOs\Products\CreateProductData;
use App\DTOs\Products\UpdateProductData;
use App\Enums\EmployeeRole;
use App\Enums\ProductCondition;
use App\Models\Employee;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Products\OperationalProductDisplay;
use App\Services\Products\ProductTitleService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OperationalProductDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_actions_save_metadata_without_replacing_original_or_document_titles(): void
    {
        $owner = $this->actor(EmployeeRole::Owner);
        $brand = ProductBrand::factory()->create();
        $category = ProductCategory::factory()->create();
        $product = app(CreateProduct::class)->handle(new CreateProductData(
            name: 'Original complete catalog title', brandId: $brand->id, categoryId: $category->id,
            internalDisplayTitle: 'Compact internal title', manufacturerPartNumber: 'VERIFIED-PN', upc: '001234567890',
        ), $owner);
        $titles = app(ProductTitleService::class);
        $official = $titles->accounting($product);
        $sku = $product->sku;

        // Existing imports/mobile callers omit new metadata: preserve it on update.
        app(UpdateProduct::class)->handle($product, new UpdateProductData(
            name: $product->name, brandId: $brand->id, categoryId: $category->id,
            condition: ProductCondition::New,
        ), $owner);
        $product->refresh();
        $this->assertSame('Compact internal title', $product->internal_display_title);
        $this->assertSame('001234567890', $product->upc);
        $this->assertSame($official, $titles->accounting($product));
        $this->assertSame('Original complete catalog title', $product->name);
        $this->assertSame($sku, $product->sku);

        app(UpdateProduct::class)->handle($product, new UpdateProductData(
            name: $product->name, brandId: $brand->id, categoryId: $category->id,
            condition: ProductCondition::New, displayMetadataProvided: true,
        ), $owner);
        $this->assertNull($product->refresh()->internal_display_title);
        $this->assertNull($product->manufacturer_part_number);
        $this->assertNull($product->upc);
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'product.operational_display_changed', 'actor_user_id' => $owner->id, 'subject_id' => $product->id,
        ]);
    }

    public function test_unauthorized_metadata_update_does_not_change_product(): void
    {
        $owner = $this->actor(EmployeeRole::Owner);
        $staff = $this->actor(EmployeeRole::Staff);
        $brand = ProductBrand::factory()->create();
        $category = ProductCategory::factory()->create();
        $product = app(CreateProduct::class)->handle(new CreateProductData(
            name: 'Original protected title', brandId: $brand->id, categoryId: $category->id,
            internalDisplayTitle: 'Protected internal title',
        ), $owner);
        $before = $product->refresh()->getRawOriginal();
        try {
            app(UpdateProduct::class)->handle($product, new UpdateProductData(
                name: $product->name, brandId: $brand->id, categoryId: $category->id,
                condition: ProductCondition::New, internalDisplayTitle: 'Unauthorized change', displayMetadataProvided: true,
            ), $staff);
            $this->fail('Unauthorized product updates must be rejected.');
        } catch (AuthorizationException) {
            $this->assertSame($before, $product->refresh()->getRawOriginal());
        }
    }

    public function test_component_escapes_untrusted_titles_and_formatter_executes_no_queries(): void
    {
        $product = new Product(['name' => '<script>alert(1)</script>', 'internal_display_title' => '<img src=x onerror=alert(1)>']);
        DB::enableQueryLog();
        app(OperationalProductDisplay::class)->format($product);
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        $html = view('components.products.operational-display', ['product' => $product])->render();
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;img', $html);
    }

    public function test_dry_run_renders_proposed_display_and_provenance_without_saving(): void
    {
        $this->actingAs($this->actor(EmployeeRole::Owner));
        $product = Product::factory()->create([
            'name' => 'ASUS TUF Gaming F16 FX608JMR 16" FHD+ 165Hz Intel Core i7-14650HX 32GB RAM RTX 5060 1TB SSD Jaeger Gray (90NR0NB1-M003N0)',
            'brand' => 'ASUS', 'model' => 'FX608JMR', 'processor' => null, 'processor_class' => null,
            'processor_model' => null, 'processor_generation' => null, 'ram' => null,
            'storage' => null, 'graphics' => null, 'screen_size' => null, 'touch_screen' => null,
            'color' => null, 'manufacturer_part_number' => null, 'upc' => null,
        ]);
        $before = $product->refresh()->getRawOriginal();
        $html = view('components.products.display-review', ['products' => collect([$product])])->render();
        $this->assertStringContainsString('ASUS TUF Gaming F16 FX608JMR', $html);
        $this->assertStringContainsString('Core i7-14650HX (14th Gen) | 32GB RAM | 1TB SSD', $html);
        $this->assertStringContainsString('[Title-derived]', $html);
        $this->assertStringContainsString('[Recorded]', $html);
        $this->assertSame($before, $product->refresh()->getRawOriginal());
    }

    public function test_all_owner_screenshot_titles_render_real_cells_and_read_only_dry_run_counts(): void
    {
        $this->actingAs($this->actor(EmployeeRole::Staff));
        $fixtures = require dirname(__DIR__, 2).'/Fixtures/Products/owner-main-display-titles.php';
        $products = collect($fixtures)->map(fn ($row, $sku) => new Product([
            'sku' => $sku, 'name' => $row[0], 'category' => $row[1], 'model' => $row[2],
        ]));
        $before = $products->map->getAttributes()->all();
        $productCount = Product::query()->count();
        foreach ($fixtures as $sku => [$title, $category, $model, $facts]) {
            $html = view('components.products.operational-display', ['product' => $products->get($sku)])->render();
            $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            foreach ($facts as $fact) {
                $fact = str_replace(['1TBSSD', '16GB Memory RAM'], ['1TB SSD', '16GB RAM'], $fact);
                $this->assertStringContainsString(mb_strtolower($fact), mb_strtolower($visible), $sku);
            }
            $this->assertStringContainsString(e($title), $html);
        }
        $html = view('components.products.display-review', ['products' => $products])->render();
        $this->assertSame(29, substr_count($html, 'data-status='));
        $this->assertStringContainsString('Reviewed: 29', $html);
        $this->assertStringContainsString('Conflicts: 1', $html);
        $this->assertStringContainsString('Filter product display results', $html);
        $this->assertStringContainsString('Optional / unavailable', $html);
        $this->assertStringContainsString('<details>', $html);
        $this->assertStringContainsString('tpz-display-review-table', $html);
        $this->assertStringNotContainsString('Review verified attributes', $html);
        $this->assertSame($before, $products->map->getAttributes()->all());
        $this->assertSame($productCount, Product::query()->count());
    }

    private function actor(EmployeeRole $role): User
    {
        $user = User::factory()->create();
        Employee::factory()->for($user)->role($role)->create(['email' => $user->email, 'status' => true]);

        return $user->refresh();
    }
}
