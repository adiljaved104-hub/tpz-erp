<?php

namespace Tests\Feature\Reports;

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\WebSalesOrderData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\WebSalesChannel;
use App\Enums\WebSalesDeliveryType;
use App\Filament\Pages\Reports;
use App\Models\Employee;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationBalance;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\Team;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\AccessControlModuleRegistry;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\ReportAuthorization;
use App\Services\Orders\WebSalesService;
use App\Services\Reports\ReportCatalog;
use App\Services\Reports\ReportQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class EmployeeReportAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = $this->user(EmployeeRole::Owner);
    }

    public function test_report_permissions_are_individual_and_do_not_grant_operational_actions(): void
    {
        $staff = $this->user();
        $this->permission($staff, 'reports.current_inventory.view');
        $catalog = app(ReportCatalog::class);
        $this->assertArrayHasKey('current_inventory', $catalog->available($staff));
        $this->assertArrayNotHasKey('damaged_stock', $catalog->available($staff));
        $this->assertFalse($catalog->canExport($staff, 'current_inventory', 'csv'));
        $this->assertSame(['missing' => [], 'unknown' => [], 'duplicates' => []], app(AccessControlModuleRegistry::class)->reconcile());
        $this->assertCount(58, ReportAuthorization::definitions());
        $this->assertSame([], app(AccessControlModuleRegistry::class)->keyed()['report_current_inventory']['edit_keys']);
        $this->permission($staff, 'reports.current_inventory.view', false);
        $this->withToken($staff->createToken('Report denial QA')->plainTextToken)->getJson('/api/mobile/v1/workspace/reports/current_inventory')->assertForbidden();
    }

    public function test_own_inventory_never_discloses_physical_or_other_employee_quantities(): void
    {
        [$staff, $product, $inventory] = $this->inventory();
        $before = $inventory->fresh()->getAttributes();
        $report = app(ReportQueryService::class)->run($staff, 'current_inventory', []);
        $row = $report->rows->sole();
        $this->assertSame(3, (int) $row['available']);
        $this->assertSame(1, (int) $row['reserved']);
        $this->assertSame(2, (int) $row['sellable']);
        $this->assertSame(2.0, $report->summary['Sellable Units']);
        $this->assertArrayNotHasKey('damaged', $row);
        $this->assertArrayNotHasKey('average_cost', $row);
        $this->assertSame($before, $inventory->fresh()->getAttributes());
        $this->assertSame($product->sku, $row['sku']);
    }

    public function test_team_and_all_scopes_require_separate_grants_and_do_not_change_allocations(): void
    {
        [$staff, $product, $inventory] = $this->inventory();
        $team = Team::query()->create(['name' => 'Reports team', 'status' => true]);
        $staff->employee->update(['team_id' => $team->id]);
        $colleague = $this->user();
        $colleague->employee->update(['team_id' => $team->id]);
        $staff->refresh();
        $colleague->refresh();
        $this->assign($colleague, $product);
        $this->balance($colleague, $inventory, 4, 0);
        $admin = $this->user(EmployeeRole::Admin);
        $admin->employee->update(['team_id' => $team->id]);
        $admin->refresh();
        $other = Product::factory()->create(['name' => 'Team Admin Scoped Product']);
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $inventory->warehouse_id, 'available_quantity' => 99]);
        $this->permission($staff, 'reports.current_inventory.team');
        $report = app(ReportQueryService::class)->run($staff, 'current_inventory', ['responsibility_scope' => 'team']);
        $this->assertSame(7, (int) $report->rows->sole()['available']);
        $this->assertSame([], app(ReportQueryService::class)->filterOptions($staff, ['product'], 'Team Admin', null, 'current_inventory', ['responsibility_scope' => 'team'])['products']);
        $this->assign($admin, $other);
        $teamRows = app(ReportQueryService::class)->run($staff, 'current_inventory', ['responsibility_scope' => 'team'])->rows;
        $this->assertSame(2, $teamRows->count());
        $this->assertSame(0, (int) $teamRows->firstWhere('sku', $other->sku)['available']);
        $this->withToken($staff->createToken('Scope denial QA')->plainTextToken)->getJson('/api/mobile/v1/workspace/reports/current_inventory?responsibility_scope=all')->assertForbidden();
        $this->permission($staff, 'reports.current_inventory.all');
        $report = app(ReportQueryService::class)->run($staff, 'current_inventory', ['responsibility_scope' => 'all', 'product_id' => $product->id]);
        $this->assertSame(20, (int) $report->rows->sole()['available']);
        $this->assertSame(7, (int) InventoryAllocationBalance::query()->where('product_inventory_id', $inventory->id)->sum('allocated_quantity'));
    }

    public function test_ended_responsibility_hides_retained_allocations_and_successor_sees_existing_records(): void
    {
        [$staff, $product, $inventory, $assignment] = $this->inventory();
        $successor = $this->user();
        $this->permission($successor, 'reports.current_inventory.view');
        // Synthetic transition only; retain the predecessor's allocation ledger.
        $assignment->update(['status' => 'inactive', 'active_fingerprint' => null, 'ended_at' => now(), 'ended_by_user_id' => $this->owner->id]);
        $this->assign($successor, $product);
        $this->assertSame(0, app(ReportQueryService::class)->run($staff, 'current_inventory', [])->totalRows);
        $report = app(ReportQueryService::class)->run($successor, 'current_inventory', []);
        $this->assertSame($product->sku, $report->rows->sole()['sku']);
        $this->assertSame(0, (int) $report->rows->sole()['available']);
        $this->assertSame(3, (int) InventoryAllocationBalance::query()->where('product_inventory_id', $inventory->id)->sum('allocated_quantity'));
    }

    public function test_manipulated_filters_and_search_cannot_reveal_other_products(): void
    {
        [$staff, $product] = $this->inventory();
        $other = Product::factory()->create(['name' => 'Confidential Other Product']);
        ProductInventory::factory()->create(['product_id' => $other->id]);
        $queries = app(ReportQueryService::class);
        $this->assertSame(0, $queries->run($staff, 'current_inventory', ['product_id' => $other->id])->totalRows);
        $options = $queries->filterOptions($staff, ['product'], 'Confidential', $other->id, 'current_inventory');
        $this->assertSame([], $options['products']);
        $this->assertSame([$product->id], array_keys($queries->filterOptions($staff, ['product'], '', $product->id, 'current_inventory')['products']));
    }

    public function test_web_and_mobile_reports_and_exports_share_scope_and_financial_redaction(): void
    {
        [$staff, $product] = $this->inventory();
        $this->permission($staff, 'reports.current_inventory.export');
        $token = $staff->createToken('Report QA')->plainTextToken;
        $response = $this->withToken($token)->getJson('/api/mobile/v1/workspace/reports/current_inventory')->assertOk();
        $response->assertJsonPath('data.rows.0.sku', $product->sku)->assertJsonPath('data.rows.0.available', '3');
        $this->assertArrayNotHasKey('average_cost', $response->json('data.rows.0'));
        Livewire::actingAs($staff)->withQueryParams(['report' => 'current_inventory'])->test(Reports::class)
            ->assertSee('Employee Allocated Units')->assertSee($product->sku);
        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $this->actingAs($staff)->get(route('reports.export', ['report' => 'current_inventory', 'format' => $format]))->assertOk();
            $this->actingAs($staff)->get(route('reports.export', ['report' => 'current_inventory', 'format' => $format, 'responsibility_scope' => 'all']))->assertForbidden();
        }
    }

    public function test_non_owner_web_sales_report_grant_does_not_require_dashboard_access_or_bypass_financial_permissions(): void
    {
        [$staff, $product] = $this->inventory();
        $order = app(WebSalesService::class)->createConfirmed(new WebSalesOrderData(
            'Synthetic report customer', '+971 50 000 0000', WebSalesChannel::Website,
            WebSalesDeliveryType::Courier, 'Synthetic Courier', 'REPORT-QA',
            [new OrderItemData($product->id, 1, '1500.00')], (string) Str::uuid(),
        ), $this->owner);
        $this->permission($staff, 'reports.web_sales.view');
        $this->permission($staff, 'web_sales.dashboard', false);
        foreach (['web_sales.orders', 'web_sales.performance', 'web_sales.by_employee', 'web_sales.by_channel'] as $key) {
            $report = app(ReportQueryService::class)->run($staff, $key, []);
            $this->assertNotContains('cogs', array_column($report->columns, 'key'));
            foreach ($report->rows as $row) {
                $this->assertArrayNotHasKey('cogs', $row);
                $this->assertArrayNotHasKey('gross_profit', $row);
            }
        }
        $this->assertSame($order->reference, app(ReportQueryService::class)->run($staff, 'web_sales.orders', [])->rows->sole()['reference']);
        $this->permission($staff, 'reports.financial.revenue', false);
        $report = app(ReportQueryService::class)->run($staff, 'web_sales.orders', []);
        $this->assertArrayNotHasKey('revenue', $report->rows->sole());
        $this->assertArrayNotHasKey('Revenue', $report->summary);
    }

    public function test_inactive_employee_and_explicit_report_deny_remain_effective(): void
    {
        [$staff] = $this->inventory();
        $this->permission($staff, 'reports.current_inventory.export');
        $this->permission($staff, 'reports.current_inventory.view', false);
        $this->actingAs($staff)->get(route('reports.export', ['report' => 'current_inventory', 'format' => 'csv']))->assertForbidden();
        $staff->employee->update(['status' => false]);
        $staff->refresh();
        $this->assertSame([], app(ReportCatalog::class)->available($staff));
    }

    public function test_owner_access_is_preserved_and_new_report_view_does_not_grant_financial_data(): void
    {
        $admin = $this->user(EmployeeRole::Admin);
        $this->permission($admin, 'reports.current_inventory.view', false);
        $this->assertArrayNotHasKey('current_inventory', app(ReportCatalog::class)->available($admin));
        $this->assertArrayHasKey('current_inventory', app(ReportCatalog::class)->available($this->owner));
        $this->assertTrue(app(ReportCatalog::class)->canExport($this->owner, 'current_inventory', 'pdf'));
    }

    public function test_each_requested_report_family_can_be_granted_without_financial_or_action_permissions(): void
    {
        $staff = $this->user();
        $before = DB::table('stock_movements')->count();
        foreach (array_keys(ReportAuthorization::REPORTS) as $family) {
            $this->permission($staff, 'reports.'.$family.'.view');
            $key = $family === 'web_sales' ? 'web_sales.orders' : $family;
            $result = app(ReportQueryService::class)->run($staff, $key, []);
            $this->assertSame($key, $result->key);
            if ($family === 'current_inventory') {
                $this->assertFalse(app(ReportCatalog::class)->canExport($staff, $key));
            }
        }
        $this->assertFalse(app(InventoryAuthorization::class)->allows($staff, InventoryPermission::ManageAllocations));
        $this->assertSame($before, DB::table('stock_movements')->count());
    }

    public function test_admin_explicit_own_scope_does_not_import_the_role_bypass(): void
    {
        $admin = $this->user(EmployeeRole::Admin);
        $product = Product::factory()->create();
        ProductInventory::factory()->create(['product_id' => $product->id]);
        $report = app(ReportQueryService::class)->run($admin, 'current_inventory', ['responsibility_scope' => 'own']);
        $this->assertSame(0, $report->totalRows);
        $this->permission($admin, 'reports.current_inventory.all', false);
        $this->assertSame(0, app(ReportQueryService::class)->run($admin, 'current_inventory', [])->totalRows);
        $this->assign($admin, $product);
        $this->assertSame(1, app(ReportQueryService::class)->run($admin, 'current_inventory', [])->totalRows);
    }

    public function test_report_scope_rejects_a_mismatched_warehouse_and_future_assignment(): void
    {
        [$staff, $product, $inventory, $assignment] = $this->inventory();
        $warehouse = Warehouse::factory()->create();
        DB::table('responsibility_assignment_warehouses')->insert(['assignment_id' => $assignment->id, 'warehouse_id' => $warehouse->id]);
        $this->assertSame(0, app(ReportQueryService::class)->run($staff, 'current_inventory', [])->totalRows);
        $future = ResponsibilityAssignment::factory()->create(['employee_id' => $staff->employee->id, 'assigned_by_user_id' => $this->owner->id, 'effective_at' => now()->addDay()]);
        DB::table('responsibility_assignment_products')->insert(['assignment_id' => $future->id, 'product_id' => $product->id]);
        $this->assertSame(0, app(ReportQueryService::class)->run($staff, 'current_inventory', [])->totalRows);
        $this->assertSame(20, $inventory->fresh()->available_quantity);
    }

    public function test_mixed_product_orders_require_complete_responsibility_coverage(): void
    {
        [$staff, $product, $inventory] = $this->inventory();
        $other = Product::factory()->create();
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $inventory->warehouse_id, 'available_quantity' => 20]);
        $order = app(WebSalesService::class)->createConfirmed(new WebSalesOrderData(
            'Synthetic mixed customer', '+971 50 000 0000', WebSalesChannel::Website,
            WebSalesDeliveryType::Courier, 'Synthetic Courier', 'REPORT-MIXED',
            [new OrderItemData($product->id, 1, '1500.00'), new OrderItemData($other->id, 1, '1500.00')], (string) Str::uuid(),
        ), $this->owner);
        $this->permission($staff, 'reports.web_sales.view');
        $this->assertSame(0, app(ReportQueryService::class)->run($staff, 'web_sales.orders', [])->totalRows);
        $this->assign($staff, $other);
        $this->assertSame($order->reference, app(ReportQueryService::class)->run($staff, 'web_sales.orders', [])->rows->sole()['reference']);
    }

    public function test_refund_report_grant_cannot_bypass_source_financial_permission_or_leak_mobile_summaries(): void
    {
        [$staff, $product, $inventory] = $this->inventory();
        $service = app(WebSalesService::class);
        $order = $service->createConfirmed(new WebSalesOrderData(
            'Synthetic refund customer', '+971 50 000 0000', WebSalesChannel::Website,
            WebSalesDeliveryType::Courier, 'Synthetic Courier', 'REPORT-REFUND',
            [new OrderItemData($product->id, 1, '1500.00')], (string) Str::uuid(),
        ), $this->owner);
        $order = $service->ship($order, (string) Str::uuid(), $this->owner);
        $item = $order->items()->sole();
        $returnId = DB::table('customer_returns')->insertGetId([
            'reference' => 'REPORT-RETURN-'.Str::uuid(), 'order_id' => $order->id,
            'fulfillment_warehouse_id' => $inventory->warehouse_id, 'receiving_warehouse_id' => $inventory->warehouse_id,
            'reported_at' => now(), 'created_by_user_id' => $this->owner->id, 'status' => 'draft',
            'return_source' => 'manual', 'idempotency_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('customer_return_items')->insert([
            'customer_return_id' => $returnId, 'order_item_id' => $item->id, 'order_fulfillment_item_id' => $item->fulfillmentItem->id,
            'product_id' => $product->id, 'sku_snapshot' => $product->sku, 'product_name_snapshot' => $product->name,
            'fulfilled_quantity_snapshot' => 1, 'return_quantity' => 1, 'inventory_unit_cost' => '100.0000',
            'return_reason' => 'other', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('customer_return_refunds')->insert([
            'customer_return_id' => $returnId, 'return_type' => 'customer_return', 'status' => 'refunded',
            'refund_amount' => '1499.99', 'refund_date' => today()->toDateString(), 'currency' => 'AED',
            'recorded_by_user_id' => $this->owner->id, 'idempotency_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->permission($staff, 'reports.refund_exposure.view');
        $this->permission($staff, 'reports.financial.refund_amounts');
        $this->permission($staff, 'return.view_refund_amount', false);
        $before = $inventory->fresh()->getAttributes();
        $report = app(ReportQueryService::class)->run($staff, 'refund_exposure', []);
        $this->assertSame(1, $report->totalRows);
        $this->assertArrayNotHasKey('refund_amount', $report->rows->sole());
        $this->assertArrayNotHasKey('Refund Amount', $report->summary);
        $response = $this->withToken($staff->createToken('Refund QA')->plainTextToken)->getJson('/api/mobile/v1/workspace/reports/refund_exposure')->assertOk();
        $this->assertStringNotContainsString('1499.99', $response->getContent());
        $this->assertSame($before, $inventory->fresh()->getAttributes());
        $this->permission($staff, 'return.view_refund_amount');
        $this->assertSame(1499.99, app(ReportQueryService::class)->run($staff, 'refund_exposure', [])->summary['Refund Amount']);
    }

    private function inventory(): array
    {
        $staff = $this->user();
        $product = Product::factory()->create();
        $inventory = ProductInventory::factory()->create([
            'product_id' => $product->id, 'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
            'available_quantity' => 20, 'reserved_quantity' => 0, 'average_cost' => '9876.0000',
        ]);
        $assignment = $this->assign($staff, $product);
        $this->balance($staff, $inventory, 3, 1);
        $this->permission($staff, 'reports.current_inventory.view');

        return [$staff, $product, $inventory, $assignment];
    }

    private function assign(User $user, Product $product): ResponsibilityAssignment
    {
        $assignment = ResponsibilityAssignment::factory()->create(['employee_id' => $user->employee->id, 'assigned_by_user_id' => $this->owner->id]);
        DB::table('responsibility_assignment_products')->insert(['assignment_id' => $assignment->id, 'product_id' => $product->id]);

        return $assignment;
    }

    private function balance(User $user, ProductInventory $inventory, int $allocated, int $reserved): void
    {
        $account = InventoryAllocationAccount::query()->create(['identity_key' => 'employee:'.$user->employee->id, 'type' => 'employee', 'employee_id' => $user->employee->id, 'name' => $user->name, 'status' => true]);
        InventoryAllocationBalance::query()->create(['account_id' => $account->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => $allocated, 'reserved_quantity' => $reserved]);
    }

    private function permission(User $user, string $key, bool $allow = true): void
    {
        app(EmployeePermissionOverrideService::class)->change($user->employee, $key, $allow ? EmployeePermissionEffect::Allow : EmployeePermissionEffect::Deny, 'Synthetic report authorization QA', $this->owner);
    }

    private function user(EmployeeRole $role = EmployeeRole::Staff): User
    {
        $user = User::factory()->create(['email' => Str::uuid().'@techpointzone.com']);
        Employee::factory()->for($user)->role($role)->create(['email' => $user->email, 'status' => true]);

        return $user->refresh();
    }
}
