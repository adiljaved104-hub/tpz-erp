<?php

namespace Tests\Feature\Invoices;

use App\Models\Employee;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketplaceInvoiceMigrationCompatibilityTest extends TestCase
{
    public function test_full_migration_workflow_preserves_existing_data_and_enforces_unique_link(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $this->assertStringStartsWith('tpz_b6_migration_rehearsal_', DB::connection()->getDatabaseName());
            $this->assertStringStartsWith('8.4.', DB::selectOne('SELECT VERSION() AS version')->version);
        } else {
            $this->assertSame('sqlite', DB::getDriverName());
            $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        }
        $this->assertFalse(Schema::hasTable('migrations'), 'Rehearsal requires an empty disposable database; never reset an existing schema.');
        $migration = '2026_12_02_180000_add_marketplace_order_invoice_workflow.php';
        $paths = collect(glob(database_path('migrations/*.php')))->reject(fn ($file) => basename($file) === $migration)
            ->map(fn ($file) => 'database/migrations/'.basename($file))->values()->all();
        // Migrate a brand-new in-memory DB normally. Never reset/drop a schema.
        $this->artisan('migrate', ['--force' => true, '--path' => $paths])->assertExitCode(0);
        $actor = User::factory()->create();
        $employee = Employee::factory()->for($actor)->create();
        $platforms = [];
        foreach (['amazon_uae', 'temu', 'trendyol', 'noon', 'demo_amazon_uae'] as $code) {
            $platforms[$code] = DB::table('marketplace_platforms')->insertGetId([
                'code' => $code, 'name' => $code, 'normalized_name' => $code, 'status' => true, 'created_by_user_id' => $actor->id,
            ]);
        }
        $product = Product::factory()->create();
        $warehouse = Warehouse::query()->where('code', 'MAIN')->sole();
        $stock = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id]);
        $orderId = DB::table('orders')->insertGetId([
            'reference' => 'SYNTHETIC-HISTORICAL-B6', 'source' => 'manual', 'status' => 'fulfilled', 'warehouse_id' => $warehouse->id,
            'marketplace_platform_id' => $platforms['amazon_uae'], 'order_date' => '2026-11-25', 'subtotal' => '100.00',
            'discount_total' => '0.00', 'vat_total' => '0.00', 'grand_total' => '100.00', 'handled_by_employee_id' => $employee->id,
            'created_by_user_id' => $actor->id, 'idempotency_key' => (string) Str::uuid(),
        ]);
        $invoiceId = DB::table('tax_invoices')->insertGetId([
            'invoice_number' => 'SYNTHETIC-HISTORICAL-INVOICE', 'source_order_id' => $orderId,
            'order_reference' => 'SYNTHETIC-HISTORICAL-B6', 'invoice_date' => '2026-11-25',
            'customer_name' => 'Historical synthetic customer', 'customer_address' => 'Synthetic address',
            'vat_rate' => '5.00', 'subtotal_excluding_vat' => '95.24', 'vat_amount' => '4.76', 'grand_total' => '100.00',
            'seller_snapshot' => json_encode(['company_name_en' => 'Original synthetic seller']), 'terms_en_snapshot' => 'Original terms',
            'status' => 'issued', 'created_by_user_id' => $actor->id, 'idempotency_key' => (string) Str::uuid(),
            'verification_token' => bin2hex(random_bytes(32)), 'issued_at' => now(),
        ]);
        $original = (array) DB::table('tax_invoices')->find($invoiceId);
        $inventory = (array) DB::table('product_inventories')->find($stock->id);
        $this->artisan('migrate', ['--force' => true, '--path' => ['database/migrations/'.$migration]])->assertExitCode(0);
        $this->assertSame($original, (array) DB::table('tax_invoices')->find($invoiceId));
        $this->assertSame($inventory, (array) DB::table('product_inventories')->find($stock->id));
        $this->assertNull(DB::table('orders')->where('id', $orderId)->value('invoice_customer_name'));
        $this->assertSame(0, DB::table('marketplace_order_invoices')->count());
        foreach ($platforms as $code => $id) {
            $this->assertSame(in_array($code, ['amazon_uae', 'temu', 'trendyol'], true), (bool) DB::table('marketplace_platforms')->where('id', $id)->value('automatic_tax_invoice_enabled'));
        }
        $this->assertTrue(Schema::hasColumn('order_items', 'invoice_description'));
        DB::table('marketplace_order_invoices')->insert(['order_id' => $orderId, 'tax_invoice_id' => $invoiceId, 'idempotency_key' => (string) Str::uuid()]);
        try {
            DB::table('marketplace_order_invoices')->insert(['order_id' => $orderId, 'idempotency_key' => (string) Str::uuid()]);
            $this->fail('Duplicate workflow order link accepted');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('marketplace_order_invoices')->count());
        }
    }
}
