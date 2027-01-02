<?php

use App\Actions\Orders\SaveAsShippedOrder;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Returns\CreateCustomerReturnData;
use App\Enums\EmployeeRole;
use App\Exceptions\CustomerReturnException;
use App\Exceptions\ReturnRefundException;
use App\Models\CustomerReturn;
use App\Models\Employee;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Returns\CustomerReturnService;
use App\Services\Returns\ReturnRefundService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'tpz_responsibility_b1_223_test'
    || ! function_exists('pcntl_fork')) {
    throw new RuntimeException('Concurrency probe requires the disposable responsibility MySQL database and pcntl.');
}

// Runs after rollback-only PHPUnit suites, in an ephemeral CI database only.
foreach ([[true, false], [false, false], [true, true], [false, true]] as [$sameKey,$financial]) {
    $owner = User::factory()->create(['email' => 'race-'.Str::uuid().'@techpointzone.com']);
    Employee::factory()->for($owner)->role(EmployeeRole::Owner)->create(['email' => $owner->email]);
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create(['status' => true]);
    ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 2, 'average_cost' => '100.0000']);
    $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
        $warehouse->id, null, null, now()->toDateString(), $owner->employee->id, null,
        [new OrderItemData($product->id, 1, '500.00')], (string) Str::uuid(),
    ), $owner)->load('fulfillment.items');
    $itemId = $order->fulfillment->items->sole()->id;
    $orderId = $order->id;
    $ownerId = $owner->id;
    $key = (string) Str::uuid();
    if ($financial) {
        $target = app(CustomerReturnService::class)->create(new CreateCustomerReturnData($orderId, $warehouse->id, [['order_fulfillment_item_id' => $itemId, 'quantity' => 1, 'return_reason' => 'other']], (string) Str::uuid()), $owner);
        app(ReturnRefundService::class)->post($target, $owner, ['kind' => 'approve', 'ceiling' => '400', 'basis' => 'Disposable paid return', 'date' => today()->toDateString(), 'key' => (string) Str::uuid()]);
    }
    $directory = sys_get_temp_dir().'/tpz-after-sales-'.Str::uuid();
    mkdir($directory, 0700);
    // Do not let children share a MySQL socket inherited from the parent.
    DB::disconnect();
    $children = [];
    for ($index = 0; $index < 2; $index++) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Cannot start concurrent return worker.');
        }
        if ($pid === 0) {
            try {
                DB::purge();
                $actor = User::query()->with('employee')->findOrFail($ownerId);
                $data = new CreateCustomerReturnData($orderId, $warehouse->id, [
                    ['order_fulfillment_item_id' => $itemId, 'quantity' => 1, 'return_reason' => 'other'],
                ], $sameKey ? $key : (string) Str::uuid());
                touch($directory.'/ready-'.$index);
                $deadline = microtime(true) + 15;
                while (! file_exists($directory.'/go')) {
                    if (microtime(true) > $deadline) {
                        throw new RuntimeException('Return race barrier timed out.');
                    }
                    usleep(10000);
                }
                if ($financial) {
                    $return = CustomerReturn::findOrFail($target->id);
                    app(ReturnRefundService::class)->post($return, $actor, ['kind' => 'external', 'verified' => true, 'amount' => '300', 'reference' => 'TX-'.$key.($sameKey ? '' : $index), 'date' => today()->toDateString(), 'key' => $sameKey ? $key : (string) Str::uuid()]);
                } else {
                    $return = app(CustomerReturnService::class)->create($data, $actor);
                }
                file_put_contents($directory.'/result-'.$index, json_encode(['id' => $return->id], JSON_THROW_ON_ERROR));
            } catch (CustomerReturnException|ReturnRefundException $exception) {
                file_put_contents($directory.'/result-'.$index, json_encode(['blocked' => $exception->getMessage()], JSON_THROW_ON_ERROR));
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception->getMessage().PHP_EOL);
                exit(1);
            }
            exit(0);
        }
        $children[] = $pid;
    }
    $deadline = microtime(true) + 15;
    while (! file_exists($directory.'/ready-0') || ! file_exists($directory.'/ready-1')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Workers did not become ready.');
        }
        usleep(10000);
    }
    touch($directory.'/go');
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        if (! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
            throw new RuntimeException('Concurrent return worker failed.');
        }
    }
    DB::purge();
    $results = array_map(fn ($index) => json_decode(file_get_contents($directory.'/result-'.$index), true, 512, JSON_THROW_ON_ERROR), [0, 1]);
    $ids = array_column($results, 'id');
    if (CustomerReturn::query()->where('order_id', $orderId)->count() !== 1
        || ($sameKey && (count($ids) !== 2 || $ids[0] !== $ids[1]))
        || (! $sameKey && count($ids) !== 1)) {
        throw new RuntimeException('Concurrent returns violated idempotency or the fulfilled quantity ceiling.');
    }
    if ($financial && (DB::table('return_refund_entries')->where('customer_return_id', $target->id)->where('kind', 'external')->count() !== 1 || $target->fresh()->refund?->refund_amount !== '300.00')) {
        throw new RuntimeException('Incorrect refund journal or balance.');
    }
    foreach (glob($directory.'/*') as $path) {
        unlink($path);
    }
    rmdir($directory);
    if ($financial) {
        echo 'Partial refund · ';
    }
    echo $sameKey ? "Concurrent identical key: PASS\n" : "Concurrent different keys / quantity ceiling: PASS\n";
}
