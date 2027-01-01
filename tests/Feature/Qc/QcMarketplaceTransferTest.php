<?php

namespace Tests\Feature\Qc;

use App\Actions\Orders\FulfillOrder;
use App\Actions\Orders\SaveAndReserveOrder;
use App\Actions\Orders\SaveAsShippedOrder;
use App\Actions\StockTransfers\CancelStockTransfer;
use App\Actions\StockTransfers\CreateStockTransfer;
use App\Actions\StockTransfers\DispatchStockTransfer;
use App\Actions\StockTransfers\ReceiveStockTransfer;
use App\Actions\StockTransfers\ReturnStockTransferToSource;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\StockTransfers\CreateStockTransferData;
use App\DTOs\StockTransfers\StockTransferItemData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryPermission;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Enums\ProductCondition;
use App\Enums\QcInspectionStatus;
use App\Enums\QcPermission;
use App\Enums\StockMovementType;
use App\Enums\StockTransferPermission;
use App\Enums\StockTransferStatus;
use App\Exceptions\InsufficientInventoryException;
use App\Exceptions\InvalidStockTransferTransitionException;
use App\Exceptions\InventoryInvariantException;
use App\Filament\Pages\InventoryWorkspace;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Schemas\OrderForm;
use App\Filament\Resources\QcInspections\Widgets\QcProgress;
use App\Filament\Resources\StockTransfers\Pages\ViewStockTransfer;
use App\Livewire\Workspaces\Records\EmbeddedViewStockTransfer;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\QcCertificate;
use App\Models\QcDeviceClaim;
use App\Models\QcInspection;
use App\Models\QcStockTransferAssignment;
use App\Models\QcStockTransferException;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Authorization\QcAuthorization;
use App\Services\Authorization\StockTransferAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Qc\QcAvailableCertificateService;
use App\Services\Qc\QcDocumentService;
use App\Services\Qc\QcEvidenceService;
use App\Services\Qc\QcExceptionSettingsService;
use App\Services\Qc\QcInspectionReadService;
use App\Services\Qc\QcInspectionService;
use App\Services\Qc\QcOrderAssignmentService;
use App\Services\Qc\QcOrderDemandService;
use App\Services\Qc\QcStockTransferAssignmentService;
use App\Services\Qc\QcStockTransferReadinessService;
use App\Services\Qc\QcTransferDemandService;
use App\Services\Qc\RenewedQcDispatchService;
use App\Services\Qc\RenewedQcRequirement;
use App\Services\StockTransfers\StockTransferAdvancedService;
use App\Services\StockTransfers\StockTransferReservationService;
use App\Services\StockTransfers\StockTransferService;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class QcMarketplaceTransferTest extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    private User $owner;

    private Product $product;

    private Warehouse $source;

    private Warehouse $marketplace;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $foundation = $this->responsibilityFoundation(30);
        $this->owner = $foundation['owner'];
        $this->product = $foundation['product']->forceFill(['condition' => ProductCondition::Renewed]);
        $this->product->save();
        $this->source = $foundation['inventory']->warehouse;
        $this->marketplace = Warehouse::factory()->create([
            'name' => 'Amazon FBA UAE',
            'code' => 'AMZ-FBA',
            'location_type' => InventoryLocationType::MarketplaceFulfilment,
            'marketplace_platform_id' => $foundation['platform']->id,
            'status' => true,
        ]);
    }

    public function test_only_renewed_marketplace_fulfilment_lines_are_gated_and_failed_gate_posts_no_inventory(): void
    {
        $transfer = $this->transfer($this->product, 2);
        $before = $this->source->inventories()->first()->available_quantity;
        $statusEventsBefore = $transfer->statusEvents()->count();
        $readiness = app(QcStockTransferReadinessService::class)->forTransfer($transfer);
        $this->assertSame(2, $readiness['required']);
        $this->assertSame('pending_qc', $readiness['status']);
        try {
            app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $this->owner);
            $this->fail('Renewed FBA transfer must require all QC units.');
        } catch (InvalidStockTransferTransitionException $exception) {
            $this->assertStringContainsString('0 physically inspected units and 0 QC-exempt units / 2 required', $exception->getMessage());
        }

        $this->assertSame($before, $this->source->inventories()->first()->fresh()->available_quantity);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(StockTransferStatus::Draft, $transfer->fresh()->status);
        $this->assertSame(0, (int) $transfer->items()->sole()->dispatched_quantity);
        $this->assertSame($statusEventsBefore, $transfer->statusEvents()->count());

        $ordinaryDestination = Warehouse::factory()->create(['location_type' => InventoryLocationType::CompanyWarehouse, 'status' => true]);
        $normalTransfer = $this->transfer($this->product, 1, $ordinaryDestination);
        app(DispatchStockTransfer::class)->handle($normalTransfer, (string) Str::uuid(), $this->owner);

        $notRenewed = Product::factory()->create(['condition' => ProductCondition::OpenBox]);
        ProductInventory::factory()->create(['product_id' => $notRenewed->id, 'warehouse_id' => $this->source->id, 'available_quantity' => 2, 'reserved_quantity' => 0, 'average_cost' => '125.0000']);
        $notRenewedTransfer = $this->transfer($notRenewed, 1);
        $this->assertSame('not_required', app(QcStockTransferReadinessService::class)->forTransfer($notRenewedTransfer)['status']);
        app(DispatchStockTransfer::class)->handle($notRenewedTransfer, (string) Str::uuid(), $this->owner);
        $this->assertSame(StockTransferStatus::Dispatched, $notRenewedTransfer->fresh()->status);
    }

    public function test_qr_assignment_is_idempotent_readiness_is_exact_and_existing_transfer_engine_moves_stock(): void
    {
        $transfer = $this->transfer($this->product, 1);
        $certificate = $this->certify('FBA-QC-001');
        $code = app(QcDocumentService::class)->url($certificate);
        $service = app(QcStockTransferAssignmentService::class);
        $assignment = $service->assignScan($transfer, $code, $this->owner);
        $retry = $service->assignScan($transfer, $code, $this->owner);

        $this->assertSame($assignment->id, $retry->id);
        $this->assertDatabaseCount('qc_stock_transfer_assignments', 1);
        $this->assertDatabaseCount('qc_device_claims', 1);
        $this->assertSame(['status' => 'ready', 'required' => 1, 'assigned' => 1, 'valid' => 1, 'remaining' => 0], array_intersect_key(app(QcStockTransferReadinessService::class)->forTransfer($transfer), array_flip(['status', 'required', 'assigned', 'valid', 'remaining'])));
        $this->assertSame(StockTransferStatus::Draft, $transfer->fresh()->status);
        $this->assertDatabaseCount('stock_movements', 0);

        $dispatched = app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $this->owner);
        $this->assertSame(StockTransferStatus::Dispatched, $dispatched->status);
        $this->assertSame(StockMovementType::TransferDispatch, StockMovement::query()->sole()->movement_type);
        $this->assertSame($assignment->id, $dispatched->qcAssignments()->active()->sole()->id);

        $received = app(ReceiveStockTransfer::class)->handle($dispatched, (string) Str::uuid(), $this->owner);
        $this->assertSame(StockTransferStatus::Received, $received->status);
        $this->assertSame(StockMovementType::TransferReceipt, StockMovement::query()->latest('id')->value('movement_type'));
        $this->assertNotNull(QcDeviceClaim::query()->active()->where('active_device_id', $certificate->device_id)->first());
        $this->assertSame($certificate->snapshot['serial'], $received->qcAssignments()->sole()->certificate->snapshot['serial']);
    }

    public function test_scan_never_dispatches_and_optional_physical_serial_must_match(): void
    {
        $transfer = $this->transfer($this->product, 1);
        $certificate = $this->certify('PHYSICAL-001');

        $this->reject(fn () => app(QcStockTransferAssignmentService::class)->assignScan($transfer, app(QcDocumentService::class)->url($certificate), $this->owner, 'DIFFERENT-SERIAL'), 'physical_serial');
        $this->assertDatabaseCount('qc_stock_transfer_assignments', 0);
        $assignment = app(QcStockTransferAssignmentService::class)->assignScan($transfer, app(QcDocumentService::class)->url($certificate), $this->owner, 'physical-001');
        $this->assertSame($certificate->device_id, $assignment->qc_device_id);
        $this->assertSame(StockTransferStatus::Draft, $transfer->fresh()->status);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_product_source_certificate_version_and_active_reinspection_are_validated(): void
    {
        $transfer = $this->transfer($this->product, 2);
        $wrongProduct = Product::factory()->create(['condition' => ProductCondition::Renewed]);
        $wrongProductCertificate = $this->certify('WRONG-PRODUCT', ['product_id' => $wrongProduct->id]);
        $this->reject(fn () => $this->assign($transfer, $wrongProductCertificate), 'code');

        $wrongLocation = Warehouse::factory()->create(['status' => true]);
        $wrongWarehouseCertificate = $this->certify('WRONG-WAREHOUSE', ['warehouse_id' => $wrongLocation->id]);
        $this->reject(fn () => $this->assign($transfer, $wrongWarehouseCertificate), 'code');

        $stale = $this->certify('STALE-CERT');
        $reinspection = app(QcInspectionService::class)->reopen($stale->inspection, 'Recheck before FBA transfer', $this->owner);
        $this->reject(fn () => $this->assign($transfer, $stale), 'certificate_id');
        $current = $this->finish($reinspection);
        $this->reject(fn () => $this->assign($transfer, $stale), 'certificate_id');
        $this->assertSame(0, $transfer->qcAssignments()->count());
        $this->assertSame(2, $current->version);
    }

    public function test_global_claim_prevents_transfer_duplicates_and_cross_workflow_order_assignment(): void
    {
        $transfer = $this->transfer($this->product, 1);
        $certificate = $this->certify('GLOBAL-CLAIM-001');
        $assignment = $this->assign($transfer, $certificate);
        $this->assertDatabaseHas('qc_device_claims', ['qc_device_id' => $certificate->device_id, 'active_device_id' => $certificate->device_id, 'qc_stock_transfer_assignment_id' => $assignment->id]);

        $secondTransfer = $this->transfer($this->product, 1);
        $this->reject(fn () => $this->assign($secondTransfer, $certificate), 'code');
        $orderItem = $this->orderItem();
        $this->reject(fn () => app(QcOrderAssignmentService::class)->assign($orderItem, $certificate->id, $this->owner), 'certificate_id');
        $this->assertDatabaseCount('qc_stock_transfer_assignments', 1);
        $this->assertDatabaseCount('qc_order_assignments', 0);
    }

    public function test_order_claim_prevents_marketplace_transfer_assignment_and_global_unique_index_is_database_enforced(): void
    {
        $certificate = $this->certify('ORDER-CLAIM-001');
        $orderItem = $this->orderItem();
        $orderAssignment = app(QcOrderAssignmentService::class)->assign($orderItem, $certificate->id, $this->owner);
        $transfer = $this->transfer($this->product, 1);
        $this->reject(fn () => $this->assign($transfer, $certificate), 'code');

        $this->assertDatabaseHas('qc_device_claims', ['qc_device_id' => $certificate->device_id, 'active_device_id' => $certificate->device_id, 'qc_order_assignment_id' => $orderAssignment->id]);
        $this->expectException(QueryException::class);
        DB::table('qc_device_claims')->insert([
            'qc_device_id' => $certificate->device_id,
            'active_device_id' => $certificate->device_id,
            'qc_order_assignment_id' => null,
            'qc_stock_transfer_assignment_id' => null,
            'claimed_by_user_id' => $this->owner->id,
            'claimed_at' => now(),
        ]);
    }

    public function test_order_and_transfer_assignment_race_cannot_claim_the_same_device(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This process-isolation race harness runs in the dedicated SQLite schema cohort.');
        }

        $certificate = $this->certify('CROSS-WORKFLOW-RACE-001');
        $orderItem = $this->orderItem();
        $transfer = $this->transfer($this->product, 1);
        $path = sys_get_temp_dir().'/tpz-qc-assignment-race-'.str()->uuid().'.sqlite';
        touch($path);
        $workers = [];
        $copy = null;

        try {
            $copy = new \PDO('sqlite:'.$path);
            $copy->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $copy->exec('PRAGMA foreign_keys=OFF');
            foreach (DB::select("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'") as $table) {
                $copy->exec($table->sql);
                foreach (DB::table($table->name)->get() as $record) {
                    $fields = array_keys((array) $record);
                    $statement = $copy->prepare('INSERT INTO "'.$table->name.'" ("'.implode('","', $fields).'") VALUES ('.implode(',', array_fill(0, count($fields), '?')).')');
                    $statement->execute(array_values((array) $record));
                }
            }
            foreach (DB::select("SELECT sql FROM sqlite_master WHERE type='index' AND sql IS NOT NULL") as $index) {
                $copy->exec($index->sql);
            }
            $copy->exec('PRAGMA journal_mode=WAL');
            $copy = null;

            $workers[] = new Process([PHP_BINARY, base_path('tests/Support/QcOrderAssignmentWorker.php'), $path, (string) $orderItem->id, (string) $certificate->id, (string) $this->owner->id, '0'], base_path(), timeout: 45);
            $workers[] = new Process([PHP_BINARY, base_path('tests/Support/QcStockTransferAssignmentWorker.php'), $path, (string) $transfer->id, (string) $certificate->id, (string) $this->owner->id, '1'], base_path(), timeout: 45);
            foreach ($workers as $worker) {
                $worker->start();
            }

            $deadline = microtime(true) + 20;
            while ((! is_file($path.'.ready.0') || ! is_file($path.'.ready.1')) && microtime(true) < $deadline) {
                foreach ($workers as $slot => $worker) {
                    if (! is_file($path.'.ready.'.$slot) && ! $worker->isRunning()) {
                        break 2;
                    }
                }
                usleep(10000);
            }
            foreach ($workers as $slot => $worker) {
                $this->assertFileExists($path.'.ready.'.$slot, 'Worker '.$slot.' exited '.$worker->getExitCode().' before readiness; diagnostics: '.$worker->getErrorOutput());
            }
            touch($path.'.go');

            $outcomes = [];
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
                $outcomes[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR)['outcome'];
            }
            sort($outcomes);
            $this->assertSame(['assigned', 'rejected'], $outcomes);

            $copy = new \PDO('sqlite:'.$path);
            $this->assertSame(1, (int) $copy->query('SELECT COUNT(*) FROM qc_device_claims WHERE active_device_id IS NOT NULL AND released_at IS NULL')->fetchColumn());
            $activeOrderAssignments = (int) $copy->query('SELECT COUNT(*) FROM qc_order_assignments WHERE released_at IS NULL AND active_device_id IS NOT NULL')->fetchColumn();
            $activeTransferAssignments = (int) $copy->query('SELECT COUNT(*) FROM qc_stock_transfer_assignments WHERE released_at IS NULL AND active_device_id IS NOT NULL')->fetchColumn();
            $this->assertSame(1, $activeOrderAssignments + $activeTransferAssignments);
            $claim = $copy->query('SELECT qc_order_assignment_id, qc_stock_transfer_assignment_id FROM qc_device_claims WHERE active_device_id IS NOT NULL')->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame($activeOrderAssignments === 1 ? 1 : 0, (int) ($claim['qc_order_assignment_id'] !== null));
            $this->assertSame($activeTransferAssignments === 1 ? 1 : 0, (int) ($claim['qc_stock_transfer_assignment_id'] !== null));
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            $statement = null;
            $copy = null;
            foreach ([$path, $path.'-wal', $path.'-shm', $path.'-journal', $path.'.go', $path.'.ready.0', $path.'.ready.1'] as $temporary) {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        }
    }

    public function test_claim_migration_preflights_legacy_order_claims_before_ddl_and_backfills_them(): void
    {
        $certificate = $this->certify('BACKFILL-ORDER-CLAIM');
        $assignment = app(QcOrderAssignmentService::class)->assign($this->orderItem(), $certificate->id, $this->owner);

        Schema::dropIfExists('qc_device_claims');
        Schema::dropIfExists('qc_stock_transfer_assignments');

        $conflictingCertificate = $this->certify('BACKFILL-CONFLICT-UNIT');
        DB::table('qc_order_assignments')->where('id', $assignment->id)->update([
            'active_device_id' => $conflictingCertificate->device_id,
        ]);

        $migration = require database_path('migrations/2026_10_11_090000_create_qc_stock_transfer_assignments_and_device_claims.php');
        try {
            $migration->up();
            $this->fail('Unsafe legacy active Order claims must stop migration before DDL.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Active QC Order assignments cannot be safely represented in the global device claim ledger.', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasTable('qc_device_claims'));
        $this->assertFalse(Schema::hasTable('qc_stock_transfer_assignments'));

        DB::table('qc_order_assignments')->where('id', $assignment->id)->update([
            'active_device_id' => $assignment->qc_device_id,
        ]);
        $migration->up();

        $this->assertDatabaseHas('qc_device_claims', [
            'qc_device_id' => $assignment->qc_device_id,
            'active_device_id' => $assignment->qc_device_id,
            'qc_order_assignment_id' => $assignment->id,
        ]);
    }

    public function test_assignment_quantity_cap_and_auto_or_manual_line_matching(): void
    {
        $secondProduct = Product::factory()->create(['condition' => ProductCondition::Renewed]);
        ProductInventory::factory()->create(['product_id' => $secondProduct->id, 'warehouse_id' => $this->source->id, 'available_quantity' => 2, 'reserved_quantity' => 0]);
        $transfer = $this->transfer($this->product, 1, $this->marketplace, [$this->product, $secondProduct]);
        $first = $this->certify('MATCH-SECOND', ['product_id' => $secondProduct->id]);
        $lines = $transfer->items()->orderBy('id')->get();
        $assignment = app(QcStockTransferAssignmentService::class)->assignScan($transfer, app(QcDocumentService::class)->url($first), $this->owner);
        $this->assertSame($lines[1]->id, $assignment->stock_transfer_item_id);

        $second = $this->certify('MATCH-FIRST');
        $chosen = app(QcStockTransferAssignmentService::class)->assignScan($transfer, app(QcDocumentService::class)->url($second), $this->owner, stockTransferItemId: $lines[0]->id);
        $this->assertSame($lines[0]->id, $chosen->stock_transfer_item_id);
        $overflow = $this->certify('MATCH-OVERFLOW');
        $this->reject(fn () => $this->assign($transfer, $overflow, $lines[0]->id), 'stock_transfer_item_id');
        $this->assertSame(2, $transfer->qcAssignments()->active()->count());
    }

    public function test_draft_release_and_cancel_release_claims_but_preserve_assignment_history(): void
    {
        $certificate = $this->certify('RELEASE-001');
        $transfer = $this->transfer($this->product, 1);
        $assignment = $this->assign($transfer, $certificate);
        $released = app(QcStockTransferAssignmentService::class)->release($transfer, $assignment, 'Wrong physical unit', $this->owner);
        $this->assertNotNull($released->released_at);
        $this->assertNull($released->active_device_id);
        $this->assertNotNull(QcDeviceClaim::query()->where('qc_stock_transfer_assignment_id', $assignment->id)->whereNotNull('released_at')->first());
        $this->assertDatabaseCount('qc_stock_transfer_assignments', 1);
        $this->assertDatabaseCount('stock_movements', 0);

        $replacement = $this->transfer($this->product, 1);
        $this->assign($replacement, $certificate);
        $cancelled = $this->transfer($this->product, 1);
        $cancelAssignment = $this->assign($cancelled, $this->certify('CANCEL-CLAIM'));
        app(CancelStockTransfer::class)->handle($cancelled, 'Draft no longer needed', (string) Str::uuid(), $this->owner);
        $this->assertNotNull($cancelAssignment->fresh()->released_at);
        $this->assertSame(StockTransferStatus::Cancelled, $cancelled->fresh()->status);
        $this->assertSame(0, $cancelled->fresh()->qcAssignments()->active()->count());
    }

    public function test_received_units_keep_global_claim_until_authoritative_return_to_source(): void
    {
        $certificate = $this->certify('RECEIVED-CLAIM-001');
        $transfer = $this->transfer($this->product, 1);
        $this->assign($transfer, $certificate);
        $dispatched = app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $this->owner);
        $received = app(ReceiveStockTransfer::class)->handle($dispatched, (string) Str::uuid(), $this->owner);
        $this->assertNotNull(QcDeviceClaim::query()->active()->where('active_device_id', $certificate->device_id)->first());
        $this->assertNull($received->qcAssignments()->sole()->released_at);

        $returnCertificate = $this->certify('RETURN-CLAIM-002');
        $returnTransfer = $this->transfer($this->product, 1);
        $returnAssignment = $this->assign($returnTransfer, $returnCertificate);
        $inTransit = app(DispatchStockTransfer::class)->handle($returnTransfer, (string) Str::uuid(), $this->owner);
        $returned = app(ReturnStockTransferToSource::class)->handle($inTransit, 'Marketplace shipment returned to source', (string) Str::uuid(), $this->owner);
        $this->assertSame(StockTransferStatus::Returned, $returned->status);
        $this->assertNotNull($returnAssignment->fresh()->released_at);
        $this->assertNull(QcDeviceClaim::query()->active()->where('active_device_id', $returnCertificate->device_id)->first());
        $next = $this->transfer($this->product, 1);
        $this->assign($next, $returnCertificate);
    }

    public function test_dispatched_assignment_cannot_be_released_and_return_is_the_only_claim_release_path(): void
    {
        $certificate = $this->certify('NO-ADHOC-RELEASE');
        $transfer = $this->transfer($this->product, 1);
        $assignment = $this->assign($transfer, $certificate);
        app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $this->owner);
        $this->reject(fn () => app(QcStockTransferAssignmentService::class)->release($transfer, $assignment, 'Wrong', $this->owner), 'assignment_id');
        $this->assertNull($assignment->fresh()->released_at);
        $this->assertNotNull(QcDeviceClaim::query()->active()->where('active_device_id', $certificate->device_id)->first());
    }

    public function test_mobile_qc_transfer_api_lists_readiness_and_verified_scan_does_not_dispatch(): void
    {
        $transfer = $this->transfer($this->product, 1);
        $certificate = $this->certify('API-QC-001');
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/mobile/v1/workspace/qc/transfers?page=1&per_page=10')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.reference', $transfer->reference)
            ->assertJsonPath('data.0.readiness.status', 'pending_qc');
        $this->getJson("/api/mobile/v1/workspace/qc/transfers/{$transfer->id}")
            ->assertOk()->assertJsonPath('data.readiness.status', 'pending_qc');
        $this->postJson("/api/mobile/v1/workspace/qc/transfers/{$transfer->id}/verified-scan", [
            'code' => app(QcDocumentService::class)->url($certificate),
            'physical_serial' => $certificate->snapshot['serial'],
        ])->assertCreated()->assertJsonPath('data.verification_mode', 'qc_label_and_serial')
            ->assertJsonPath('data.readiness.status', 'ready');
        $this->assertSame(StockTransferStatus::Draft, $transfer->fresh()->status);
        $this->assertDatabaseCount('stock_movements', 0);
        $show = $this->getJson("/api/mobile/v1/workspace/qc/transfers/{$transfer->id}")->assertOk();
        $assignmentId = $show->json('data.assignments.0.assignment_id');
        $this->assertNotEmpty($assignmentId);
        $this->postJson("/api/mobile/v1/workspace/qc/transfers/{$transfer->id}/assignments/{$assignmentId}/release", ['reason' => 'Wrong physical unit'])
            ->assertOk()->assertJsonPath('data.assignment_state', 'released')->assertJsonPath('data.readiness.status', 'pending_qc');
        $this->assertSame(StockTransferStatus::Draft, $transfer->fresh()->status);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_mobile_standalone_qc_becomes_a_permanent_label_then_fills_a_later_five_unit_transfer(): void
    {
        $email = Str::uuid().'@techpointzone.com';
        $technician = User::factory()->create(['email' => $email]);
        Employee::factory()->for($technician)->role(EmployeeRole::Technician)->create(['email' => $email]);
        $technician->refresh();

        $this->assertFalse(app(StockTransferAuthorization::class)->allows($technician, StockTransferPermission::View));
        $this->assertFalse(app(StockTransferAuthorization::class)->allows($technician, StockTransferPermission::Dispatch));
        $this->assertTrue(app(QcAuthorization::class)->allows($technician, QcPermission::ViewOrderAssignments), 'Customer Order QC assignment access is separate from Stock Transfer permissions.');
        $this->assertTrue(app(QcAuthorization::class)->allows($technician, QcPermission::ViewMarketplaceTransferAssignments));
        $this->assertTrue(app(QcAuthorization::class)->allows($technician, QcPermission::AssignMarketplaceTransferDevice));

        $certificate = $this->completeMobileStandaloneInspection($technician, 'STANDALONE-FBA-001');
        $inspection = $certificate->inspection()->with('device')->firstOrFail();
        $this->assertNull($inspection->order_id);
        $this->assertNull($inspection->order_item_id);

        $this->assertDatabaseCount('qc_order_assignments', 0);
        $this->assertDatabaseCount('qc_stock_transfer_assignments', 0);
        $this->assertDatabaseCount('qc_device_claims', 0);
        $this->assertTrue(app(QcAvailableCertificateService::class)->currentUnclaimed()->contains('id', $certificate->id));

        $transfer = $this->transfer($this->product, 5);
        $this->assertSame('pending_qc', app(QcStockTransferReadinessService::class)->forTransfer($transfer)['status']);
        $certificates = [$certificate];
        for ($index = 2; $index <= 5; $index++) {
            $certificates[] = $this->certify('STANDALONE-FBA-00'.$index);
        }
        $labels = app(QcDocumentService::class)->labels(collect($certificates)->map(fn (QcCertificate $record) => $record->inspection_id)->all(), $this->owner);
        $this->assertCount(5, $labels);
        $this->assertStringContainsString('/verify/qc/', $labels[0]['verificationUrl']);
        Sanctum::actingAs($technician);
        $this->getJson('/api/mobile/v1/workspace/manifest')->assertOk()
            ->assertJsonPath('workspace_mode', 'qc_focused')
            ->assertJsonPath('modules.0.key', 'qc')
            ->assertJsonPath('modules.0.capabilities.marketplace_transfers', true)
            ->assertJsonPath('modules.0.capabilities.transfer_assignment', true)
            ->assertJsonPath('modules.0.capabilities.transfer_release', false);
        $this->getJson('/api/mobile/v1/workspace/qc')->assertOk()
            ->assertJsonPath('data.capabilities.marketplace_transfers', true)
            ->assertJsonPath('data.capabilities.transfer_assignment', true)
            ->assertJsonPath('data.capabilities.transfer_release', false);
        $this->getJson('/api/mobile/v1/workspace/qc/transfers')->assertOk()
            ->assertJsonPath('data.0.reference', $transfer->reference)
            ->assertJsonPath('data.0.readiness.status', 'pending_qc');
        $this->getJson('/api/mobile/v1/workspace/qc/transfers/'.$transfer->id)->assertOk()
            ->assertJsonPath('data.transfer.status', 'draft')
            ->assertJsonPath('data.readiness.required', 5);
        $this->getJson('/api/mobile/v1/workspace/stock-transfers')->assertForbidden();
        $this->postJson('/api/mobile/v1/workspace/stock-transfers', [])->assertForbidden();
        $movementsBeforeScans = StockMovement::query()->count();
        foreach ($certificates as $index => $record) {
            $this->postJson('/api/mobile/v1/workspace/qc/transfers/'.$transfer->id.'/verified-scan', [
                'code' => $labels[$index]['verificationUrl'],
                'physical_serial' => $record->snapshot['serial'],
            ])->assertCreated()
                ->assertJsonPath('data.device.qc_id', $record->snapshot['reference'])
                ->assertJsonPath('data.device.serial', $record->snapshot['serial'])
                ->assertJsonPath('data.readiness.valid', $index + 1)
                ->assertJsonPath('data.readiness.required', 5)
                ->assertJsonPath('data.readiness.status', $index === 4 ? 'ready' : 'partially_assigned');
        }

        $sixth = $this->certify('STANDALONE-FBA-006');
        $this->postJson('/api/mobile/v1/workspace/qc/transfers/'.$transfer->id.'/verified-scan', [
            'code' => app(QcDocumentService::class)->url($sixth),
        ])->assertUnprocessable();
        $this->assertSame(5, $transfer->qcAssignments()->active()->count());
        $this->assertSame(StockTransferStatus::Draft, $transfer->fresh()->status);
        $this->assertSame($movementsBeforeScans, StockMovement::query()->count());
        $this->assertDatabaseCount('qc_order_assignments', 0);
        $this->postJson('/api/mobile/v1/workspace/stock-transfers/'.$transfer->id.'/dispatch', [
            'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
        $assignmentId = $transfer->qcAssignments()->active()->value('id');
        $this->postJson('/api/mobile/v1/workspace/qc/transfers/'.$transfer->id.'/assignments/'.$assignmentId.'/release', [
            'reason' => 'Technician release must remain unavailable',
        ])->assertForbidden();
        $this->assertSame(StockTransferStatus::Draft, $transfer->fresh()->status);
        $this->assertSame($movementsBeforeScans, StockMovement::query()->count());
    }

    public function test_transfer_demand_is_separate_from_pending_qc_and_free_certificates_are_matched_once(): void
    {
        $first = $this->transfer($this->product, 1);
        $this->assertSame(0, app(QcInspectionReadService::class)->counters($this->owner)['pending']);
        $this->assertSame(['units_needed' => 1, 'transfers_affected' => 1, 'marketplace_transfers' => 1], app(QcTransferDemandService::class)->summary($this->owner));

        $inspectionCount = QcInspection::query()->count();
        $pendingTransferStats = $this->qcProgressStats($this->owner);
        $this->assertSame(0, $pendingTransferStats['Pending QC']);
        $this->assertSame(1, $pendingTransferStats['QC Needed for Transfers']);
        $this->assertSame(1, $pendingTransferStats['Marketplace Transfers']);
        $this->assertSame($inspectionCount, QcInspection::query()->count());

        $certificate = $this->certify('DEMAND-FREE-001');
        $this->assertSame(0, app(QcInspectionReadService::class)->counters($this->owner)['pending']);
        $this->assertSame(['units_needed' => 0, 'transfers_affected' => 0, 'marketplace_transfers' => 1], app(QcTransferDemandService::class)->summary($this->owner));

        $unassignedTransferStats = $this->qcProgressStats($this->owner);
        $this->assertSame(0, $unassignedTransferStats['Pending QC']);
        $this->assertSame(0, $unassignedTransferStats['QC Needed for Transfers']);
        $this->assertSame(1, $unassignedTransferStats['Marketplace Transfers']);
        $this->assertSame('pending_qc', app(QcStockTransferReadinessService::class)->forTransfer($first)['status']);
        $this->assertSame(StockTransferStatus::Draft, $first->fresh()->status);

        $second = $this->transfer($this->product, 1);
        $this->assertSame(['units_needed' => 1, 'transfers_affected' => 1, 'marketplace_transfers' => 2], app(QcTransferDemandService::class)->summary($this->owner));

        $this->assign($first, $certificate);
        $this->assertSame(['units_needed' => 1, 'transfers_affected' => 1, 'marketplace_transfers' => 1], app(QcTransferDemandService::class)->summary($this->owner));
        $this->assertSame(StockTransferStatus::Draft, $first->fresh()->status);
        $this->assertSame(StockTransferStatus::Draft, $second->fresh()->status);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_web_qc_demand_cards_do_not_expose_order_or_transfer_counts_without_capability(): void
    {
        $this->orderItem();
        $this->transfer($this->product, 1);
        $this->assertSame(1, app(QcOrderDemandService::class)->calculate($this->owner)['units_needed']);
        $this->assertSame(['units_needed' => 1, 'transfers_affected' => 1, 'marketplace_transfers' => 1], app(QcTransferDemandService::class)->summary($this->owner));

        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        app(EmployeePermissionOverrideService::class)->change(
            $staff->employee,
            QcPermission::View->value,
            EmployeePermissionEffect::Allow,
            'View QC inspections only',
            $this->owner,
        );

        $stats = $this->qcProgressStats($staff);

        $this->assertSame(0, $stats['QC Needed for Orders']);
        $this->assertSame(0, $stats['QC Needed for Transfers']);
        $this->assertSame(0, $stats['Marketplace Transfers']);
    }

    public function test_order_claimed_certificate_is_not_forecast_as_marketplace_transfer_supply(): void
    {
        $certificate = $this->certify('DEMAND-ORDER-CLAIM');
        app(QcOrderAssignmentService::class)->assign($this->orderItem(), $certificate->id, $this->owner);
        $transfer = $this->transfer($this->product, 1);

        $this->assertSame(['units_needed' => 1, 'transfers_affected' => 1, 'marketplace_transfers' => 1], app(QcTransferDemandService::class)->summary($this->owner));
        $this->assertSame(1, QcDeviceClaim::query()->active()->where('active_device_id', $certificate->device_id)->count());
    }

    public function test_qc_home_exposes_distinct_order_transfer_and_pending_inspection_counts(): void
    {
        $this->transfer($this->product, 1);
        $email = 'qc-mobile-'.$this->owner->id.'@techpointzone.com';
        $this->owner->update(['email' => $email]);
        $this->owner->employee->update(['email' => $email]);
        $this->withToken($this->owner->createToken('QC Dispatch Test')->plainTextToken);

        $response = $this->getJson('/api/mobile/v1/workspace/qc');
        $response->assertOk()
            ->assertJsonPath('data.pending', 0)
            ->assertJsonPath('data.qc_order_demand.units_needed', 0)
            ->assertJsonPath('data.qc_transfer_demand.units_needed', 1)
            ->assertJsonPath('data.qc_transfer_demand.transfers_affected', 1)
            ->assertJsonPath('data.marketplace_transfers', 1)
            ->assertJsonPath('data.capabilities.marketplace_transfers', true)
            ->assertJsonPath('data.capabilities.transfer_assignment', true)
            ->assertJsonPath('data.capabilities.transfer_release', true);
    }

    public function test_stock_transfer_qc_permission_is_narrow_and_staff_needs_explicit_action_access(): void
    {
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        $transfer = $this->transfer($this->product, 1);
        $certificate = $this->certify('PERMISSION-QC-001');
        $this->assertFalse(app(QcAuthorization::class)->allows($staff, QcPermission::AssignMarketplaceTransferDevice));
        $this->assertFalse(app(QcAuthorization::class)->allows($staff, QcPermission::ReleaseMarketplaceTransferDevice));

        $this->expectException(AuthorizationException::class);
        $this->assign($transfer, $certificate, actor: $staff);
    }

    public function test_exception_defaults_off_and_requires_current_activation_and_scoped_permissions(): void
    {
        $transfer = $this->transfer($this->product, 2);
        $service = app(QcStockTransferAssignmentService::class);
        $this->assertFalse($service->canApproveException($this->owner, $transfer));
        $this->assertApprovalDenied($transfer, $this->owner);
        $this->activateTransferExceptions();
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        $this->assertApprovalDenied($transfer, $staff);
        foreach ([QcPermission::View->value, QcPermission::ReleaseWithoutQc->value, StockTransferPermission::View->value, StockTransferPermission::Dispatch->value] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($staff->employee, $permission, EmployeePermissionEffect::Allow, 'Synthetic transfer exception permission check', $this->owner);
        }
        $staff = $staff->fresh();
        $this->assertApprovalDenied($transfer, $staff); // Explicit actions never broaden responsibility scope.
        $this->grantInventoryResponsibility($staff->employee, $this->source->inventories()->sole(), $this->owner, $this->marketplace->marketplace_platform_id);
        $this->assertTrue($service->canApproveException($staff->fresh(), $transfer));
        $approval = $this->approveTransferException($transfer, 1, actor: $staff->fresh());
        $this->assertSame($staff->id, $approval->approved_by_user_id);
        $this->travel(2)->days();
        $this->assertApprovalDenied($transfer, $this->owner);
        $this->assertSame(1, app(QcStockTransferReadinessService::class)->forTransfer($transfer)['exempt']);
        app(StockTransferAdvancedService::class)->ship($transfer, [$approval->stock_transfer_item_id => 1], (string) Str::uuid(), $this->owner);
        $this->assertDatabaseHas('activity_logs', ['event' => 'qc.stock_transfer_exception_dispatched', 'subject_type' => 'stock_transfer', 'subject_id' => $transfer->id]);
    }

    public function test_exception_is_item_quantity_scoped_idempotent_and_posts_no_stock_or_fake_qc(): void
    {
        $this->activateTransferExceptions();
        $other = Product::factory()->create(['condition' => ProductCondition::Renewed]);
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $this->source->id, 'available_quantity' => 5, 'reserved_quantity' => 0]);
        $transfer = $this->transfer($this->product, 3, products: [$this->product, $other]);
        $before = $this->source->inventories()->orderBy('id')->get()->toArray();
        $key = (string) Str::uuid();
        $approval = $this->approveTransferException($transfer, 2, key: $key);
        $this->assertSame($approval->id, $this->approveTransferException($transfer, 2, key: $key)->id);
        $this->assertDatabaseCount('qc_stock_transfer_exceptions', 1);
        $this->assertDatabaseCount('qc_inspections', 0);
        $this->assertDatabaseCount('qc_certificates', 0);
        $this->assertDatabaseCount('qc_device_claims', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertSame($before, $this->source->inventories()->orderBy('id')->get()->toArray());
        $readiness = app(QcStockTransferReadinessService::class)->forTransfer($transfer);
        $this->assertSame(0, $readiness['valid']);
        $this->assertSame(2, $readiness['exempt']);
        $this->assertSame(4, $readiness['remaining']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'qc.stock_transfer_exception_approved', 'subject_type' => 'stock_transfer_item', 'subject_id' => $approval->stock_transfer_item_id]);
        $this->reject(fn () => $this->approveTransferException($transfer, 1, key: $key), 'idempotency_key');
        $this->reject(fn () => $this->approveTransferException($transfer, 2), 'quantity');
        $otherTransfer = $this->transfer($this->product, 1);
        $this->reject(fn () => $this->approveTransferException($otherTransfer, 2, key: $key), 'idempotency_key');
        $this->reject(fn () => app(QcStockTransferAssignmentService::class)->approveException($otherTransfer, $approval->stock_transfer_item_id, 1, 'Owner reviewed repeat QC exception', (string) Str::uuid(), $this->owner), 'stock_transfer_item_id');
        $this->reject(fn () => app(QcStockTransferAssignmentService::class)->approveException($transfer, $approval->stock_transfer_item_id, 1, '          ', (string) Str::uuid(), $this->owner), 'reason');
    }

    public function test_exception_and_physical_qc_share_capacity_and_normal_dispatch_receipt_preserves_cost(): void
    {
        $this->activateTransferExceptions();
        $transfer = $this->transfer($this->product, 2);
        $this->approveTransferException($transfer, 1);
        $this->assign($transfer, $this->certify('EXEMPT-MIXED-ONE'));
        $readiness = app(QcStockTransferReadinessService::class)->forTransfer($transfer);
        $this->assertSame('ready', $readiness['status']);
        $this->assertSame(1, $readiness['valid']);
        $this->assertSame(1, $readiness['exempt']);
        $this->reject(fn () => $this->approveTransferException($transfer, 1), 'quantity');
        $this->reject(fn () => $this->assign($transfer, $this->certify('EXEMPT-MIXED-TWO')), 'code');
        $shipped = app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $this->owner);
        $this->assertSame(28, (int) $this->source->inventories()->sole()->available_quantity);
        $this->assertSame('125.0000', $shipped->items()->sole()->dispatch_unit_cost);
        app(ReceiveStockTransfer::class)->handle($shipped, (string) Str::uuid(), $this->owner);
        $this->assertSame(2, (int) $this->marketplace->inventories()->sole()->available_quantity);
        $this->assertSame('125.0000', $this->marketplace->inventories()->sole()->average_cost);
        $this->assertDatabaseCount('qc_stock_transfer_assignments', 1);
    }

    public function test_exception_partial_shipments_gate_cumulative_quantities_including_later_approval(): void
    {
        $this->activateTransferExceptions();
        $transfer = $this->transfer($this->product, 4);
        $this->approveTransferException($transfer, 2);
        $itemId = $transfer->items()->sole()->id;
        $shipping = app(StockTransferAdvancedService::class);
        $shipping->ship($transfer, [$itemId => 1], (string) Str::uuid(), $this->owner);
        $shipping->ship($transfer->fresh(), [$itemId => 1], (string) Str::uuid(), $this->owner);
        $before = StockMovement::query()->count();
        try {
            $shipping->ship($transfer->fresh(), [$itemId => 1], (string) Str::uuid(), $this->owner);
            $this->fail('A partial exception cannot unlock the remaining units.');
        } catch (InvalidStockTransferTransitionException) {
            $this->assertSame($before, StockMovement::query()->count());
            $this->assertSame(2, (int) $transfer->items()->sole()->dispatched_quantity);
        }
        $this->approveTransferException($transfer->fresh(), 2);
        $shipping->ship($transfer->fresh(), [$itemId => 2], (string) Str::uuid(), $this->owner);
        $this->assertSame(4, (int) $transfer->items()->sole()->dispatched_quantity);
        $this->assertSame(26, (int) $this->source->inventories()->sole()->available_quantity);
    }

    public function test_exception_revocation_and_cancel_keep_immutable_approval_history_and_restore_qc_gate(): void
    {
        $this->activateTransferExceptions();
        $transfer = $this->transfer($this->product, 2);
        $approval = $this->approveTransferException($transfer, 1);
        $this->travel(2)->days();
        $service = app(QcStockTransferAssignmentService::class);
        $service->revokeException($transfer, $approval, 'Owner withdrew the exception', $this->owner);
        $service->revokeException($transfer, $approval, 'Owner withdrew the exception', $this->owner);
        $this->assertSame(0, app(QcStockTransferReadinessService::class)->forTransfer($transfer)['exempt']);
        $this->assertDatabaseCount('qc_stock_transfer_exceptions', 1);
        $this->activateTransferExceptions();
        $this->approveTransferException($transfer, 1);
        app(CancelStockTransfer::class)->handle($transfer, 'Cancelled before warehouse dispatch', (string) Str::uuid(), $this->owner);
        $this->assertSame(0, $transfer->qcExceptions()->active()->count());
        $this->assertDatabaseCount('qc_stock_transfer_exceptions', 2);
        $this->assertDatabaseCount('stock_movements', 0);
        try {
            $approval->fresh()->fill(['quantity' => 5])->save();
            $this->fail('Approval history must be immutable.');
        } catch (LogicException) {
            $this->assertSame(1, $approval->fresh()->quantity);
        }
    }

    public function test_exception_blocks_pending_failed_rework_and_reopened_qc_until_resolved(): void
    {
        $this->activateTransferExceptions();
        $transfer = $this->transfer($this->product, 2);
        $approval = $this->approveTransferException($transfer, 1);
        $inspection = app(QcInspectionService::class)->start(['product_id' => $this->product->id, 'warehouse_id' => $this->source->id, 'serial' => 'EXEMPT-REWORK', 'features' => [], 'idempotency_key' => (string) Str::uuid()], $this->owner);
        $this->reject(fn () => $this->approveTransferException($transfer, 1), 'stock_transfer_item_id');
        $this->assertSame('attention_required', app(QcStockTransferReadinessService::class)->forTransfer($transfer)['status']);
        $check = $inspection->checks()->where('applicable', true)->first();
        app(QcInspectionService::class)->update($inspection, ['checks' => [$check->check_key => ['result' => 'fail', 'notes' => 'Synthetic unresolved failure']]], $this->owner);
        $this->reject(fn () => $this->approveTransferException($transfer, 1), 'stock_transfer_item_id');
        try {
            app(StockTransferAdvancedService::class)->ship($transfer, [$approval->stock_transfer_item_id => 1], (string) Str::uuid(), $this->owner);
            $this->fail('Known failed QC cannot be bypassed by an earlier exception.');
        } catch (InvalidStockTransferTransitionException) {
            $this->assertDatabaseCount('stock_movements', 0);
            $this->assertDatabaseMissing('activity_logs', ['event' => 'qc.stock_transfer_exception_dispatched']);
        }
        $certificate = $this->finish($inspection->fresh());
        $this->assertSame('partially_assigned', app(QcStockTransferReadinessService::class)->forTransfer($transfer)['status']);
        app(QcInspectionService::class)->reopen($certificate->inspection, 'Repeat inspection required after repair', $this->owner);
        $this->assertSame('attention_required', app(QcStockTransferReadinessService::class)->forTransfer($transfer)['status']);
        $this->assertSame($approval->quantity, 1);
    }

    public function test_exception_cannot_cover_stale_transfer_or_bypass_available_and_damaged_stock(): void
    {
        $this->activateTransferExceptions();
        $transfer = $this->transfer($this->product, 2);
        $this->approveTransferException($transfer, 2);
        DB::table('stock_transfer_items')->where('stock_transfer_id', $transfer->id)->update(['quantity' => 3]);
        $this->assertSame('attention_required', app(QcStockTransferReadinessService::class)->forTransfer($transfer)['status']);
        DB::table('stock_transfer_items')->where('stock_transfer_id', $transfer->id)->update(['quantity' => 2]);
        $inventory = $this->source->inventories()->sole();
        $inventory->forceFill(['available_quantity' => 0, 'damaged_quantity' => 30])->save();
        try {
            app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $this->owner);
            $this->fail('A QC exception cannot ship damaged or unavailable stock.');
        } catch (InsufficientInventoryException) {
            $this->assertDatabaseCount('stock_movements', 0);
            $this->assertSame(StockTransferStatus::Draft, $transfer->fresh()->status);
        }
    }

    public function test_exception_ui_separates_inspected_and_exempt_units_and_enforces_reason(): void
    {
        $this->activateTransferExceptions();
        $transfer = $this->transfer($this->product, 3);
        $page = Livewire::actingAs($this->owner)->test(ViewStockTransfer::class, ['record' => $transfer->getRouteKey()]);
        $page->assertActionVisible('approveQcException')->assertActionDisabled('partialShip')
            ->mountAction('approveQcException')
            ->setActionData(['stock_transfer_item_id' => $transfer->items()->sole()->id, 'quantity' => 1, 'reason' => 'short', 'idempotency_key' => (string) Str::uuid()])
            ->callMountedAction()->assertHasActionErrors(['reason']);
        $page->setActionData(['stock_transfer_item_id' => $transfer->items()->sole()->id, 'quantity' => 1, 'reason' => 'Owner reviewed repeat QC exception', 'idempotency_key' => (string) Str::uuid()])
            ->callMountedAction()->assertHasNoActionErrors()->assertActionEnabled('partialShip')->assertActionDisabled('dispatch')
            ->assertSee('QC-exempt')->assertSee('Physically inspected')->assertSee('Owner reviewed repeat QC exception');
        $this->assertDatabaseCount('qc_stock_transfer_exceptions', 1);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_transfer_workspace_shell_has_no_parent_submit_form_and_switches_exact_records(): void
    {
        $first = $this->transfer($this->product, 5);
        $second = $this->transfer($this->product, 5);
        $workspace = Livewire::actingAs($this->owner)->test(InventoryWorkspace::class);

        foreach ([$first, $second, $first] as $transfer) {
            $workspace->call('openWorkspaceRecordDialog', 'stock-transfers', 'process', $transfer->id)
                ->assertOk()->assertSet('recordDialogId', $transfer->id);
            $action = $workspace->instance()->getAction('workspaceRecordDialog');
            $this->assertFalse($action->hasFormWrapper());
            $this->assertSame($transfer->id, $action->getModalContent()->getData()['parameters']['record']);
            $workspace->call('unmountAction');
        }

        $this->assertDatabaseCount('qc_stock_transfer_exceptions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_embedded_exception_confirmation_binds_reference_and_approval_to_selected_transfer(): void
    {
        $this->activateTransferExceptions();
        $other = $this->transfer($this->product, 5);
        $selected = $this->transfer($this->product, 5);
        $page = Livewire::actingAs($this->owner)->test(EmbeddedViewStockTransfer::class, ['record' => $selected->id]);
        $action = $page->instance()->getAction('approveQcException');
        $this->assertStringContainsString($selected->reference, $action->getModalHeading());
        $this->assertStringNotContainsString($other->reference, $action->getModalHeading());
        $this->assertTrue($action->hasFormWrapper());
        foreach (['approveQcException', 'partialShip', 'dispatch'] as $name) {
            $this->assertSame('primary', $page->instance()->getAction($name)->getColor());
        }
        $page->mountAction('approveQcException')
            ->setActionData(['stock_transfer_item_id' => $selected->items()->sole()->id, 'quantity' => 5,
                'reason' => 'Owner approved disposable fixture exception', 'idempotency_key' => (string) Str::uuid()])
            ->callMountedAction()->assertHasNoActionErrors()->assertActionEnabled('dispatch');
        $this->assertDatabaseHas('qc_stock_transfer_exceptions', ['stock_transfer_id' => $selected->id, 'quantity' => 5]);
        $this->assertDatabaseMissing('qc_stock_transfer_exceptions', ['stock_transfer_id' => $other->id]);
        $this->assertDatabaseCount('qc_stock_transfer_exceptions', 1);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_embedded_exception_quantity_rejection_is_visible_and_can_be_corrected(): void
    {
        $this->activateTransferExceptions();
        $transfer = $this->transfer($this->product, 5);
        $page = Livewire::actingAs($this->owner)->test(EmbeddedViewStockTransfer::class, ['record' => $transfer->id])
            ->mountAction('approveQcException')
            ->set('mountedActions.0.data.stock_transfer_item_id', $transfer->items()->sole()->id)
            ->set('mountedActions.0.data.quantity', 6)
            ->set('mountedActions.0.data.reason', 'Owner reviewed disposable quantity rejection')
            ->callMountedAction()->assertHasActionErrors(['quantity'])->assertNotified('QC exception not approved');
        $this->assertDatabaseCount('qc_stock_transfer_exceptions', 0);
        $this->assertDatabaseCount('stock_movements', 0);

        $page->set('mountedActions.0.data.quantity', 5)->callMountedAction()
            ->assertHasNoActionErrors()->assertActionEnabled('dispatch');
        $this->assertDatabaseHas('qc_stock_transfer_exceptions', ['stock_transfer_id' => $transfer->id, 'quantity' => 5]);
        $this->assertDatabaseCount('qc_stock_transfer_exceptions', 1);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_embedded_exception_unresolved_qc_rejection_is_visible_and_preserves_gate(): void
    {
        $this->activateTransferExceptions();
        $transfer = $this->transfer($this->product, 5);
        app(QcInspectionService::class)->start([
            'product_id' => $this->product->id, 'warehouse_id' => $this->source->id,
            'serial' => 'VISIBLE-EXCEPTION-SAFETY-REJECTION', 'features' => [], 'idempotency_key' => (string) Str::uuid(),
        ], $this->owner);
        Livewire::actingAs($this->owner)->test(EmbeddedViewStockTransfer::class, ['record' => $transfer->id])
            ->mountAction('approveQcException')
            ->set('mountedActions.0.data.stock_transfer_item_id', $transfer->items()->sole()->id)
            ->set('mountedActions.0.data.quantity', 5)
            ->set('mountedActions.0.data.reason', 'Owner reviewed disposable QC safety rejection')
            ->callMountedAction()->assertHasActionErrors(['stock_transfer_item_id'])
            ->assertNotified('QC exception not approved')->call('unmountAction')->assertActionDisabled('dispatch');
        $this->assertDatabaseCount('qc_stock_transfer_exceptions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_exception_schema_is_additive_and_populated_history_cannot_be_rolled_back_or_deleted(): void
    {
        $this->activateTransferExceptions();
        $transfer = $this->transfer($this->product, 1);
        $approval = $this->approveTransferException($transfer, 1);
        $migration = require database_path('migrations/2026_12_29_170000_create_qc_stock_transfer_exceptions.php');
        try {
            $migration->down();
            $this->fail('Populated exception history must not be rolled back.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('history must be retained', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('qc_stock_transfer_exceptions'));
        try {
            $approval->delete();
            $this->fail('Exception history cannot be deleted.');
        } catch (LogicException) {
            $this->assertDatabaseCount('qc_stock_transfer_exceptions', 1);
        }
    }

    public function test_exception_r02_selected_holder_partial_shipments_receipts_and_cancel_conserve_stock(): void
    {
        $this->activateTransferExceptions();
        $inventory = $this->source->inventories()->sole();
        $ledger = app(InventoryAllocationService::class);
        $ledger->ensureShadowCoverage($inventory, $this->owner);
        $holder = $ledger->employeeAccount($this->responsibilityUser(EmployeeRole::Staff)->employee->id);
        $ledger->reconcile($inventory, $holder, 6, $this->owner, 'Synthetic selected holder FBA transfer');
        $transfer = $this->transfer($this->product, 4);
        $item = $transfer->items()->sole();
        $holds = app(StockTransferReservationService::class);
        $holds->reserve($transfer, (string) Str::uuid(), $this->owner, [$item->id => [$holder->id => 4]]);
        $this->approveTransferException($transfer, 2);
        $shipping = app(StockTransferAdvancedService::class);
        $key = (string) Str::uuid();
        $shipping->ship($transfer, [$item->id => 1], $key, $this->owner);
        $before = StockMovement::query()->count();
        $shipping->ship($transfer->fresh(), [$item->id => 1], $key, $this->owner);
        $this->assertSame($before, StockMovement::query()->count());
        $this->assertSame(29, $inventory->fresh()->available_quantity);
        $this->assertSame(3, $inventory->fresh()->reserved_quantity);
        $shipping->ship($transfer->fresh(), [$item->id => 1], (string) Str::uuid(), $this->owner);
        $before = StockMovement::query()->count();
        try {
            $shipping->ship($transfer->fresh(), [$item->id => 1], (string) Str::uuid(), $this->owner);
            $this->fail('Unapproved remainder must not consume its selected allocation hold.');
        } catch (InvalidStockTransferTransitionException) {
            $this->assertSame($before, StockMovement::query()->count());
            $this->assertSame(2, $inventory->fresh()->reserved_quantity);
        }
        $this->approveTransferException($transfer->fresh(), 2);
        $shipping->ship($transfer->fresh(), [$item->id => 2], (string) Str::uuid(), $this->owner);
        $key = (string) Str::uuid();
        $shipping->receive($transfer->fresh(), [$item->id => 1], $key, $this->owner);
        $before = StockMovement::query()->count();
        $shipping->receive($transfer->fresh(), [$item->id => 1], $key, $this->owner);
        $this->assertSame($before, StockMovement::query()->count());
        $shipping->receive($transfer->fresh(), [$item->id => 3], (string) Str::uuid(), $this->owner);
        $destination = $this->marketplace->inventories()->sole();
        $this->assertSame(4, $destination->available_quantity);
        $this->assertSame('125.0000', $destination->average_cost);
        $this->assertSame(26, $inventory->fresh()->available_quantity);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $inventory->id, 'account_id' => $holder->id, 'allocated_quantity' => 2, 'reserved_quantity' => 0]);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $destination->id, 'account_id' => $holder->id, 'allocated_quantity' => 4, 'reserved_quantity' => 0]);
        $this->assertSame(3, ActivityLog::query()->where('event', 'qc.stock_transfer_exception_dispatched')->count());
        $cancelled = $this->transfer($this->product, 1);
        $cancelItem = $cancelled->items()->sole();
        $holds->reserve($cancelled, (string) Str::uuid(), $this->owner, [$cancelItem->id => [$holder->id => 1]]);
        $this->approveTransferException($cancelled, 1);
        app(CancelStockTransfer::class)->handle($cancelled, 'Synthetic combined allocation cancellation', (string) Str::uuid(), $this->owner);
        $this->assertSame(0, $cancelled->qcExceptions()->active()->count());
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertSame(26, $inventory->fresh()->available_quantity);
    }

    public function test_exception_r02_posting_retry_cannot_replace_the_original_item_set(): void
    {
        $this->activateTransferExceptions();
        $other = Product::factory()->create(['condition' => ProductCondition::OpenBox]);
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $this->source->id, 'available_quantity' => 2, 'reserved_quantity' => 0, 'average_cost' => '125.0000']);
        $transfer = $this->transfer($this->product, 2, products: [$this->product, $other]);
        $items = $transfer->items()->orderBy('id')->get();
        $this->approveTransferException($transfer, 2);
        $shipping = app(StockTransferAdvancedService::class);
        $key = (string) Str::uuid();
        $shipping->ship($transfer, [$items[0]->id => 1], $key, $this->owner);
        $before = StockMovement::query()->count();
        $this->reject(fn () => $shipping->ship($transfer->fresh(), [$items[1]->id => 1], $key, $this->owner), 'items');
        $this->assertSame($before, StockMovement::query()->count());
        $shipping->ship($transfer->fresh(), [$items[1]->id => 1], (string) Str::uuid(), $this->owner);
        $key = (string) Str::uuid();
        $shipping->receive($transfer->fresh(), [$items[0]->id => 1], $key, $this->owner);
        $before = StockMovement::query()->count();
        $this->reject(fn () => $shipping->receive($transfer->fresh(), [$items[1]->id => 1], $key, $this->owner), 'items');
        $this->assertSame($before, StockMovement::query()->count());
    }

    public function test_exception_partial_dispatch_can_finish_with_physical_qc_without_releasing_shipped_assignments(): void
    {
        $this->activateTransferExceptions();
        $transfer = $this->transfer($this->product, 3);
        $item = $transfer->items()->sole();
        $this->approveTransferException($transfer, 1);
        $shipping = app(StockTransferAdvancedService::class);
        $shipping->ship($transfer, [$item->id => 1], (string) Str::uuid(), $this->owner);
        $technician = $this->responsibilityUser(EmployeeRole::Technician);
        $demand = app(QcTransferDemandService::class);
        $this->assertTrue($demand->canViewTransfer($technician, $transfer->fresh()));
        $this->assertSame(2, $demand->queue($technician)->firstWhere('id', $transfer->id)['readiness']['remaining']);
        $this->assertSame(2, $demand->unitsNeededForTransfer($technician, $transfer->fresh()));
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        $firstCertificate = $this->certify('PARTIAL-PHYSICAL-FIRST');
        try {
            $this->assign($transfer->fresh(), $firstCertificate, $item->id, $staff);
            $this->fail('Partial dispatch must not broaden assignment permissions.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('qc_stock_transfer_assignments', 0);
        }
        $first = $this->assign($transfer->fresh(), $firstCertificate, $item->id, $technician);
        $shipping->ship($transfer->fresh(), [$item->id => 1], (string) Str::uuid(), $this->owner);
        $this->reject(fn () => app(QcStockTransferAssignmentService::class)->release($transfer->fresh(), $first, 'Cannot release a shipped device', $this->owner), 'assignment_id');
        $second = $this->assign($transfer->fresh(), $this->certify('PARTIAL-PHYSICAL-SECOND'), $item->id, $technician);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($first->qc_certificate_id, $first->fresh()->qc_certificate_id);
        $this->assertNull($first->fresh()->released_at);
        $this->assertSame(2, $transfer->qcAssignments()->active()->count());
        $this->assertSame('ready', app(QcStockTransferReadinessService::class)->forTransfer($transfer)['status']);
        $shipping->ship($transfer->fresh(), [$item->id => 1], (string) Str::uuid(), $this->owner);
        $this->assertFalse($demand->canViewTransfer($technician, $transfer->fresh()));
        $this->assertFalse($demand->queue($technician)->contains('id', $transfer->id));
        app(ReceiveStockTransfer::class)->handle($transfer->fresh(), (string) Str::uuid(), $this->owner);
        $this->assertSame(3, $this->marketplace->inventories()->sole()->available_quantity);
        $this->assertDatabaseCount('qc_stock_transfer_assignments', 2);
        $this->assertDatabaseCount('qc_device_claims', 2);
        $this->assertSame(1, (int) ActivityLog::query()->where('event', 'qc.stock_transfer_exception_dispatched')->get()->sum(fn (ActivityLog $log): int => (int) $log->properties['quantity']));
    }

    public function test_exception_partial_dispatch_never_adds_qc_to_an_already_shipped_line(): void
    {
        $this->activateTransferExceptions();
        $other = Product::factory()->create(['condition' => ProductCondition::Renewed]);
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $this->source->id, 'available_quantity' => 2, 'reserved_quantity' => 0, 'average_cost' => '125.0000']);
        $transfer = $this->transfer($this->product, 2, products: [$this->product, $other]);
        $firstItem = $transfer->items()->orderBy('id')->firstOrFail();
        $this->approveTransferException($transfer, 2);
        app(StockTransferAdvancedService::class)->ship($transfer, [$firstItem->id => 2], (string) Str::uuid(), $this->owner);
        $certificate = $this->certify('FULLY-SHIPPED-LINE');
        $this->reject(fn () => $this->assign($transfer->fresh(), $certificate, $firstItem->id), 'stock_transfer_item_id');
        $this->assertDatabaseCount('qc_stock_transfer_assignments', 0);
        $this->assertSame(2, app(QcTransferDemandService::class)->unitsNeededForTransfer($this->owner, $transfer->fresh()));
        $this->assertSame(2, $firstItem->fresh()->dispatched_quantity);
    }

    public function test_partial_source_closure_preserves_all_assigned_device_claims_and_source_hold(): void
    {
        $transfer = $this->transfer($this->product, 10);
        $item = $transfer->items->sole();
        for ($number = 1; $number <= 10; $number++) {
            $this->assign($transfer, $this->certify('SOURCE-CLOSURE-'.$number));
        }
        app(StockTransferReservationService::class)->reserve($transfer, (string) Str::uuid(), $this->owner);
        $service = app(StockTransferAdvancedService::class);
        $service->ship($transfer, [$item->id => 8], (string) Str::uuid(), $this->owner);
        $service->receive($transfer->fresh(), [$item->id => 8], (string) Str::uuid(), $this->owner);
        $inventory = $this->source->inventories()->where('product_id', $this->product->id)->sole();
        $before = StockMovement::count();
        try {
            app(StockTransferService::class)->closeUnshippedRemainder($transfer->fresh(), 'Two devices physically counted at original source.', (string) Str::uuid(), $this->owner, true);
            $this->fail('Unidentified physical QC device claims must not be orphaned by closure.');
        } catch (InvalidStockTransferTransitionException $exception) {
            $this->assertStringContainsString('specific identities', $exception->getMessage());
        }
        $this->assertSame($before, StockMovement::count());
        $this->assertSame(StockTransferStatus::Dispatched, $transfer->fresh()->status);
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
        $this->assertSame(10, $transfer->qcAssignments()->active()->count());
        $this->assertSame(10, QcDeviceClaim::active()->whereIn('qc_stock_transfer_assignment_id', $transfer->qcAssignments()->pluck('id'))->count());
    }

    private function activateTransferExceptions(): void
    {
        app(QcExceptionSettingsService::class)->save(['enabled' => true, 'duration_mode' => 'one_day'], $this->owner);
    }

    private function approveTransferException(StockTransfer $transfer, int $quantity, ?string $key = null, ?User $actor = null): QcStockTransferException
    {
        return app(QcStockTransferAssignmentService::class)->approveException($transfer, $transfer->items()->orderBy('id')->firstOrFail()->id, $quantity, 'Owner reviewed repeat QC exception', $key ?? (string) Str::uuid(), $actor ?? $this->owner);
    }

    private function assertApprovalDenied(StockTransfer $transfer, User $actor): void
    {
        $before = QcStockTransferException::query()->count();
        try {
            $this->approveTransferException($transfer, 1, actor: $actor);
            $this->fail('An inactive or unauthorized approval must be rejected.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('qc_stock_transfer_exceptions', $before);
        }
    }

    public function test_fba_stock_source_ui_reproduces_38_employee_units_and_10_exempt_units_without_double_posting(): void
    {
        $this->activateTransferExceptions();
        [$inventory, $holder] = $this->employeeSourceFixture();
        $transfer = $this->transfer($this->product, 10);
        $item = $transfer->items()->sole();
        $this->approveTransferException($transfer, 10);
        try {
            app(DispatchStockTransfer::class)->handle($transfer, (string) Str::uuid(), $this->owner);
            $this->fail('An unreserved transfer must not silently consume employee stock.');
        } catch (InventoryInvariantException) {
            $this->assertSame(38, $inventory->fresh()->available_quantity);
            $this->assertDatabaseCount('stock_movements', 0);
        }

        $page = Livewire::actingAs($this->owner)->test(EmbeddedViewStockTransfer::class, ['record' => $transfer->id])
            ->assertActionVisible('reserveStockSources')->mountAction('reserveStockSources')
            ->set('mountedActions.0.data.sources_'.$item->id, [['account_id' => $holder->id, 'quantity' => 10]])
            ->callMountedAction()->assertHasNoActionErrors()->assertActionHidden('reserveStockSources');
        $this->assertSame(38, $inventory->fresh()->available_quantity);
        $this->assertSame(10, $inventory->fresh()->reserved_quantity);
        $this->assertSame(0, StockMovement::query()->where('movement_type', StockMovementType::TransferDispatch)->count());
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $inventory->id, 'account_id' => $holder->id, 'allocated_quantity' => 38, 'reserved_quantity' => 10]);
        $link = $transfer->reservations()->sole();
        $before = StockMovement::query()->count();
        app(StockTransferReservationService::class)->reserve($transfer, $link->idempotency_key, $this->owner, [$item->id => [$holder->id => 10]]);
        $this->assertSame($before, StockMovement::query()->count());
        $this->assertSame(1, $transfer->reservations()->count());
        app(DispatchStockTransfer::class)->handle($transfer->fresh(), (string) Str::uuid(), $this->owner);
        $this->assertSame(28, $inventory->fresh()->available_quantity);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        app(ReceiveStockTransfer::class)->handle($transfer->fresh(), (string) Str::uuid(), $this->owner);
        $destination = $this->marketplace->inventories()->sole();
        $this->assertSame(10, $destination->available_quantity);
        $this->assertSame('125.0000', $destination->average_cost);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $inventory->id, 'account_id' => $holder->id, 'allocated_quantity' => 28, 'reserved_quantity' => 0]);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $destination->id, 'account_id' => $holder->id, 'allocated_quantity' => 10, 'reserved_quantity' => 0]);
        $this->assertDatabaseCount('qc_stock_transfer_exceptions', 1);
        $this->assertDatabaseCount('qc_inspections', 0);
    }

    public function test_fba_stock_source_split_multiple_products_and_cancellation_preserve_holders(): void
    {
        [$inventory, $holder, $ledger] = $this->employeeSourceFixture(35);
        $secondHolder = $ledger->employeeAccount($this->responsibilityUser(EmployeeRole::Staff)->employee->id);
        $ledger->reconcile($inventory, $secondHolder, 3, $this->owner, 'Disposable second holder source split');
        $other = Product::factory()->create(['condition' => ProductCondition::Renewed]);
        $otherInventory = ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $this->source->id, 'available_quantity' => 6, 'reserved_quantity' => 0, 'average_cost' => '125.0000']);
        $ledger->ensureShadowCoverage($otherInventory, $this->owner);
        $transfer = $this->transfer($this->product, 2, products: [$this->product, $other]);
        $items = $transfer->items()->get()->keyBy('product_id');
        app(StockTransferReservationService::class)->reserve($transfer, (string) Str::uuid(), $this->owner, [
            $items[$this->product->id]->id => [$holder->id => 1, $secondHolder->id => 1],
            $items[$other->id]->id => [$ledger->systemAccount()->id => 2],
        ]);
        $this->assertSame(2, $transfer->reservations()->count());
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
        $this->assertSame(2, $otherInventory->fresh()->reserved_quantity);
        app(CancelStockTransfer::class)->handle($transfer, 'Disposable selected-source cancellation', (string) Str::uuid(), $this->owner);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertSame(0, $otherInventory->fresh()->reserved_quantity);
        $this->assertSame(38, $inventory->fresh()->available_quantity);
        $this->assertSame(6, $otherInventory->fresh()->available_quantity);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $inventory->id, 'account_id' => $holder->id, 'allocated_quantity' => 35, 'reserved_quantity' => 0]);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $inventory->id, 'account_id' => $secondHolder->id, 'allocated_quantity' => 3, 'reserved_quantity' => 0]);
    }

    public function test_fba_stock_source_validation_and_multi_product_failure_are_atomic(): void
    {
        [$inventory, $holder] = $this->employeeSourceFixture();
        $transfer = $this->transfer($this->product, 10);
        $item = $transfer->items()->sole();
        $holds = app(StockTransferReservationService::class);
        foreach ([[$item->id => []], [$item->id => [$holder->id => 9]], [$item->id => [$holder->id => 10.5]], [999999 => [$holder->id => 10]], [$item->id => [999999 => 10]]] as $sources) {
            try {
                $holds->reserve($transfer, (string) Str::uuid(), $this->owner, $sources);
                $this->fail('Invalid source selection was accepted.');
            } catch (ValidationException) {
                $this->assertSame(0, $inventory->fresh()->reserved_quantity);
                $this->assertSame(0, $transfer->reservations()->count());
            }
        }
        $other = Product::factory()->create(['condition' => ProductCondition::Renewed]);
        $otherInventory = ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $this->source->id, 'available_quantity' => 6, 'reserved_quantity' => 0, 'average_cost' => '125.0000']);
        $multiple = $this->transfer($this->product, 2, products: [$this->product, $other]);
        $sources = $multiple->items()->get()->mapWithKeys(fn ($line): array => [$line->id => [$holder->id => 2]])->all();
        try {
            $holds->reserve($multiple, (string) Str::uuid(), $this->owner, $sources);
            $this->fail('A holder without the second SKU must be rejected atomically.');
        } catch (ValidationException) {
            $this->assertSame(0, $inventory->fresh()->reserved_quantity);
            $this->assertSame(0, $otherInventory->fresh()->reserved_quantity);
            $this->assertDatabaseCount('stock_transfer_reservations', 0);
            $this->assertDatabaseCount('stock_movements', 0);
        }
    }

    public function test_fba_stock_source_ui_and_service_keep_existing_source_permission_required(): void
    {
        [$inventory, $holder, $ledger] = $this->employeeSourceFixture(28);
        $transfer = $this->transfer($this->product, 10);
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        foreach ([StockTransferPermission::View->value, StockTransferPermission::Dispatch->value, InventoryPermission::Reserve->value] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($staff->employee, $permission, EmployeePermissionEffect::Allow, 'Disposable transfer source permission check', $this->owner);
        }
        $this->grantInventoryResponsibility($staff->employee, $inventory, $this->owner, $this->marketplace->marketplace_platform_id);
        Livewire::actingAs($staff->fresh())->test(EmbeddedViewStockTransfer::class, ['record' => $transfer->id])->assertActionHidden('reserveStockSources');
        try {
            app(StockTransferReservationService::class)->reserve($transfer, (string) Str::uuid(), $staff->fresh(), [$transfer->items()->sole()->id => [$holder->id => 10]]);
            $this->fail('A forged source-selection request must not bypass existing permission.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertSame(0, $inventory->fresh()->reserved_quantity);
            $this->assertDatabaseCount('stock_transfer_reservations', 0);
        }
        app(EmployeePermissionOverrideService::class)->change($staff->employee, InventoryPermission::ConsumeFromAllAllocations->value, EmployeePermissionEffect::Allow, 'Disposable authorized source-selection check', $this->owner);
        $this->assertArrayNotHasKey($holder->id, $ledger->orderSourceOptions($this->product->id, $this->source->id, $staff->fresh()));
        $staffHolder = $ledger->employeeAccount($staff->employee->id);
        $ledger->reconcile($inventory, $staffHolder, 10, $this->owner, 'Disposable own employee stock');
        Livewire::actingAs($staff->fresh())->test(EmbeddedViewStockTransfer::class, ['record' => $transfer->id])
            ->assertActionVisible('reserveStockSources')->mountAction('reserveStockSources')
            ->set('mountedActions.0.data.sources_'.$transfer->items()->sole()->id, [['account_id' => $staffHolder->id, 'quantity' => 10]])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(10, $inventory->fresh()->reserved_quantity);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $inventory->id, 'account_id' => $staffHolder->id, 'allocated_quantity' => 10, 'reserved_quantity' => 10]);
    }

    public function test_marketplace_held_renewed_sales_ship_without_repeat_qc_and_preserve_employee_ownership(): void
    {
        [$inventory, $staff, $holder] = $this->marketplaceSalesFixture();
        $data = $this->marketplaceSalesData(2);
        $auth = app(OrderAuthorization::class);
        $this->assertFalse($auth->allows($staff, OrderPermission::RenewedDirectShip));
        $this->assertFalse(app(QcAuthorization::class)->allows($staff, QcPermission::ShipDispatch));
        $shipped = app(SaveAsShippedOrder::class)->handle($data, $staff);
        $retry = app(SaveAsShippedOrder::class)->handle($data, $staff);
        $this->assertSame($shipped->id, $retry->id);
        $this->assertSame(OrderStatus::Fulfilled, $shipped->status);
        $this->assertSame(3, $inventory->fresh()->available_quantity);
        $this->assertSame('125.0000', $inventory->fresh()->average_cost);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $inventory->id, 'account_id' => $holder->id, 'allocated_quantity' => 3, 'reserved_quantity' => 0]);
        $this->assertDatabaseCount('order_fulfillments', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('qc_inspections', 0);
        $this->assertDatabaseCount('qc_order_assignments', 0);
        $this->assertDatabaseCount('qc_bypass_release_reservation_allocations', 0);
        $this->assertFalse(ActivityLog::query()->where('event', 'order.platform_renewed_direct_shipped_qc_override')->exists());
        $this->assertSame('not_required', app(RenewedQcDispatchService::class)->presentation($shipped, $staff)['status']);
    }

    public function test_marketplace_held_renewed_reservations_use_normal_fulfillment_without_qc_permissions(): void
    {
        [$inventory, $staff, $holder] = $this->marketplaceSalesFixture();
        $order = app(SaveAndReserveOrder::class)->handle($this->marketplaceSalesData(2), $staff);
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
        $dispatch = app(RenewedQcDispatchService::class);
        $this->assertSame(0, $dispatch->readiness($order)['required']);
        $key = (string) Str::uuid();
        $shipped = app(FulfillOrder::class)->handle($order, $key, $staff);
        $retry = app(FulfillOrder::class)->handle($order, $key, $staff);
        $this->assertSame($shipped->id, $retry->id);
        $this->assertSame(3, $inventory->fresh()->available_quantity);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertDatabaseHas('inventory_allocation_balances', ['product_inventory_id' => $inventory->id, 'account_id' => $holder->id, 'allocated_quantity' => 3, 'reserved_quantity' => 0]);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertSame(1, StockMovement::query()->where('movement_type', StockMovementType::OrderFulfillment)->count());
        $this->assertDatabaseCount('qc_inspections', 0);
    }

    public function test_marketplace_held_renewed_sales_still_block_unresolved_source_qc_on_both_shipping_paths(): void
    {
        [$inventory, $staff] = $this->marketplaceSalesFixture();
        $reserved = app(SaveAndReserveOrder::class)->handle($this->marketplaceSalesData(1), $staff);
        $inspection = app(QcInspectionService::class)->start([
            'product_id' => $this->product->id, 'warehouse_id' => $this->marketplace->id,
            'serial' => 'NOON-SOURCE-PENDING', 'features' => [], 'idempotency_key' => (string) Str::uuid(),
        ], $this->owner);
        $movementsBefore = StockMovement::query()->count();
        foreach ([QcInspectionStatus::Pending, QcInspectionStatus::InProgress, QcInspectionStatus::Rework] as $status) {
            $inspection->forceFill(['status' => $status])->save();
            $this->reject(fn () => app(SaveAsShippedOrder::class)->handle($this->marketplaceSalesData(1), $staff), 'items');
            $this->reject(fn () => app(FulfillOrder::class)->handle($reserved, (string) Str::uuid(), $staff), 'items');
        }
        $this->assertSame(5, $inventory->fresh()->available_quantity);
        $this->assertSame(1, $inventory->fresh()->reserved_quantity);
        $this->assertDatabaseCount('order_fulfillments', 0);
        $this->assertDatabaseCount('stock_movements', $movementsBefore);
    }

    public function test_marketplace_held_rule_does_not_exempt_company_web_mismatched_or_inactive_sources(): void
    {
        $this->marketplaceSalesFixture();
        $policy = app(RenewedQcRequirement::class);
        $platformId = $this->marketplace->marketplace_platform_id;
        $this->assertTrue($policy->isMarketplaceHeldStock($this->marketplace, $platformId));
        $this->assertFalse($policy->isMarketplaceHeldStock($this->source, $platformId));
        $this->assertFalse($policy->isMarketplaceHeldStock($this->marketplace, $platformId + 100));
        $this->assertFalse($policy->isMarketplaceHeldStock($this->marketplace, null));
        $this->assertFalse($policy->isMarketplaceHeldStock($this->marketplace, $platformId, true));
        $this->assertFalse($policy->isMarketplaceHeldStock((clone $this->marketplace)->forceFill(['status' => false]), $platformId));
        $this->assertFalse($policy->isMarketplaceHeldStock((clone $this->marketplace)->forceFill(['location_type' => InventoryLocationType::Transit]), $platformId));
        $state = ['items' => [['product_id' => $this->product->id]], 'warehouse_id' => $this->marketplace->id, 'marketplace_platform_id' => $platformId];
        $this->assertFalse(OrderForm::requiresCompanyQc($state));
        $this->assertFalse(OrderForm::eligibleQcOverride($state, $this->owner));
        $this->assertTrue(OrderForm::requiresCompanyQc(array_replace($state, ['warehouse_id' => $this->source->id])));
        $data = $this->marketplaceSalesData(1, $this->source->id);
        $this->reject(fn () => app(SaveAsShippedOrder::class)->handle($data, $this->owner), 'items');
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_marketplace_held_sales_cannot_consume_another_employees_allocation(): void
    {
        [$inventory, $staff, $holder] = $this->marketplaceSalesFixture();
        $other = $this->responsibilityUser(EmployeeRole::Staff);
        $ledger = app(InventoryAllocationService::class);
        DB::transaction(fn () => $ledger->transferExact($inventory, $holder, $ledger->employeeAccount($other->employee->id), 5, $this->owner, $inventory, reason: 'Disposable allocation owner transfer'));
        try {
            app(SaveAsShippedOrder::class)->handle($this->marketplaceSalesData(1), $staff);
            $this->fail('Another employee cannot consume held marketplace stock.');
        } catch (ValidationException|InsufficientInventoryException|InventoryInvariantException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertSame(5, $inventory->fresh()->available_quantity);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_marketplace_held_sales_form_and_workspace_offer_normal_shipment_and_keep_confirmation_required(): void
    {
        [$inventory, $staff] = $this->marketplaceSalesFixture();
        $this->actingAs($staff);
        $this->withoutVite();
        app(NavigationPreferenceService::class)->setWorkspaceMode($staff, true);
        $data = ['marketplace_platform_id' => $this->marketplace->marketplace_platform_id, 'warehouse_id' => $this->marketplace->id,
            'external_order_number' => 'NOON-UI-'.Str::uuid(), 'order_date' => today()->toDateString(),
            'handled_by_employee_id' => $staff->employee->id, 'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'selling_price' => '500.00', 'discount_total' => '0.00', 'vat_rate' => '0.0000']]];
        $form = Livewire::test(CreateOrder::class)->fillForm($data)
            ->assertFormFieldVisible('confirm_physical_shipment')->assertFormFieldHidden('qc_override_reason');
        $normal = ['name' => 'saveAsShipped', 'context' => ['schemaComponent' => 'content.form-actions']];
        $form->assertActionVisible($normal)->assertDontSee('Save as Shipped (QC Override)');
        $items = $data['items'];
        unset($data['items']);
        $popup = Livewire::test(SalesWorkspace::class)->mountAction('createSalesOrder')->fillForm($data)
            ->set('mountedActions.0.data.items', ['noon-line' => $items[0]])
            ->set('mountedActions.0.data.confirm_physical_shipment', false)
            ->callMountedAction(arguments: ['mode' => 'shipped'])
            ->assertActionMounted('createSalesOrder')->assertHasActionErrors(['confirm_physical_shipment']);
        $this->assertSame(5, $inventory->fresh()->available_quantity);
        $popup->set('mountedActions.0.data.confirm_physical_shipment', true)->callMountedAction(arguments: ['mode' => 'shipped'])
            ->assertHasNoActionErrors()->assertNotified('Sales Order created and shipped');
        $this->assertSame(4, $inventory->fresh()->available_quantity);
        $this->assertDatabaseCount('order_fulfillments', 1);
        $this->assertDatabaseCount('qc_inspections', 0);
    }

    public function test_marketplace_held_completed_qc_and_unrelated_company_inspection_do_not_require_repeat_qc(): void
    {
        [$inventory, $staff] = $this->marketplaceSalesFixture();
        app(QcInspectionService::class)->start([
            'product_id' => $this->product->id, 'warehouse_id' => $this->source->id,
            'serial' => 'UNRELATED-COMPANY-QC', 'features' => [], 'idempotency_key' => (string) Str::uuid(),
        ], $this->owner);
        $this->certify('COMPLETED-MARKETPLACE-QC', ['warehouse_id' => $this->marketplace->id]);
        $order = app(SaveAsShippedOrder::class)->handle($this->marketplaceSalesData(1), $staff);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame(4, $inventory->fresh()->available_quantity);
        $this->assertDatabaseCount('qc_inspections', 2);
        $this->assertDatabaseCount('qc_order_assignments', 0);
    }

    public function test_marketplace_held_orders_do_not_block_technician_dispatch_queue_or_expose_exempt_details(): void
    {
        [, $staff] = $this->marketplaceSalesFixture();
        $held = app(SaveAndReserveOrder::class)->handle($this->marketplaceSalesData(1), $staff);
        $company = $this->orderItem()->order;
        $technician = $this->responsibilityUser(EmployeeRole::Technician);
        Sanctum::actingAs($technician);
        $dispatch = app(RenewedQcDispatchService::class);
        $this->assertSame([$company->id], $dispatch->queueQuery($technician)->pluck('id')->all());
        $this->getJson('/api/mobile/v1/workspace/qc/dispatch')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.order_id', $company->id)->assertJsonMissingPath('data.0.cost_price');
        $this->getJson('/api/mobile/v1/workspace/qc/orders/'.$held->id)->assertForbidden();
        $this->getJson('/api/mobile/v1/workspace/qc')->assertOk()->assertJsonPath('data.reserved_orders', 1)
            ->assertJsonPath('data.qc_reserved_order_demand.units_needed', 1);
        // The same source is not exempt when no longer active; SQL and policy
        // must both retain it for QC rather than silently widening the exemption.
        $this->marketplace->forceFill(['status' => false])->save();
        $this->assertEqualsCanonicalizing([$company->id, $held->id], $dispatch->queueQuery($technician)->pluck('id')->all());
        $this->assertTrue(app(RenewedQcRequirement::class)->orderHasRequiredLine($held->fresh()));
    }

    private function marketplaceSalesFixture(): array
    {
        $this->marketplace->marketplacePlatform->forceFill(['name' => 'Noon Renewed'])->save();
        $inventory = ProductInventory::factory()->create(['product_id' => $this->product->id, 'warehouse_id' => $this->marketplace->id, 'available_quantity' => 5, 'reserved_quantity' => 0, 'average_cost' => '125.0000']);
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        $this->grantInventoryResponsibility($staff->employee, $inventory, $this->owner, $this->marketplace->marketplace_platform_id);
        $ledger = app(InventoryAllocationService::class);
        $ledger->ensureShadowCoverage($inventory, $this->owner);
        $holder = $ledger->employeeAccount($staff->employee->id);
        $ledger->reconcile($inventory, $holder, 5, $this->owner, 'Disposable marketplace-held Renewed sales fixture');
        foreach ([OrderPermission::View, OrderPermission::Create, OrderPermission::Reserve, OrderPermission::Fulfill, OrderPermission::EditSellingPrice] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($staff->employee, $permission->value, EmployeePermissionEffect::Allow, 'Disposable marketplace sales permissions', $this->owner);
        }
        foreach ([OrderPermission::RenewedDirectShip->value, QcPermission::ShipDispatch->value] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($staff->employee, $permission, EmployeePermissionEffect::Deny, 'No repeat marketplace QC override', $this->owner);
        }

        return [$inventory, $staff->fresh(), $holder];
    }

    private function marketplaceSalesData(int $quantity, ?int $warehouseId = null): SaveAndReserveOrderData
    {
        return new SaveAndReserveOrderData($warehouseId ?? $this->marketplace->id, $this->marketplace->marketplace_platform_id,
            'NOON-RENEWED-'.Str::uuid(), today()->toDateString(), null, null,
            [new OrderItemData($this->product->id, $quantity, '500.00')], (string) Str::uuid());
    }

    private function employeeSourceFixture(int $allocated = 38): array
    {
        $inventory = $this->source->inventories()->sole();
        $inventory->forceFill(['available_quantity' => 38])->save();
        $ledger = app(InventoryAllocationService::class);
        $ledger->ensureShadowCoverage($inventory, $this->owner);
        $holder = $ledger->employeeAccount($this->owner->employee->id);
        $ledger->reconcile($inventory, $holder, $allocated, $this->owner, 'Disposable TRF22 scenario: all 38 units employee-owned');

        return [$inventory, $holder, $ledger];
    }

    private function transfer(Product $product, int $quantity, ?Warehouse $destination = null, ?array $products = null): StockTransfer
    {
        $destination ??= $this->marketplace;
        $products ??= [$product];
        $items = array_map(fn (Product $item): StockTransferItemData => new StockTransferItemData($item->id, $quantity), $products);

        return app(CreateStockTransfer::class)->handle(new CreateStockTransferData(
            $this->source->id,
            $destination->id,
            today()->toDateString(),
            $items,
            (string) Str::uuid(),
        ), $this->owner);
    }

    private function orderItem(): OrderItem
    {
        $order = app(SaveAndReserveOrder::class)->handle(new SaveAndReserveOrderData(
            $this->source->id,
            null,
            null,
            today()->toDateString(),
            $this->owner->employee->id,
            null,
            [new OrderItemData($this->product->id, 1, '500.00')],
            (string) Str::uuid(),
        ), $this->owner);

        return $order->items()->sole();
    }

    private function assign(StockTransfer $transfer, QcCertificate $certificate, ?int $itemId = null, ?User $actor = null): QcStockTransferAssignment
    {
        return app(QcStockTransferAssignmentService::class)->assignScan($transfer, app(QcDocumentService::class)->url($certificate), $actor ?? $this->owner, stockTransferItemId: $itemId);
    }

    private function certify(string $serial, array $changes = []): QcCertificate
    {
        $inspection = app(QcInspectionService::class)->start($changes + [
            'product_id' => $this->product->id,
            'warehouse_id' => $this->source->id,
            'serial' => $serial,
            'features' => [],
            'idempotency_key' => (string) Str::uuid(),
        ], $this->owner);

        return $this->finish($inspection);
    }

    private function completeMobileStandaloneInspection(User $technician, string $serial): QcCertificate
    {
        Sanctum::actingAs($technician);
        $options = $this->getJson('/api/mobile/v1/workspace/qc/inspections/options?selected_product_id='.$this->product->id)
            ->assertOk()
            ->assertJsonPath('data.selected_product_id', $this->product->id);
        $this->assertNotEmpty($options->json('data.warehouses'));

        $start = $this->postJson('/api/mobile/v1/workspace/qc/inspections', [
            'product_id' => $this->product->id,
            'serial' => $serial,
            'warehouse_id' => $this->source->id,
            'features' => [],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.status', 'pending');
        $inspection = QcInspection::query()->with('device')->findOrFail($start->json('data.inspection_id'));
        $this->assertSame($technician->id, $inspection->technician_user_id);
        $this->assertNull($inspection->order_id);
        $this->assertNull($inspection->order_item_id);

        $this->postJson('/api/mobile/v1/workspace/qc/inspections/'.$inspection->id.'/begin')->assertOk();
        $checks = $inspection->checks()->get()->where('applicable', true)->mapWithKeys(function ($check): array {
            $measurement = $check->definition['measurement'] ?? null;
            $value = is_array($measurement) && count($measurement) >= 2
                ? ((float) $measurement[0] + (float) $measurement[1]) / 2
                : ($check->check_key === 'temperature' ? 70 : 90);

            return [$check->check_key => ['result' => 'pass'] + ($measurement ? ['measurement' => $value] : [])];
        })->all();
        $this->patchJson('/api/mobile/v1/workspace/qc/inspections/'.$inspection->id, [
            'grade' => 'A',
            'final_configuration' => ['cpu' => 'Intel Core i5', 'ram_mb' => 8192, 'storage_gb' => 256, 'os' => 'Windows 11'],
            'public_remarks' => 'Standalone QC completed by Technician.',
            'checks' => $checks,
        ])->assertOk();

        foreach (['serial', 'physical', 'display', 'system'] as $kind) {
            $this->postJson('/api/mobile/v1/workspace/qc/inspections/'.$inspection->id.'/evidence', [
                'kind' => $kind,
                'customer_visible' => true,
                'file' => UploadedFile::fake()->image($kind.'.jpg', 800, 600),
            ])->assertCreated();
        }

        $this->postJson('/api/mobile/v1/workspace/qc/inspections/'.$inspection->id.'/complete')
            ->assertOk()->assertJsonPath('certificate.label_ready', true);

        return $inspection->fresh()->certificate()->firstOrFail();
    }

    private function finish(QcInspection $inspection): QcCertificate
    {
        $service = app(QcInspectionService::class);
        $configuration = ['cpu' => 'Intel Core i5', 'ram_mb' => 8192, 'storage_gb' => 256, 'os' => 'Windows 11'];
        $service->update($inspection, ['grade' => 'A', 'final_configuration' => $configuration], $this->owner);
        $checks = $inspection->checks()->get()->where('applicable', true)->mapWithKeys(fn ($check): array => [$check->check_key => ['result' => 'pass'] + ($check->definition['measurement'] ? ['measurement' => $check->check_key === 'temperature' ? 70 : 90] : [])])->all();
        $service->update($inspection, ['checks' => $checks], $this->owner);
        foreach (['serial', 'physical', 'display', 'system'] as $kind) {
            app(QcEvidenceService::class)->upload($inspection, UploadedFile::fake()->image($kind.'.jpg', 800, 600), $kind, true, $this->owner);
        }

        return $service->complete($inspection->fresh(), $this->owner);
    }

    private function reject(callable $operation, string $field): void
    {
        try {
            $operation();
            $this->fail('Expected validation rejection.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors(), json_encode($exception->errors()));
        }
    }

    /** @return array<string, mixed> */
    private function qcProgressStats(User $actor): array
    {
        $component = Livewire::actingAs($actor)->test(QcProgress::class);
        $method = new \ReflectionMethod(QcProgress::class, 'getCachedStats');
        $method->setAccessible(true);

        return collect($method->invoke($component->instance()))
            ->mapWithKeys(fn (Stat $stat): array => [$stat->getLabel() => $stat->getValue()])
            ->all();
    }
}
