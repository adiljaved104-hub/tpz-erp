<?php

namespace Tests\Unit\Products;

use App\Models\Product;
use App\Services\Products\OperationalProductDisplay;
use PHPUnit\Framework\TestCase;

class ProductTitleSpecificationsTest extends TestCase
{
    /** Original titles transcribed from the Owner's supplied dry-run screenshot. */
    public function test_first_four_owner_products_use_descriptive_models_and_unsaved_extracted_specifications(): void
    {
        $fixtures = [
            ['TPZ-000001', 'FX608JMR', 'ASUS - TUF Gaming F16 FX608JMR 16" FHD+ 165Hz Gaming Laptop - Intel Core i7-14650HX - 32GB RAM - NVIDIA GeForce RTX 5060 - 1TB SSD - Jaeger Gray (90NR0NB1-M003N0)', 'TUF Gaming F16 FX608JMR', '32GB RAM', 'RTX 5060', '90NR0NB1-M003N0'],
            ['TPZ-000002', '197105942219', 'ASUS - TUF Gaming A14 FA401KM-DS74 14" 165Hz Gaming Laptop - Copilot+ PC - AMD Ryzen AI 7-350 16GB RAM - NVIDIA GeForce RTX 5060 - 1TB SSD - Win11 Home Jaeger Gray (197105942219) - (90NR0KG1-M000A0)', 'TUF Gaming A14 FA401KM-DS74', '16GB RAM', 'RTX 5060', '90NR0KG1-M000A0'],
            ['TPZ-000003', 'FA607NUQ-RL014', 'ASUS TUF A16 FA607NUQ-RL014 GAMING Ryzen 7 170, 16GB DDR5 RAM, 512GB SSD, 16” (WUXGA, FHD+) 144Hz, NVIDIA RTX 4050/6GB DDR6 Graphic, MECHA GREY, RGB BACKLIT KB, DOS, ENG KB, 90NR0QF3-M003E0, 199291419353', 'TUF A16 FA607NUQ-RL014', '16GB DDR5 RAM', 'RTX 4050/6GB', '90NR0QF3-M003E0'],
            ['TPZ-000004', '90NR0LB1-M000M0', 'ASUS ROG STRIX G16 (G615JMR-AS74) 14th Gen i7-14650HX, 16GB(8×2) RAM, 1TB SSD, 16" FHD+ 165Hz, NVIDIA RTX 5060/8GB (90NR0LB1-M000M0)', 'ROG STRIX G16 G615JMR-AS74', '16GB(8×2) RAM', 'RTX 5060/8GB', '90NR0LB1-M000M0'],
        ];
        foreach ($fixtures as [$sku, $model, $title, $heading, $ram, $gpu, $part]) {
            $product = new Product(['sku' => $sku, 'brand' => 'Asus', 'category' => 'Laptops', 'model' => $model, 'name' => $title]);
            $before = $product->getAttributes();
            $display = (new OperationalProductDisplay)->format($product);
            $this->assertFalse($display['fallback'], $sku.' '.json_encode($display));
            $this->assertStringContainsString($heading, $display['heading']);
            $this->assertStringNotContainsString('197105942219', $display['heading']);
            $this->assertStringNotContainsString('90NR0LB1-M000M0', $display['heading']);
            $this->assertStringContainsString($ram, $display['specifications']);
            $this->assertStringContainsString($gpu, $display['details']);
            $this->assertStringContainsString($part, $display['identifiers']);
            if ($sku === 'TPZ-000002' || $sku === 'TPZ-000003') {
                $this->assertStringContainsString($sku === 'TPZ-000002' ? 'UPC: 197105942219' : 'UPC: 199291419353', $display['identifiers']);
            }
            $this->assertSame('title', $display['sources']['ram']['source']);
            $this->assertSame($before, $product->getAttributes());
            $this->assertSame([], $product->getRelations());
        }
        $display = (new OperationalProductDisplay)->format(new Product(['name' => $fixtures[0][2]]));
        $this->assertSame('ASUS TUF Gaming F16 FX608JMR', $display['heading']);
        $this->assertSame('Core i7-14650HX (14th Gen) | 32GB RAM | 1TB SSD', $display['specifications']);
        $this->assertStringContainsString('Jaeger Gray', $display['details']);
        $this->assertSame('RTX 5060 | 16″ FHD+ 165Hz | Jaeger Gray', $display['details']);
        $this->assertSame('P/N: 90NR0NB1-M003N0', $display['identifiers']);
    }

