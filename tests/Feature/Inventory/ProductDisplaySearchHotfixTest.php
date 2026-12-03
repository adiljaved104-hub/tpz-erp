<?php

namespace Tests\Feature\Inventory;

use App\Enums\EmployeePermissionEffect;
use App\Livewire\WorkspaceStockTable;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductInventory;
use App\Services\Authorization\EmployeePermissionOverrideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ProductDisplaySearchHotfixTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    public function test_apply_search_filters_rows_and_kpis_and_resets_pagination_without_stock_writes(): void
    {
        $f = $this->responsibilityFoundation(10, 2);
        $f['product']->update(['name' => 'ASUS TUF sample', 'brand' => 'ASUS']);
        $lenovo = Product::factory()->create(['name' => 'Lenovo ThinkPad X1', 'brand' => 'Lenovo',
            'manufacturer_part_number' => 'LEN-PART-001', 'upc' => '001234567890', 'processor_model' => 'Core Ultra 7 155H']);
        ProductInventory::factory()->create(['product_id' => $lenovo->id, 'available_quantity' => 7, 'reserved_quantity' => 2]);
        foreach (['Samsung Galaxy Book', 'Apple MacBook Pro'] as $name) {
            ProductInventory::factory()->create(['product_id' => Product::factory()->create(['name' => $name])->id,
                'available_quantity' => 3, 'reserved_quantity' => 0]);
        }
        $this->actingAs($f['owner']);
        $before = DB::table('product_inventories')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $table = Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])
            ->assertViewHas('summary', fn ($s) => $s['skus'] === 4 && $s['held'] === 23)
            ->set('search', 'Lenovo')->assertSet('applied', [])
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 4)
            ->call('setPage', 2, 'workspace-stock-page')->call('applyFilters')
            ->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 1 && $rows->total() === 1)
            ->assertViewHas('summary', fn ($s) => $s['skus'] === 1 && $s['held'] === 7 && $s['reserved'] === 2 && $s['sellable'] === 5)
            ->assertDontSee('ASUS TUF sample')->assertDontSee('Samsung Galaxy Book')->assertDontSee('Apple MacBook Pro');
        foreach (['LEN-PART-001', '001234567890', 'Ultra 7', $lenovo->sku] as $term) {
            $table->set('search', $term)->call('applyFilters')->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
        }
        $table->set('search', 'no-match')->call('applyFilters')
            ->assertViewHas('summary', fn ($s) => $s['skus'] === 0 && $s['held'] === 0 && $s['reserved'] === 0)
            ->call('resetFilters')->assertViewHas('rows', fn ($rows) => $rows->total() === 4);
        $this->assertSame($before, DB::table('product_inventories')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_inventory_search_supports_the_current_brand_relationship_even_without_legacy_brand_text(): void
    {
        $f = $this->responsibilityFoundation(10);
        $lenovo = ProductBrand::factory()->create(['name' => 'Lenovo', 'normalized_name' => 'lenovo']);
        $f['product']->update(['name' => 'ThinkPad X1', 'brand_id' => $lenovo->id, 'brand' => 'Legacy imported brand']);
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])->set('search', 'Lenovo')->call('applyFilters')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1)
            ->assertViewHas('summary', fn ($s) => $s['held'] === 10);
    }

    public function test_search_never_expands_an_employee_responsibility_scope(): void
    {
        $f = $this->responsibilityFoundation(10);
        $f['product']->update(['name' => 'Lenovo authorized title']);
        $this->grantInventoryResponsibility($f['employee'], $f['inventory'], $f['owner']);
        foreach (['inventory.view', 'inventory.view_location_balances'] as $key) {
            app(EmployeePermissionOverrideService::class)->change($f['employee'], $key, EmployeePermissionEffect::Allow, 'Synthetic search fixture', $f['owner']);
        }
        $hidden = ProductInventory::factory()->create(['product_id' => Product::factory()->create(['name' => 'Lenovo forbidden product'])->id]);
        $this->actingAs($f['employee']->user);
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])->set('search', 'Lenovo')->call('applyFilters')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1)
            ->assertDontSee('Lenovo forbidden product')->assertDontSee('Avg. Cost');
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
