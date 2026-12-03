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
            ['TPZ-000004', '90NR0LB1-M000M0', 'ASUS ROG STRIX G16 (G615JMR-AS74) 14th Gen i7-14650HX, 16GB(8×2) RAM, 1TB SSD, 16" FHD+ 165Hz, NVIDIA RTX 5060/8GB (90NR0LB1-M000M0)', 'ROG STRIX G16 (G615JMR-AS74)', '16GB(8×2) RAM', 'RTX 5060/8GB', '90NR0LB1-M000M0'],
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
        $title = 'Brand Laptop Intel Core i7-14650HX, 16GB RAM, RTX 5060/8GB, 1TB SSD';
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