    public function test_cpu_and_graphics_families_preserve_ram_vram_and_storage_separation(): void
    {
        foreach ([
            ['Intel Core Ultra 7 155H', 'Intel Arc Graphics'],
            ['AMD Ryzen 7 8845HS', 'AMD Radeon 780M'],
            ['AMD Ryzen AI 9 HX370', 'AMD Radeon RX 7600M 8GB GDDR6'],
            ['Apple M3 Pro', '18-core GPU'],
            ['Intel Core i5-12450H', 'NVIDIA GTX 1650 4GB GDDR5'],
            ['Intel Core i7-1355U', 'Intel Iris Xe Graphics'],
            ['Intel Core i3-N305', 'Intel UHD Graphics'],
        ] as [$cpu, $gpu]) {
            $title = 'Sample Verified Model '.$cpu.', '.$gpu.', 16GB DDR5 RAM, 512GB SSD + 1TB HDD, 15.6 inch QHD 144Hz Non-Touch Silver';
            $display = (new OperationalProductDisplay)->format(new Product(['name' => $title]));
            $this->assertFalse($display['fallback'], json_encode($display));
            $this->assertStringContainsString('16GB DDR5 RAM', $display['specifications']);
            $this->assertStringContainsString('512GB SSD', $display['specifications']);
            $this->assertStringContainsString('1TB HDD', $display['specifications']);
            $this->assertSame('title', $display['sources']['graphics']['source']);
            $this->assertStringContainsString('Non-Touch', $display['details']);
            $this->assertStringNotContainsString('8GB RAM', $display['specifications']);
        }
    }

    public function test_conflicts_missing_fields_and_identifier_only_models_keep_the_original_title(): void
    {
        foreach ([
            ['name' => 'Brand Laptop Intel Core i7-14650HX, 16GB RAM or 32GB RAM, 1TB SSD'],
            ['name' => 'Brand Laptop Intel Core i7-14650HX, 16GB(16×2) RAM, 1TB SSD'],
            ['name' => 'Brand Laptop Intel Core i7-14650HX, 16GB DDR5 RAM, 1TB SSD', 'ram' => '8GB DDR4'],
            ['name' => 'Brand Laptop Intel Core i7-14650HX 8GB RAM', 'model' => '198957281754'],
        ] as $attributes) {
            $display = (new OperationalProductDisplay)->format(new Product($attributes));
            $this->assertTrue($display['fallback']);
            $this->assertSame($attributes['name'], $display['heading']);
        }
    }

    public function test_owner_staging_examples_keep_screen_color_identifiers_and_renewed_configuration(): void
    {
        $fixtures = [
            ['TPZ-000062', 'Lenovo IdeaCentre AIO 24IRH9 *Desktop Computer, 23.8" FHD IPS 100Hz Display, Intel Core i3-1315U, 8GB DDR5 RAM, 512GB SSD, Intel UHD Graphics, ENG Keyboard & Mouse,WIN 11 HOME, Cloud Grey | F0HN00PGIN',
                'Lenovo IdeaCentre AIO 24IRH9', '8GB DDR5 RAM', 'Intel UHD Graphics | 23.8″ FHD IPS 100Hz | Cloud Grey', 'P/N: F0HN00PGIN'],
            ['TPZ-000058', 'Dell 14 Plus 2-in-1 Laptop, 14" FHD+ Touch Display, Intel Core Ultra 7 256V Processor, 16GB RAM, 1TB SSD, Intel Arc Graphics, English K/B, Win11, Ice Blue | DB04250',
                'Dell 14 Plus 2-in-1', '16GB RAM', 'Intel Arc Graphics | 14″ FHD+ | Touch | Ice Blue', 'P/N: DB04250'],
            ['TPZ-000059', 'Dell Latitude 5310 Ci5 10th 8/256 non touch Gray 2 slots',
                'Dell Latitude 5310', 'Core i5 (10th Gen) | 8GB RAM | 256GB', 'Non-Touch | Gray', ''],
        ];
        foreach ($fixtures as [$sku, $title, $heading, $specifications, $details, $identifiers]) {
            $product = new Product(['sku' => $sku, 'name' => $title]);
            $before = $product->getAttributes();
            $display = (new OperationalProductDisplay)->format($product);
            $this->assertFalse($display['fallback'], $sku.' '.json_encode($display));
            $this->assertSame($heading, $display['heading']);
            $this->assertStringContainsString($specifications, $display['specifications']);
            $this->assertSame($details, $display['details']);
            $this->assertSame($identifiers, $display['identifiers']);
            $this->assertSame($before, $product->getAttributes());
        }
    }

