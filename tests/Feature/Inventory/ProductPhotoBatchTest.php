<?php

namespace Tests\Feature\Inventory;

use App\Enums\EmployeeRole;
use App\Filament\Resources\Products\Pages\ImportProductPhotos;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Services\Products\ProductImageService;
use App\Services\Products\ProductPhotoBatch;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;
use ZipArchive;

class ProductPhotoBatchTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    private function archive(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'tpz-photo-test-');

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();
        $upload = UploadedFile::fake()->createWithContent('photos.zip', file_get_contents($path));
        unlink($path);

        return $upload;
    }

    public function test_products_entry_preview_apply_and_retry(): void
    {
        $this->withoutVite();
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListProducts::class)->assertActionVisible('importPhotos')->assertSeeHtml(ProductResource::getUrl('import-photos'));
        $this->get(ProductResource::getUrl('import-photos', panel: 'management'))->assertOk()->assertSee('Preview photos');
        $skus = ['demo-A', 'demo-B', 'demo-C', 'demo-D', 'demo-E', 'demo-F'];
        foreach ($skus as $sku) {
            $products[$sku] = Product::factory()->create(['sku' => $sku]);
        }
        $before = DB::table('products')->orderBy('id')->get();
        $photos = app(ProductImageService::class);
        $png = UploadedFile::fake()->image('a.png', 140, 80);
        $existing = $photos->normalize(UploadedFile::fake()->image('prior.png', 30, 40));
        $photos->persist($products['demo-C'], $owner, $existing);
        $csv = UploadedFile::fake()->createWithContent('map.csv', "sku,filename\ndemo-A,a.png\ndemo-B,a.png\ndemo-C,a.png\ndemo-D,a.png\ndemo-E,a.png\ndemo-E,a.png\ndemo-F,b.png\nunknown,a.png\nDEMO-A,a.png");
        $zip = $this->archive(['a.png' => $png->get(), 'b.png' => 'bad']);
        $page = Livewire::test(ImportProductPhotos::class)->set('csv', $csv)->set('archive', $zip)
            ->call('previewImport')->assertHasNoErrors()->assertSet('rows.0.status', 'Ready')->assertSet('rows.2.status', 'Already has photo')
            ->assertSet('rows.4.reason', 'Duplicate SKU')->assertSet('rows.5.reason', 'Duplicate SKU')->assertSet('rows.6.status', 'Needs review')
            ->assertSet('rows.7.reason', 'SKU unavailable')->assertSet('rows.8.reason', 'SKU unavailable')->assertSeeHtml('data:image/jpeg;base64,');
        $photos->persist($products['demo-D'], $owner, $existing);
        $page->call('applyImport')->assertHasNoErrors()->assertSet('saved', 2);
        $page->call('previewImport')->call('applyImport')->assertSet('saved', 0);
        $this->assertDatabaseCount('product_images', 4);
        foreach (['demo-C', 'demo-D'] as $sku) {
            $this->assertDatabaseHas('product_images', ['product_id' => $products[$sku]->id, 'jpeg_base64' => $existing]);
        }
        foreach (['demo-A', 'demo-B'] as $sku) {
            $this->assertDatabaseHas('product_images', ['product_id' => $products[$sku]->id, 'jpeg_base64' => $photos->normalize($png)]);
        }
        $this->assertEquals($before, DB::table('products')->orderBy('id')->get());
    }

    public function test_image_formats_and_archive_limits(): void
    {
        $batch = app(ProductPhotoBatch::class);
        $canvas = imagecreatetruecolor(40, 60);
        $files = [];
        foreach (['jpg' => 'imagejpeg', 'png' => 'imagepng', 'webp' => 'imagewebp'] as $extension => $encoder) {
            ob_start();
            $encoder($canvas);
            $files['demo.'.$extension] = ob_get_clean();
        }
        foreach ($batch->images($this->archive($files)) as $encoded) {
            $this->assertSame([800, 800, IMAGETYPE_JPEG], array_slice(getimagesizefromstring(base64_decode($encoded)), 0, 3));
        }
        foreach ([['huge.jpg' => str_repeat('z', 5 * 1024 * 1024 + 1)], ['a.jpg' => 'a', 'A.jpg' => 'b'], array_fill_keys(array_map(fn ($i) => $i.'.png', range(1, 21)), 'x')] as $invalid) {
            try {
                $batch->images($this->archive($invalid));
                $this->fail('Expected invalid archive.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('archive', $e->errors());
            }
        }
    }

    public function test_invalid_archives_and_revoked_permission(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $csv = UploadedFile::fake()->createWithContent('map.csv', "sku,filename\ndemo,a.png");
        $page = Livewire::test(ImportProductPhotos::class)->set('csv', $csv);
        foreach ([UploadedFile::fake()->createWithContent('bad.zip', 'bad'), $this->archive(['../a.png' => 'bad'])] as $bad) {
            $page->set('archive', $bad)->call('previewImport')->assertHasErrors('archive');
        }
        $owner->employee->update(['status' => false]);
        $owner->unsetRelation('employee');
        $page->call('applyImport')->assertForbidden();
        Livewire::test(ImportProductPhotos::class)->assertForbidden();
        $this->assertDatabaseCount('product_images', 0);
    }
}
