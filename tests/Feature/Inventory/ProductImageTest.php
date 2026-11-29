<?php

namespace Tests\Feature\Inventory;

use App\Actions\Products\CreateProduct;
use App\Actions\Products\UpdateProduct;
use App\DTOs\Products\CreateProductData;
use App\DTOs\Products\UpdateProductData;
use App\Enums\EmployeeRole;
use App\Filament\Resources\Products\Pages\CreateProduct as CreateProductPage;
use App\Filament\Resources\Products\Pages\EditProduct as EditProductPage;
use App\Livewire\WorkspaceStockTable;
use App\Models\ProductInventory;
use App\Services\Products\ProductImageService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ProductImageTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    public function test_create_replace_remove_image_and_inventory_preview(): void
    {
        $f = $this->responsibilityFoundation();
        $owner = $f['owner'];
        $this->actingAs($owner);
        $product = app(CreateProduct::class)->handle(new CreateProductData(
            name: 'Catalog image test notebook',
            brandId: $f['brand']->id,
            categoryId: $f['product']->category_id,
            model: 'PHOTO-12345',
            productImage: UploadedFile::fake()->image('wide.png', 1600, 600),
        ), $owner);

        $encoded = DB::table('product_images')->where('product_id', $product->id)->value('jpeg_base64');
        $jpeg = base64_decode($encoded, true);
        $size = getimagesizefromstring($jpeg);
        $this->assertSame([800, 800, IMAGETYPE_JPEG], array_slice($size, 0, 3));
        $url = route('product-images.show', $product->id);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertContent($jpeg);

        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'available_quantity' => 7, 'reserved_quantity' => 2]);
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])
            ->call('details', $inventory->id)->assertSeeHtml('src="'.$url.'"');

        $update = fn (mixed $image = null, bool $remove = false) => new UpdateProductData(
            name: $product->name, brandId: $product->brand_id, categoryId: $product->category_id,
            condition: $product->condition, model: $product->model, productImage: $image, removeProductImage: $remove,
        );
        app(UpdateProduct::class)->handle($product, $update(), $owner);
        $this->assertSame($encoded, DB::table('product_images')->where('product_id', $product->id)->value('jpeg_base64'));
        app(UpdateProduct::class)->handle($product, $update(UploadedFile::fake()->image('portrait.jpg', 500, 1400)), $owner);
        $this->assertNotSame($encoded, DB::table('product_images')->where('product_id', $product->id)->value('jpeg_base64'));
        $this->assertSame(1, DB::table('product_images')->count());
        app(UpdateProduct::class)->handle($product, $update(remove: true), $owner);
        $this->assertDatabaseMissing('product_images', ['product_id' => $product->id]);
        $this->get($url)->assertNotFound();
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])
            ->call('details', $inventory->id)->assertDontSeeHtml('src="'.$url.'"');
        $this->assertSame(7, $inventory->fresh()->available_quantity);
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
    }

    public function test_invalid_upload_rejected_and_image_endpoint_is_scoped(): void
    {
        $f = $this->responsibilityFoundation();
        $owner = $f['owner'];
        $product = $f['product'];
        $service = app(ProductImageService::class);
        try {
            $service->normalize(UploadedFile::fake()->createWithContent('fake.jpg', '<svg onload="alert(1)"></svg>'));
            $this->fail('Non-image payload must be rejected.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('product_images', 0);
        }
        $service->persist($product, $owner, $service->normalize(UploadedFile::fake()->image('valid.png', 640, 480)));
        $other = $this->responsibilityUser(EmployeeRole::Staff);
        $this->actingAs($other)->get(route('product-images.show', $product->id))->assertNotFound();
        $this->actingAs($owner)->get(route('product-images.show', $product->id))->assertOk();
    }

    public function test_phone_jpeg_orientation_is_applied_before_resizing(): void
    {
        $original = UploadedFile::fake()->image('landscape.jpg', 600, 200);
        $jpeg = $original->get();
        // Minimal big-endian TIFF IFD0 with Orientation=6 (rotate clockwise).
        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
        $jpeg = substr($jpeg, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
        $upload = UploadedFile::fake()->createWithContent('phone.jpg', $jpeg);
        $this->assertSame(6, exif_read_data($upload->getPathname())['Orientation']);
        $normalized = imagecreatefromstring(base64_decode(app(ProductImageService::class)->normalize($upload), true));
        $this->assertSame(0xffffff, imagecolorat($normalized, 100, 400));
        $this->assertSame(0, imagecolorat($normalized, 400, 150));
    }

    public function test_product_create_and_edit_forms_offer_optional_picture_upload(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(CreateProductPage::class)->assertFormFieldExists('product_image');
        Livewire::test(EditProductPage::class, ['record' => $f['product']->id])->assertFormFieldExists('product_image');
    }
}
