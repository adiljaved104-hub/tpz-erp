<?php

namespace Tests\Feature\Issues;

use App\Enums\EmployeeRole;
use App\Filament\Pages\IssueCenter;
use App\Http\Controllers\IssueReportController;
use App\Models\Employee;
use App\Models\IssueHealthCheck;
use App\Models\IssueReport;
use App\Models\OrderFulfillmentItem;
use App\Models\User;
use App\Services\Backups\BackupHealthService;
use App\Services\Issues\BackupHealthObservation;
use App\Services\Issues\IssueDiagnosticEvidence;
use App\Services\Issues\IssueMonitoringSettings;
use App\Services\Issues\WorkflowAssurance;
use App\Services\Issues\WorkflowSalesStockCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WorkflowOperationalAcceptanceTest extends IssueTestCase
{
    private string $manifest;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_18_180000_add_automatic_issue_detection.php'))->up();
        (require database_path('migrations/2026_12_18_190000_extend_issue_monitoring_and_assurance.php'))->up();
        Http::preventStrayRequests();
        $definitions = [
            'products' => ['name', 'sku'], 'orders' => ['reference', 'web_sales_channel'],
            'order_items' => ['order_id', 'product_id'], 'order_fulfillments' => ['order_id'],
            'order_fulfillment_items' => ['order_fulfillment_id', 'order_item_id', 'product_inventory_id', 'quantity'],
            'web_sales_manual_sourcing_lines' => ['order_id', 'order_item_id', 'product_id', 'quantity', 'purchase_id', 'purchase_receipt_id', 'metadata', 'status'],
            'manual_sourcing_shipment_postings' => ['sourcing_line_id', 'order_id', 'order_item_id', 'quantity', 'purchase_id', 'purchase_receipt_id', 'custody_mode'],
            'purchases' => ['status'], 'purchase_receipts' => ['purchase_id', 'movement_group', 'direct_fulfillment_order_id', 'custody_mode'],
            'purchase_receipt_items' => ['purchase_receipt_id', 'product_id', 'accepted_quantity', 'damaged_quantity', 'rejected_quantity'],
            'product_inventories' => ['product_id', 'warehouse_id', 'available_quantity', 'reserved_quantity', 'damaged_quantity', 'qc_pending_quantity', 'marketplace_non_sellable_quantity'],
            'stock_movements' => ['product_inventory_id', 'movement_group', 'movement_type', 'quantity', 'available_delta', 'reserved_delta', 'damaged_delta', 'available_after', 'reserved_after', 'damaged_after', 'source_type', 'source_id'],
        ];
        foreach ($definitions as $table => $fields) {
            Schema::create($table, function (Blueprint $b) use ($fields): void {
                $b->id();
                foreach ($fields as $field) {
                    if (str_ends_with($field, '_id') || str_ends_with($field, 'quantity') || str_ends_with($field, '_delta') || str_ends_with($field, '_after')) {
                        $b->integer($field)->default(0);
                    } else {
                        $b->text($field)->nullable();
                    }
                }
                $b->timestamps();
            });
        }
        $this->manifest = tempnam(sys_get_temp_dir(), 'tpz-backup-');
        file_put_contents($this->manifest, json_encode(['files' => [['kind' => 'database'], ['kind' => 'storage']]]));
    }

    protected function tearDown(): void
    {
        if (isset($this->manifest)) {
            unlink($this->manifest);
        }
        parent::tearDown();
    }

    private function actor(EmployeeRole $role): User
    {
        $u = User::create(['name' => $role->value, 'email' => uniqid().'@example.test', 'password' => 'testing-only']);
        Employee::create(['user_id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $role, 'status' => true]);

        return $u->load('employee');
    }

    private function enable(int $batch = 100): void
    {
        $s = app(IssueMonitoringSettings::class);
        $s->update($this->actor(EmployeeRole::Owner), array_replace($s->current(), ['enabled' => true, 'workflow_enabled' => true, 'batch_size' => $batch]));
    }

    private function directFixture(): OrderFulfillmentItem
    {
        DB::table('products')->insert(['id' => 1, 'name' => 'Controlled test product', 'sku' => 'TEST-ONLY']);
        DB::table('orders')->insert(['id' => 101, 'reference' => 'SO-UAT', 'web_sales_channel' => 'test']);
        DB::table('order_items')->insert(['id' => 103, 'order_id' => 101, 'product_id' => 1]);
        DB::table('order_fulfillments')->insert(['id' => 76, 'order_id' => 101]);
        DB::table('order_fulfillment_items')->insert(['id' => 78, 'order_fulfillment_id' => 76, 'order_item_id' => 103, 'product_inventory_id' => 1, 'quantity' => 1]);
        DB::table('web_sales_manual_sourcing_lines')->insert(['id' => 1, 'order_id' => 101, 'order_item_id' => 103, 'product_id' => 1, 'quantity' => 1, 'purchase_id' => 29, 'purchase_receipt_id' => 28, 'metadata' => json_encode(['direct_fulfillment' => true]), 'status' => 'fulfilled']);
        DB::table('manual_sourcing_shipment_postings')->insert(['id' => 1, 'sourcing_line_id' => 1, 'order_id' => 101, 'order_item_id' => 103, 'quantity' => 1, 'purchase_id' => 29, 'purchase_receipt_id' => 28, 'custody_mode' => 'direct_to_customer']);
        DB::table('purchases')->insert(['id' => 29, 'status' => 'fully_received']);
        DB::table('purchase_receipts')->insert(['id' => 28, 'purchase_id' => 29, 'movement_group' => 'test-group', 'direct_fulfillment_order_id' => 101, 'custody_mode' => 'direct_to_customer']);
        DB::table('purchase_receipt_items')->insert(['id' => 64, 'purchase_receipt_id' => 28, 'product_id' => 1, 'accepted_quantity' => 1]);
        DB::table('stock_movements')->insert([
            ['id' => 360, 'product_inventory_id' => 1, 'movement_group' => 'test-group', 'movement_type' => 'purchase_receipt', 'quantity' => 1, 'source_type' => 'purchase_receipt_item', 'source_id' => 64],
            ['id' => 361, 'product_inventory_id' => 1, 'movement_group' => 'test-group', 'movement_type' => 'order_fulfillment', 'quantity' => 1, 'source_type' => 'order', 'source_id' => 101],
        ]);

        return OrderFulfillmentItem::findOrFail(78);
    }

    public function test_direct_customer_posting_with_complete_provenance_does_not_require_warehouse_deduction(): void
    {
        $row = $this->directFixture();
        $before = DB::table('stock_movements')->get()->toJson();
        self::assertFalse(app(WorkflowSalesStockCheck::class)->invalid($row));
        self::assertSame($before, DB::table('stock_movements')->get()->toJson());
        Http::assertNothingSent();
    }

    public function test_direct_flag_cannot_hide_missing_posting_or_invalid_ledger(): void
    {
        $row = $this->directFixture();
        DB::table('stock_movements')->where('id', 361)->update(['available_delta' => -1]);
        self::assertTrue(app(WorkflowSalesStockCheck::class)->invalid($row));
        DB::table('stock_movements')->where('id', 361)->update(['available_delta' => 0]);
        DB::table('manual_sourcing_shipment_postings')->where('id', 1)->update(['custody_mode' => 'warehouse']);
        self::assertTrue(app(WorkflowSalesStockCheck::class)->invalid($row->fresh()));
        Http::assertNothingSent();
    }

    public function test_warehouse_path_still_requires_exact_linked_quantity(): void
    {
        $row = $this->directFixture();
        DB::table('web_sales_manual_sourcing_lines')->where('id', 1)->update(['metadata' => '{}']);
        self::assertTrue(app(WorkflowSalesStockCheck::class)->invalid($row->fresh()));
        DB::table('stock_movements')->insert(['id' => 362, 'product_inventory_id' => 1, 'movement_type' => 'order_fulfillment', 'quantity' => 1, 'available_delta' => -1, 'source_type' => 'order_fulfillment_item', 'source_id' => 78]);
        self::assertFalse(app(WorkflowSalesStockCheck::class)->invalid($row->fresh()));
    }

    public function test_empty_and_partial_batches_retain_warning_without_touching_inventory(): void
    {
        $this->enable(10);
        foreach (range(1, 11) as $id) {
            DB::table('product_inventories')->insert(['id' => $id, 'product_id' => $id, 'warehouse_id' => 1]);
        }
        DB::table('stock_movements')->insert(['id' => 1, 'product_inventory_id' => 1, 'movement_type' => 'transfer_dispatch', 'reserved_after' => 1]);
        $before = DB::table('product_inventories')->get()->toJson();
        foreach (range(1, 3) as $cycle) {
            app(WorkflowAssurance::class)->run();
            self::assertSame('warning', IssueHealthCheck::where('check_key', 'workflow.inventory')->latest('id')->value('status'));
            $this->travel(6)->minutes();
        }
        self::assertSame($before, DB::table('product_inventories')->get()->toJson());
        Http::assertNothingSent();
    }

    public function test_complete_clean_recheck_can_clear_monitor_warning_but_empty_batch_does_not_resurrect_it(): void
    {
        $this->enable();
        DB::table('product_inventories')->insert(['id' => 1, 'product_id' => 1, 'warehouse_id' => 1]);
        IssueHealthCheck::create(['check_key' => 'workflow.inventory', 'status' => 'warning', 'summary' => 'Prior finding', 'checked_at' => now()->subHour()]);
        app(WorkflowAssurance::class)->run();
        self::assertSame('healthy', IssueHealthCheck::where('check_key', 'workflow.inventory')->latest('id')->value('status'));
        $this->travel(6)->minutes();
        app(WorkflowAssurance::class)->run();
        self::assertSame('unknown', IssueHealthCheck::where('check_key', 'workflow.inventory')->latest('id')->value('status'));
    }

    public function test_failed_batch_retains_previous_warning_and_does_not_advance_its_cursor(): void
    {
        $this->enable();
        $this->directFixture();
        IssueHealthCheck::create(['check_key' => 'workflow.sales_stock', 'status' => 'warning', 'summary' => 'Prior finding', 'checked_at' => now()->subHour()]);
        $this->mock(WorkflowSalesStockCheck::class)->shouldReceive('invalid')->andThrow(new \RuntimeException('Untrusted secret must not appear'));
        app(WorkflowAssurance::class)->run();
        $check = IssueHealthCheck::where('check_key', 'workflow.sales_stock')->latest('id')->first();
        self::assertSame('warning', $check->status);
        self::assertStringNotContainsString('Untrusted secret', $check->summary);
        self::assertFalse(DB::table('issue_workflow_cursors')->where('check_key', 'sales_stock')->exists());
    }

    private function backupService(): void
    {
        $this->mock(BackupHealthService::class)->shouldReceive('status')->once()->andReturn(['enabled' => true, 'checksums_valid' => true, 'access_warning' => false, 'latest_at' => CarbonImmutable::now(), 'manifest_path' => $this->manifest, 'database_enabled' => true, 'storage_enabled' => true]);
    }

    public function test_backup_observations_survive_restricted_cache_serialization_without_rehashing(): void
    {
        $this->backupService();
        $service = app(BackupHealthObservation::class);
        self::assertSame('healthy', $service->check()[0]);
        $sample = unserialize(serialize(Cache::get('issues:backup-health:v2')), ['allowed_classes' => false]);
        array_walk_recursive($sample, fn ($v) => self::assertFalse(is_object($v)));
        Cache::put('issues:backup-health:v2', $sample, 3600);
        self::assertSame('healthy', $service->check()[0]);
        Http::assertNothingSent();
    }

    public function test_database_only_backup_cannot_claim_required_private_storage_coverage(): void
    {
        file_put_contents($this->manifest, json_encode(['files' => [['kind' => 'database']]]));
        $this->backupService();
        self::assertSame('critical', app(BackupHealthObservation::class)->check()[0]);
    }

    public function test_diagnostic_evidence_and_operation_search_are_owner_scoped(): void
    {
        $owner = $this->actor(EmployeeRole::Owner);
        $staff = $this->actor(EmployeeRole::Staff);
        DB::table('products')->insert(['id' => 1, 'name' => 'Test product', 'sku' => 'TEST-ONLY']);
        DB::table('product_inventories')->insert(['id' => 22, 'product_id' => 1, 'warehouse_id' => 1]);
        $report = IssueReport::create(['reference' => (string) Str::uuid(), 'source' => 'automatic', 'reporter_user_id' => null, 'category' => 'inventory', 'description' => 'Controlled inventory finding.', 'status' => 'open', 'priority' => 'high', 'page' => 'workflow.inventory.22']);
        $this->actingAs($owner);
        $evidence = app(IssueDiagnosticEvidence::class)->forReport($owner, $report);
        self::assertStringContainsString('#22', $evidence['fields']['Affected inventory']);
        self::assertNotEmpty($evidence['links']);
        Livewire::withQueryParams(['section' => 'issues', 'source' => 'automatic', 'search' => 'workflow.inventory.22'])->test(IssueCenter::class)->assertSee($report->display_reference);
        try {
            app(IssueDiagnosticEvidence::class)->forReport($staff, $report);
            self::fail('Employee read Owner diagnostics.');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        Http::assertNothingSent();
    }

    public function test_private_evidence_response_is_explicitly_private_and_not_cacheable(): void
    {
        $owner = $this->actor(EmployeeRole::Owner);
        $report = IssueReport::create(['reference' => (string) Str::uuid(), 'reporter_user_id' => $owner->id, 'category' => 'system', 'description' => 'Controlled private evidence.', 'status' => 'open', 'priority' => 'normal']);
        Storage::fake('local');
        Storage::disk('local')->put('issue-screenshots/test.png', 'test');
        $attachment = $report->attachments()->create(['uploaded_by_user_id' => $owner->id, 'path' => 'issue-screenshots/test.png', 'mime_type' => 'image/png', 'size_bytes' => 4, 'created_at' => now()]);
        $request = Request::create('/admin/issues/attachments/'.$attachment->id);
        $request->setUserResolver(fn () => $owner);
        $response = app(IssueReportController::class)->attachment($request, $attachment);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }
}
