<?php

namespace Tests\Feature\Invoices;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TaxInvoiceCustomerRevisionMigrationTest extends TestCase
{
    public function test_additive_upgrade_empty_rollback_and_reapply_leave_legacy_rows_untouched(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $original = DB::getDefaultConnection();
        config(['database.connections.r01_empty_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('r01_empty_sqlite');
        Schema::clearResolvedInstance('db.schema');
        try {
            $this->assertSame(':memory:', DB::connection()->getDatabaseName());
            $this->assertSame([], Schema::getTableListing());
            Schema::create('users', fn (Blueprint $table) => $table->id());
            Schema::create('tax_invoices', function (Blueprint $table): void {
                $table->id();
                $table->string('customer_name');
            });
            DB::table('users')->insert(['id' => 1]);
            DB::table('tax_invoices')->insert(['id' => 1, 'customer_name' => 'Existing legacy projection']);
            $before = DB::table('tax_invoices')->get()->toJson();
            $migration = require database_path('migrations/2026_12_21_150000_create_tax_invoice_customer_revisions.php');
            $migration->up();
            $this->assertSame(0, DB::table('tax_invoice_customer_revisions')->count());
            $this->assertSame($before, DB::table('tax_invoices')->get()->toJson());
            // Old readers/writers still see the same existing invoice columns.
            DB::table('tax_invoices')->where('id', 1)->update(['customer_name' => 'Compatible old writer']);
            $migration->down(); // Only this empty synthetic history table.
            $this->assertFalse(Schema::hasTable('tax_invoice_customer_revisions'));
            $migration->up();
            $this->assertSame('Compatible old writer', DB::table('tax_invoices')->value('customer_name'));
            $this->assertSame(0, DB::table('tax_invoice_customer_revisions')->count());
        } finally {
            DB::disconnect('r01_empty_sqlite');
            DB::setDefaultConnection($original);
            Schema::clearResolvedInstance('db.schema');
        }
    }
}
