<?php

use App\Actions\Orders\SaveAsShippedOrder;
use App\Actions\Returns\CreateCustomerReturn;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Returns\CreateCustomerReturnData;
use App\Enums\EmployeeRole;
use App\Models\Employee;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductInventory;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CompanyEmailPolicyService;
use App\Services\DefaultWarehouseService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Qc\QcInspectionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;

// Explicit, synthetic local visual fixtures. Never run against an operational database.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app->make('db')->connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'tpz_b7_workspace_qa_test'
    || (int) $db->getConfig('port') !== 33391
    || ! in_array($db->getConfig('host'), ['127.0.0.1', 'localhost'], true)
    || ! getenv('B7_PREVIEW_PASSWORD')) {
    throw new RuntimeException('Preview requires the isolated local B7 test database and an ephemeral preview password.');
}

$previewEmail = 'b7-synthetic-preview@'.app(CompanyEmailPolicyService::class)->allowedDomain();
$existing = User::query()->where('name', 'B7 Synthetic Preview')
    ->whereIn('email', ['b7-preview@example.test', $previewEmail])->first();
if ($existing) {
    // Fixture-only normalization to the existing authentication policy; do not
    // weaken company-domain rules or change any authentication configuration.
    $db->transaction(function () use ($existing, $previewEmail): void {
        $existing->update(['email' => $previewEmail]);
        $existing->employee->update(['email' => $previewEmail]);
    });
    echo "B7_SYNTHETIC_PREVIEW=ALREADY_PREPARED\n";
    exit(0);
}

$db->transaction(function () use ($previewEmail): void {
    $user = User::factory()->create([
        'name' => 'B7 Synthetic Preview', 'email' => $previewEmail,
        'password' => Hash::make(getenv('B7_PREVIEW_PASSWORD')),
    ]);
    $employee = Employee::factory()->for($user)->role(EmployeeRole::Owner)->create([
        'name' => 'B7 Synthetic Preview', 'email' => $user->email,
    ]);
    app(NavigationPreferenceService::class)->setWorkspaceMode($user, true);
    $warehouse = app(DefaultWarehouseService::class)->operationalDefault();
    $brand = ProductBrand::factory()->create(['name' => 'ASUS', 'normalized_name' => 'asus']);
    $category = ProductCategory::factory()->create(['name' => 'Laptop', 'normalized_name' => 'laptop']);
    $product = Product::factory()->create([
        'sku' => 'B7-SYNTHETIC-001', 'name' => 'B7 Synthetic ASUS ROG Strix G16 G614 Core i9 14th Gen 32GB 1TB RTX 4070',
        'brand_id' => $brand->id, 'brand' => $brand->name, 'category_id' => $category->id, 'category' => $category->name,
        'model' => 'ROG Strix G16 G614', 'processor_model' => 'Core i9', 'processor_generation' => '14th Gen',
        'ram' => '32GB', 'storage' => '1TB SSD', 'graphics' => 'RTX 4070 8GB', 'screen_size' => '16″ QHD',
        'touch_screen' => false, 'color' => 'Gray', 'condition' => 'new',
        'manufacturer_part_number' => 'B7-DEMO-PN-NOT-FOR-SALE', 'upc' => '000000000001',
    ]);
    ProductInventory::factory()->create([
        'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
        'available_quantity' => 10, 'reserved_quantity' => 0, 'average_cost' => '100.0000',
    ]);
    $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
        $warehouse->id, null, 'B7-SYNTHETIC-ORDER', today()->toDateString(), $employee->id,
        'Synthetic local visual QA only', [new OrderItemData($product->id, 1, '105.00')], (string) str()->uuid(),
    ), $user)->load('fulfillment.items');
    app(CreateCustomerReturn::class)->handle(new CreateCustomerReturnData(
        $order->id, $warehouse->id, [['order_fulfillment_item_id' => $order->fulfillment->items->sole()->id,
            'quantity' => 1, 'return_reason' => 'other']], (string) str()->uuid(),
    ), $user);
    app(QcInspectionService::class)->start([
        'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
        'serial' => 'B7-SYNTHETIC-QC-DEVICE', 'features' => [], 'idempotency_key' => (string) str()->uuid(),
    ], $user);
    Supplier::factory()->create(['name' => 'B7 Synthetic Supplier']);
});
echo "B7_SYNTHETIC_PREVIEW=READY\n";
