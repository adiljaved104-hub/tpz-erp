<?php

namespace Tests\Feature\Navigation;

use App\Actions\Orders\SaveAsShippedOrder;
use App\Actions\Purchases\CreatePurchase;
use App\Actions\Returns\CreateCustomerReturn;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Purchases\CreatePurchaseData;
use App\DTOs\Purchases\PurchaseItemData;
use App\DTOs\Returns\CreateCustomerReturnData;
use App\Enums\EmployeeRole;
use App\Filament\Pages\InventoryWorkspace;
use App\Filament\Pages\PurchasingWorkspace;
use App\Filament\Pages\ReturnsQcWorkspace;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Pages\TeamHrWorkspace;
use App\Livewire\OperationalResourceTable;
use App\Livewire\Workspaces\Records\EmbeddedEditProduct;
use App\Livewire\WorkspaceStockTable;
use App\Models\Employee;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductInventory;
use App\Models\Supplier;
use App\Services\DefaultWarehouseService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Qc\QcInspectionService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/** Actual component HTML, not hand-built replacement screens. All fixtures roll back. */
class WorkspaceB7VisualEvidenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_synthetic_operational_components_render_for_read_only_browser_review(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create(['name' => 'B7 Synthetic Owner'])->user;
        $owner->update(['name' => 'B7 Synthetic Owner']);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $warehouse = app(DefaultWarehouseService::class)->operationalDefault();
        $brand = ProductBrand::factory()->create(['name' => 'ASUS', 'normalized_name' => 'asus']);
        $category = ProductCategory::factory()->create(['name' => 'Laptop', 'normalized_name' => 'laptop']);
        $product = Product::factory()->create([
            'sku' => 'B7-SYNTHETIC-001', 'name' => 'Original synthetic ASUS ROG Strix G16 G614 Core i9 14th Gen 32GB 1TB RTX 4070',
            'brand_id' => $brand->id, 'brand' => 'ASUS', 'category_id' => $category->id, 'category' => 'Laptop',
            'model' => 'ROG Strix G16 G614', 'processor_model' => 'Core i9', 'processor_generation' => '14th Gen',
            'ram' => '32GB', 'storage' => '1TB SSD', 'graphics' => 'RTX 4070 8GB', 'screen_size' => '16″ QHD',
            'touch_screen' => false, 'color' => 'Gray', 'condition' => 'new',
            'manufacturer_part_number' => 'B7-DEMO-PN-NOT-FOR-SALE', 'upc' => '000000000001',
        ]);
        $inventory = ProductInventory::factory()->create([
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
            'available_quantity' => 10, 'reserved_quantity' => 0, 'average_cost' => '100.0000',
        ]);
        $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
            $warehouse->id, null, 'B7-SYNTHETIC-ORDER', today()->toDateString(), $owner->employee->id,
            'Synthetic local layout review only', [new OrderItemData($product->id, 1, '105.00')], (string) str()->uuid(),
        ), $owner)->load('fulfillment.items');
        app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
            $order->id, $warehouse->id, [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id,
                'quantity' => 1, 'return_reason' => 'other']], (string) str()->uuid(),
        ), $owner);
        app(QcInspectionService::class)->start([
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
            'serial' => 'B7-SYNTHETIC-QC-DEVICE', 'features' => [], 'idempotency_key' => (string) str()->uuid(),
        ], $owner);
        $supplier = Supplier::factory()->create([
            'name' => 'B7 Synthetic Supplier', 'contact_person' => 'Synthetic Contact',
            'email' => 'supplier@example.test', 'phone' => '0000000000', 'address' => 'Synthetic QA address only',
        ]);
        app(CreatePurchase::class)->handle(new CreatePurchaseData(
            $supplier->id, $warehouse->id, today()->toDateString(), [new PurchaseItemData($product->id, 2, '100.00')],
        ), $owner);

        $sales = Livewire::test(SalesWorkspace::class)->set('activeTab', 'orders')->assertSee($order->reference);
        $this->capture('sales-workspace', $sales->html());
        $stock = Livewire::test(InventoryWorkspace::class)->set('activeTab', 'inventory')->assertSee('ROG Strix G16 G614');
        $this->capture('inventory-workspace', $stock->html());
        foreach ([
            'purchasing-workspace' => [PurchasingWorkspace::class, 'Purchase Orders'],
            'returns-workspace' => [ReturnsQcWorkspace::class, 'Customer Returns'],
            'qc-workspace' => [ReturnsQcWorkspace::class, 'QC Inspections'],
            'hr-workspace' => [TeamHrWorkspace::class, 'Employees'],
        ] as $name => [$workspace, $label]) {
            $page = Livewire::test($workspace);
            $index = $page->viewData('moduleTabs')->search(fn (array $tab): bool => $tab['label'] === $label);
            $this->assertNotFalse($index);
            $page->call('selectModule', (string) $index)->assertOk();
            $this->capture($name, $page->html());
        }
        foreach (['purchases', 'suppliers', 'customer-returns', 'qc-inspections', 'employees', 'teams', 'warranty-repairs', 'safet-claims', 'expenses', 'tax-invoices', 'components'] as $module) {
            $table = Livewire::test(OperationalResourceTable::class, ['module' => $module])->assertOk();
            $this->capture($module, $table->html());
        }
        $edit = Livewire::test(EmbeddedEditProduct::class, ['record' => $product->id])->assertSee('Internal Display');
        $this->capture('product-edit-form', $edit->html(), form: true);
        $reserve = Livewire::test(WorkspaceStockTable::class)->call('prepareReserve', $inventory->id)->assertSee('Available to reserve');
        $this->capture('reserve-custom-dialog', $reserve->html());
        $this->assertSame('Original synthetic ASUS ROG Strix G16 G614 Core i9 14th Gen 32GB 1TB RTX 4070', $product->fresh()->name);
    }

    private function capture(string $name, string $html, bool $form = false): void
    {
        if (getenv('TPZ_B7_CAPTURE_UI') !== '1') {
            return;
        }
        $directory = base_path('output/b7/component-previews');
        File::ensureDirectoryExists($directory);
        foreach (['build', 'css', 'fonts'] as $assets) {
            File::copyDirectory(public_path($assets), $directory.'/'.$assets);
        }
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true, flags: JSON_THROW_ON_ERROR);
        $styles = Blade::render('@filamentStyles @livewireStyles');
        // Use the application's registered colors and normal loading/cloak CSS.
        // Resolve only asset origins locally; no application scripts are copied.
        $styles = str_replace(['http://localhost', rtrim(config('app.url'), '/')], '', $styles);
        foreach ($manifest as $entry) {
            if (str_ends_with($entry['file'], '.css')) {
                $styles .= '<link rel="stylesheet" href="build/'.e($entry['file']).'">';
            }
        }
        // No Livewire or authentication scripts: these exports cannot submit,
        // authenticate, perform stock operations or act as another application.
        // Interactive behavior is covered separately by actual Livewire tests.
        $body = $form ? '<div class="tpz-operational-form-dialog tpz-workspace-record-page" style="margin:1rem auto;background:white;padding:1rem;overflow:auto">'.$html.'</div>' : $html;
        File::put($directory.'/'.$name.'.html', '<!doctype html><html class="tpz-native-workspace"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>B7 '.e($name).' — synthetic component preview</title>'.$styles.'</head><body style="margin:0;padding:20px;background:#f5f8fa;font-family:Arial,sans-serif"><p style="margin:0 0 12px;color:#64748b;font-size:12px">Read-only actual component rendering · Synthetic B7 QA records · Not an authenticated end-to-end session</p><main class="fi-main">'.$body.'</main></body></html>');
    }
}
