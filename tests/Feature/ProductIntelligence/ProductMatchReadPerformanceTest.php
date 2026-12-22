<?php

namespace Tests\Feature\ProductIntelligence;

use App\Contracts\ProductQueryInterpreterInterface;
use App\DTOs\ProductIntelligence\ParsedProductQuery;
use App\DTOs\ProductIntelligence\ProductMatchRequest;
use App\Enums\EmployeeRole;
use App\Enums\ProductMatchContext;
use App\Models\Employee;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ProductIntelligence\ProductMatchService;
use App\Services\Products\OperationalProductDisplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductMatchReadPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public static function catalogSizes(): array
    {
        return [[25, 10], [150, 10], [25, 1], [25, 99]];
    }

    #[DataProvider('catalogSizes')]
    public function test_only_returned_operational_results_are_formatted_without_redundant_configuration_parsing(int $count, int $limit): void
    {
        $owner = User::factory()->create(['email' => 'read-performance-owner@techpointzone.com']);
        Employee::factory()->for($owner)->role(EmployeeRole::Owner)->create(['email' => $owner->email]);
        $owner->refresh();
        $warehouse = Warehouse::factory()->create();
        $products = Product::factory()->count($count)->sequence(fn ($sequence) => [
            'sku' => sprintf('B9-READ-%03d', $sequence->index),
            'name' => sprintf('HP Laptop Model %03d Core i5 16GB 512GB SSD', $sequence->index),
            'model' => 'Model X', 'processor_class' => 'Core i5', 'ram' => '16GB', 'storage' => '512GB SSD',
        ])->create();
        foreach ($products as $product) {
            ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id,
                'available_quantity' => 3, 'reserved_quantity' => 1, 'average_cost' => '120.0000']);
        }
        $formatter = new class(new OperationalProductDisplay)
        {
            public array $ids = [];

            public function __construct(private OperationalProductDisplay $real) {}

            public function format(Product $product): array
            {
                $this->ids[] = $product->id;

                return $this->real->format($product);
            }
        };
        $interpreter = new class(app(ProductQueryInterpreterInterface::class)) implements ProductQueryInterpreterInterface
        {
            public int $calls = 0;

            public function __construct(private ProductQueryInterpreterInterface $real) {}

            public function interpret(string $query, array $attributes = [], array $knownBrands = []): ParsedProductQuery
            {
                $this->calls++;

                return $this->real->interpret($query, $attributes, $knownBrands);
            }
        };
        $this->app->instance(OperationalProductDisplay::class, $formatter);
        $this->app->instance(ProductQueryInterpreterInterface::class, $interpreter);
        $before = DB::table('product_inventories')->orderBy('id')->get(['id', 'product_id', 'available_quantity', 'reserved_quantity', 'average_cost'])->toJson();
        $service = app(ProductMatchService::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $started = hrtime(true);
        $results = $service->match(new ProductMatchRequest(
            query: 'HP Laptop', context: ProductMatchContext::Purchase, user: $owner,
            warehouseId: $warehouse->id, limit: $limit, includeOperationalMetadata: true,
        ));
        $elapsed = (hrtime(true) - $started) / 1_000_000;
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $fingerprint = hash('sha256', json_encode($results->map(fn ($result) => [get_object_vars($result), $result->compactLabel()])->all(), JSON_THROW_ON_ERROR));
        fwrite(STDOUT, 'B9_READ_MEASUREMENT='.json_encode([
            'catalog_size' => $count, 'requested_limit' => $limit, 'returned' => $results->count(), 'format_calls' => count($formatter->ids),
            'interpreter_calls' => $interpreter->calls, 'query_count' => count($queries),
            'sql_ms' => array_sum(array_column($queries, 'time')), 'elapsed_ms' => round($elapsed, 3), 'result_fingerprint' => $fingerprint,
        ], JSON_THROW_ON_ERROR).PHP_EOL);

        $this->assertCount(min($count, max(1, min($limit, 30))), $results);
        $this->assertSame($before, DB::table('product_inventories')->orderBy('id')->get(['id', 'product_id', 'available_quantity', 'reserved_quantity', 'average_cost'])->toJson());
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertEqualsCanonicalizing($results->pluck('productId')->all(), $formatter->ids);
        $this->assertSame($count + 1, $interpreter->calls);
        $this->assertLessThanOrEqual(12, count($queries));
        foreach ($results as $result) {
            $expected = implode("\n", array_filter(array_intersect_key((new OperationalProductDisplay)->format($products->find($result->productId)), array_flip(['heading', 'specifications', 'details', 'identifiers']))));
            $this->assertSame($expected, $result->operationalLabel);
            $this->assertStringContainsString(' · ', $result->compactLabel());
        }
    }
}