    public function test_compound_colors_and_renewed_shorthand_do_not_invent_storage_type_or_touch(): void
    {
        foreach (['Cloud Grey', 'Ice Blue', 'Jaeger Gray', 'Mecha Grey', 'Mineral Grey'] as $color) {
            $display = (new OperationalProductDisplay)->format(new Product([
                'name' => 'Dell Latitude 5310 Ci7 11th 16/512 non-touch '.$color,
            ]));
            $this->assertFalse($display['fallback']);
            $this->assertSame('Core i7 (11th Gen) | 16GB RAM | 512GB', $display['specifications']);
            $this->assertSame('Non-Touch | '.$color, $display['details']);
        }
        $display = (new OperationalProductDisplay)->format(new Product(['name' => 'Dell Latitude 5310 Ci3 12th 8/256 touchscreen']));
        $this->assertSame('Core i3 (12th Gen) | 8GB RAM | 256GB', $display['specifications']);
        $this->assertSame('Touch', $display['details']);
        foreach (['Camera Ci5 8/256', 'Dell Latitude 5310 Ci5 8/256/2026', 'Dell Latitude 5310 Ci5 8/256 or 16/512'] as $title) {
            $display = (new OperationalProductDisplay)->format(new Product(['name' => $title]));
            $this->assertTrue($display['fallback']);
            $this->assertSame($title, $display['heading']);
        }
    }

    public function test_internal_model_codes_do_not_conflict_with_commercial_names_or_discard_verified_attributes(): void
    {
        $attributes = ['name' => 'HP DemoBook 1 14-inch Business Laptop', 'brand' => 'HP', 'model' => 'DEMO-LT-001',
            'processor_model' => 'Intel Core i5', 'ram' => '8GB DDR4 3200', 'storage' => '256GB NVMe SSD',
            'graphics' => 'Integrated', 'screen_size' => '14 inch', 'color' => 'Black'];
        $product = new Product($attributes);
        $display = (new OperationalProductDisplay)->format($product);
        $this->assertFalse($display['fallback']);
        $this->assertSame([], $display['conflicts']);
        $this->assertSame('HP DemoBook 1', $display['heading']);
        $this->assertSame('Intel Core i5 | 8GB DDR4 3200 RAM | 256GB NVMe SSD', $display['specifications']);
        $this->assertSame('recorded', $display['sources']['ram']['source']);
        $this->assertSame('DEMO-LT-001', $product->model);
        $display = (new OperationalProductDisplay)->format(new Product([
            'name' => 'Microsoft Surface Laptop 5 Intel Core i5-1235U 16GB RAM 512GB SSD',
        ]));
        $this->assertSame('Microsoft Surface Laptop 5', $display['heading']);
    }

    public function test_contextual_identifiers_require_manufacturer_formats_or_explicit_labels(): void
    {
        foreach ([
            ['Lenovo ThinkPad T14 Ci5 11th 16/512 | 21HD00ABUS', '21HD00ABUS'],
            ['Dell Latitude 5310 Ci5 10th 8/256 | DP/N: 0ABC12', '0ABC12'],
            ['Dell Latitude 5310 Ci5 10th 8/256 | 5310', ''],
            ['Dell Latitude 5310 Ci5 10th 8/256 | RANDOM123', ''],
        ] as [$title, $part]) {
            $display = (new OperationalProductDisplay)->format(new Product(['name' => $title]));
            $this->assertSame($part === '' ? '' : 'P/N: '.$part, $display['identifiers']);
        }
    }

    public function test_apple_unified_memory_is_not_graphics_memory(): void
    {
        $display = (new OperationalProductDisplay)->format(new Product([
            'name' => 'Apple MacBook Pro M3 Pro 18GB Unified Memory 1TB SSD 18-core GPU 14 inch Space Black',
        ]));
        $this->assertFalse($display['fallback']);
        $this->assertStringContainsString('18GB Unified Memory', $display['specifications']);
        $this->assertStringContainsString('18-core GPU', $display['details']);
    }

    public function test_manual_override_and_historical_snapshots_do_not_become_title_metadata(): void
    {
        $title = 'Brand Laptop Model X Intel Core i7-14650HX, 16GB RAM, RTX 5060/8GB, 1TB SSD';
        $product = new Product(['name' => $title, 'internal_display_title' => 'Owner-approved heading']);
        $before = $product->getAttributes();
        $this->assertSame('Owner-approved heading', (new OperationalProductDisplay)->format($product)['heading']);
        $this->assertSame($before, $product->getAttributes());
        $historical = (new OperationalProductDisplay)->formatSnapshot([], $title);
        $this->assertSame($title, $historical['original']);
        $this->assertStringContainsString('16GB RAM', $historical['specifications']);
        $this->assertSame('title', $historical['sources']['ram']['source']);
        $this->assertStringNotContainsString('Owner-approved heading', $historical['heading']);
    }
}
