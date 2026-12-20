<?php

namespace Tests\Feature\Inventory;

use App\Enums\EmployeeRole;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ImportProductImageLinks;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Services\Products\ProductImageLinkFetcher;
use App\Services\Products\ProductImageService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ProductImageLinksTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    private function fakeFetcher(string $bytes, array $addresses = ['8.8.8.8']): ProductImageLinkFetcher
    {
        $fetcher = new class($bytes, $addresses) extends ProductImageLinkFetcher
        {
            public array $connections = [];

            public function __construct(private string $bytes, private array $ips) {}

            protected function addresses(string $host): array
            {
                return $this->ips;
            }

            protected function download(string $url, string $host, string $address): string
            {
                $this->connections[] = [$url, $host, $address];

                return $this->bytes;
            }
        };
        $this->app->instance(ProductImageLinkFetcher::class, $fetcher);

        return $fetcher;
    }

    public function test_csv_export_preview_shared_save_rerun_and_concurrent_photo(): void
    {
        $this->withoutVite();
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $png = UploadedFile::fake()->image('demo.png', 200, 100)->get();
        $fetcher = $this->fakeFetcher($png);
        foreach (['LINK-A', 'LINK-B', 'LINK-C', 'LINK-D', 'LINK-E', 'LINK-F'] as $sku) {
            $products[$sku] = Product::factory()->create(['sku' => $sku]);
        }
        $before = DB::table('products')->orderBy('id')->get();
        $page = Livewire::test(ImportProductImageLinks::class)->call('exportProducts')->assertFileDownloaded('product-image-links.csv');
        Livewire::test(ListProducts::class)->assertActionVisible('imageLinks');
        $this->get(ProductResource::getUrl('image-links', panel: 'management'))->assertOk()->assertSee('Export products CSV');
        $csv = UploadedFile::fake()->createWithContent('map.csv', "sku,title,image_link\nLINK-A,Do not overwrite,https://images.public.com/a.png\nLINK-B,Ignore,https://images.public.com/a.png\nLINK-C,Ignore,\nLINK-D,Ignore,https://images.public.com/d.png\nLINK-E,Ignore,https://images.public.com/e.png\nLINK-E,Ignore,https://images.public.com/e.png\nmissing,Ignore,https://images.public.com/a.png");
        $page->set('csv', $csv)->call('previewImport')->assertHasNoErrors()->assertSet('rows.0.status', 'Ready')
            ->assertSet('rows.2.status', 'Blank link skipped')->assertSet('rows.4.reason', 'Duplicate SKU')->assertSet('rows.6.reason', 'SKU unavailable')
            ->assertSeeHtml('data:image/jpeg;base64,');
        $this->assertCount(2, $fetcher->connections);
        $photos = app(ProductImageService::class);
        $prior = $photos->normalize(UploadedFile::fake()->image('prior.png', 20, 30));
        $photos->persist($products['LINK-D'], $owner, $prior);
        $page->call('applyImport')->assertHasNoErrors()->assertSet('saved', 2);
        $this->assertDatabaseHas('product_images', ['product_id' => $products['LINK-D']->id, 'jpeg_base64' => $prior]);
        $page->call('previewImport')->assertSet('rows.0.status', 'Already has photo')->call('applyImport')->assertSet('saved', 0);
        $this->assertEquals($before, DB::table('products')->orderBy('id')->get());
        $this->assertDatabaseCount('product_images', 3);
    }

    public function test_single_edit_fetch_requires_explicit_intent_and_uses_existing_save_flow(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $fetcher = $this->fakeFetcher(UploadedFile::fake()->image('demo.png', 60, 40)->get());
        $photos = app(ProductImageService::class);
        $prior = $photos->normalize(UploadedFile::fake()->image('prior.png', 20, 30));
        $photos->persist($f['product'], $f['owner'], $prior);
        $page = Livewire::test(EditProduct::class, ['record' => $f['product']->id])->assertFormFieldExists('product_image')
            ->assertFormFieldExists('image_link_fetch')->set('imageLink', 'https://images.public.com/a.png')->call('fetchImageLink')->assertHasNoErrors();
        $page->call('save')->assertHasNoErrors();
        $this->assertDatabaseHas('product_images', ['product_id' => $f['product']->id, 'jpeg_base64' => $prior]);
        $page->set('useImageLink', true)->call('save')->assertHasErrors('imageLink');
        $page->set('replaceFromImageLink', true)->call('save')->assertHasNoErrors();
        $this->assertDatabaseHas('product_images', ['product_id' => $f['product']->id, 'jpeg_base64' => $photos->normalize(UploadedFile::fake()->createWithContent('demo.png', UploadedFile::fake()->image('demo.png', 60, 40)->get()))]);
        $this->assertCount(1, $fetcher->connections);
    }

    public function test_unsafe_sources_and_invalid_image_bytes_are_rejected_before_saving(): void
    {
        foreach (['http://images.public.com/a.jpg', 'https://user:pass@images.public.com/a.jpg', 'https://127.0.0.1/a.jpg', 'https://[::1]/a.jpg', 'https://images.local/a.jpg', 'https://images.public.com:8443/a.jpg', 'https://images.public.com/a.jpg#fragment'] as $url) {
            $fetcher = $this->fakeFetcher('bad');
            try {
                $fetcher->fetch($url);
                $this->fail('Unsafe source accepted.');
            } catch (ValidationException) {
                $this->assertCount(0, $fetcher->connections);
            }
        }
        foreach (['127.0.0.1', '10.0.0.1', '169.254.169.254', '100.64.0.1', '192.168.1.2', '0.0.0.0', '224.0.0.1', '::1'] as $ip) {
            $fetcher = $this->fakeFetcher('bad', ['8.8.8.8', $ip]);
            try {
                $fetcher->fetch('https://images.public.com/a.jpg');
                $this->fail('Private DNS address accepted.');
            } catch (ValidationException) {
                $this->assertCount(0, $fetcher->connections);
            }
        }
        $this->expectException(ValidationException::class);
        $this->fakeFetcher('<html>not an image</html>')->fetch('https://images.public.com/a.jpg');
    }

    public function test_export_defaults_to_blank_photos_and_preview_expiry_blocks_apply(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $a = Product::factory()->create(['sku' => 'EXPORT-A', 'name' => 'Demo A', 'internal_display_title' => 'Current A']);
        $b = Product::factory()->create(['sku' => 'EXPORT-B', 'name' => 'Demo B', 'internal_display_title' => 'Current B']);
        $image = UploadedFile::fake()->image('demo.png', 80, 80);
        app(ProductImageService::class)->persist($b, $owner, app(ProductImageService::class)->normalize($image));
        $page = Livewire::test(ImportProductImageLinks::class);
        $page->call('exportProducts')->assertFileDownloaded('product-image-links.csv', "sku,title,image_link\nEXPORT-A,\"Current A\",\n");
        $this->fakeFetcher($image->get());
        $csv = UploadedFile::fake()->createWithContent('map.csv', "sku,title,image_link\nEXPORT-A,Ignored,https://images.public.com/a.png");
        $page->set('csv', $csv)->call('previewImport')->assertHasNoErrors();
        $this->travel(16)->minutes();
        $page->call('applyImport')->assertHasErrors('csv');
        $this->assertDatabaseMissing('product_images', ['product_id' => $a->id]);
    }

    public function test_broken_link_is_reviewed_and_single_product_detects_concurrent_picture_change(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->fakeFetcher('<html>broken</html>');
        $csv = UploadedFile::fake()->createWithContent('map.csv', "sku,title,image_link\n".$f['product']->sku.',Ignored,https://images.public.com/a.png');
        Livewire::test(ImportProductImageLinks::class)->set('csv', $csv)->call('previewImport')->assertHasNoErrors()->assertSet('rows.0.status', 'Needs review');
        $this->fakeFetcher(UploadedFile::fake()->image('a.png', 60, 60)->get());
        $edit = Livewire::test(EditProduct::class, ['record' => $f['product']->id])->set('imageLink', 'https://images.public.com/a.png')->call('fetchImageLink')->assertHasNoErrors();
        $photos = app(ProductImageService::class);
        $other = $photos->normalize(UploadedFile::fake()->image('other.png', 80, 100));
        $photos->persist($f['product'], $f['owner'], $other);
        $edit->set('useImageLink', true)->set('replaceFromImageLink', true)->call('save')->assertHasErrors('imageLink');
        $this->assertDatabaseHas('product_images', ['product_id' => $f['product']->id, 'jpeg_base64' => $other]);
    }

    public function test_transport_pins_dns_blocks_redirects_and_bounds_response_bytes(): void
    {
        $fetcher = new class extends ProductImageLinkFetcher
        {
            public function inspect(string &$bytes, int &$headers): array
            {
                return $this->options('images.public.com', '8.8.8.8', $bytes, $headers);
            }
        };
        $bytes = '';
        $headers = 0;
        $options = $fetcher->inspect($bytes, $headers);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(['images.public.com:443:8.8.8.8'], $options[CURLOPT_RESOLVE]);
        $this->assertSame('', $options[CURLOPT_PROXY]);
        $this->assertSame(CURL_IPRESOLVE_V4, $options[CURLOPT_IPRESOLVE]);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $write = $options[CURLOPT_WRITEFUNCTION];
        $this->assertSame(ProductImageLinkFetcher::MAX_BYTES, $write(null, str_repeat('x', ProductImageLinkFetcher::MAX_BYTES)));
        $this->assertSame(0, $write(null, 'x'));
        $this->assertSame(ProductImageLinkFetcher::MAX_BYTES, strlen($bytes));
        $header = $options[CURLOPT_HEADERFUNCTION];
        $this->assertSame(32768, $header(null, str_repeat('x', 32768)));
        $this->assertSame(0, $header(null, 'x'));
    }

    public function test_revoked_permission_blocks_export_preview_apply_and_single_fetch(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $pages = array_map(fn ($i) => Livewire::test(ImportProductImageLinks::class), range(1, 3));
        $edit = Livewire::test(EditProduct::class, ['record' => $f['product']->id]);
        $f['owner']->employee->update(['status' => false]);
        $f['owner']->unsetRelation('employee');
        $pages[0]->call('exportProducts')->assertForbidden();
        $pages[1]->call('previewImport')->assertForbidden();
        $pages[2]->call('applyImport')->assertForbidden();
        Livewire::test(ImportProductImageLinks::class)->assertForbidden();
    }
}
