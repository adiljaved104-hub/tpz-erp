<?php

namespace Tests\Feature\Inventory;

use App\Enums\EmployeeRole;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Livewire\WorkspaceStockTable;
use App\Models\Product;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Products\ProductImageService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ProductsListPhotoTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    public function test_stored_photo_column_follows_sku_in_classic_and_new_without_changing_search_or_sort(): void
    {
        $this->withoutVite();
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('management'));
        $photo = Product::factory()->create(['sku' => 'PHOTO-A', 'name' => 'Demo notebook with photo']);
        $blank = Product::factory()->create(['sku' => 'PHOTO-B', 'name' => 'Demo notebook without photo']);
        $images = app(ProductImageService::class);
        $images->persist($photo, $owner, $images->normalize(UploadedFile::fake()->image('demo.png', 120, 60)));
        $savedPhoto = DB::table('product_images')->where('product_id', $photo->id)->value('jpeg_base64');
        $url = route('product-images.show', $photo->id);

        foreach ([false, true] as $new) {
            app(NavigationPreferenceService::class)->setWorkspaceMode($owner, $new);
            $this->get(ProductResource::getUrl())->assertOk();
            $page = Livewire::test(ListProducts::class)->assertCanSeeTableRecords([$photo, $blank])->assertTableColumnExists('photo');
            $this->assertSame(['sku', 'photo', 'name'], array_slice(array_keys($page->instance()->getTable()->getColumns()), 0, 3));
            $page->assertSeeHtml('src="'.$url.'"')->assertDontSeeHtml('src="'.route('product-images.show', $blank->id).'"')
                ->assertSeeHtml('loading="lazy"')->assertSeeHtml('decoding="async"')->assertSeeHtml('tpz-product-list-photo')
                ->assertSeeHtml('alt="Photo of Demo notebook with photo"')->assertSeeHtml('width="80" height="60"')
                ->assertSeeHtml('width="160" height="120"')->assertSeeHtml('href="'.ProductResource::getUrl('view', ['record' => $photo]).'"');
            $records = $page->instance()->getTableRecords();
            $this->assertTrue((bool) $records->firstWhere('id', $photo->id)->has_product_photo);
            $this->assertFalse((bool) $records->firstWhere('id', $blank->id)->has_product_photo);
            $page->sortTable('sku', 'desc')->assertCanSeeTableRecords([$blank, $photo], inOrder: true);
            $page->searchTable('PHOTO-A')->assertCanSeeTableRecords([$photo])->assertCanNotSeeTableRecords([$blank]);
            $page->searchTable('without photo')->assertCanSeeTableRecords([$blank])->assertCanNotSeeTableRecords([$photo]);
        }
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($this->responsibilityUser(EmployeeRole::Staff))->get($url)->assertNotFound();
        $this->assertDatabaseCount('product_images', 1);
        $this->assertSame($savedPhoto, DB::table('product_images')->where('product_id', $photo->id)->value('jpeg_base64'));
    }

    public function test_product_details_fits_only_the_display_copy_in_both_interfaces(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $images = app(ProductImageService::class);
        $encoded = $images->normalize(UploadedFile::fake()->image('wide-margin.png', 250, 150));
        $images->persist($f['product'], $f['owner'], $encoded);
        foreach ([false, true] as $new) {
            app(NavigationPreferenceService::class)->setWorkspaceMode($f['owner'], $new);
            Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])
                ->call('details', $f['inventory']->id)
                ->assertSeeHtml('tpz-ref-identity--photo')
                ->assertSeeHtml('tpz-ref-product-fitted')
                ->assertSeeHtml('role="img"')
                ->assertSeeHtml('src="'.route('product-images.show', $f['product']->id).'"');
        }
        $this->assertSame($encoded, DB::table('product_images')->where('product_id', $f['product']->id)->value('jpeg_base64'));
    }
}
