<?php

namespace Tests\Unit\Products;

use App\Models\Product;
use App\Services\Products\OperationalProductDisplay;
use App\Services\Products\ProductTitleSpecifications;
use PHPUnit\Framework\TestCase;

class CategoryProductDisplayTest extends TestCase
{
    public function test_every_visible_owner_main_title_has_a_safe_actual_display(): void
    {
        $fixtures = require dirname(__DIR__, 2).'/Fixtures/Products/owner-main-display-titles.php';
        $this->assertCount(29, $fixtures);
        foreach ($fixtures as $sku => [$title, $category, $model, $facts]) {
            $product = new Product(['sku' => $sku, 'name' => $title, 'category' => $category, 'model' => $model]);
            $before = $product->getAttributes();
            $display = (new OperationalProductDisplay)->format($product);
            $this->assertSame($before, $product->getAttributes());
            $this->assertSame($title, $display['original']);
            if ($sku === 'TPZ-000027') {
                $this->assertTrue($display['fallback']);
                $this->assertContains('ram', $display['conflicts']);
                $this->assertSame($title, $display['heading']);
                $this->assertNotSame('1GB RAM', $display['extracted']['ram'] ?? null);

                continue;
            }
            $this->assertFalse($display['fallback'], $sku.' '.json_encode($display));
            $compact = implode(' | ', array_intersect_key($display, array_flip(['heading', 'specifications', 'details', 'identifiers'])));
            foreach ($facts as $fact) {
                // Casing and unit spacing are intentionally normalized, while
                // the literal capacities/models/identifiers must be retained.
                $fact = str_replace(['1TBSSD', '16GB Memory RAM'], ['1TB SSD', '16GB RAM'], $fact);
                $this->assertStringContainsString(mb_strtolower($fact), mb_strtolower($compact), $sku.' '.json_encode($display));
            }
            if ($category === 'Monitors') {
                $this->assertSame('monitor', $display['profile']);
                foreach (['processor', 'ram', 'storage', 'graphics'] as $irrelevant) {
                    $this->assertNotContains($irrelevant, $display['missing']);
                }
                $this->assertArrayNotHasKey('graphics', $display['extracted']);
            }
        }
    }

    public function test_profiles_allow_optional_missing_specs_but_never_ambiguous_memory(): void
    {
        foreach ([
            ['Gaming laptops', 'ASUS ROG G16 Core i9-14900HX 32GB RAM', 'gaming_laptop'],
            ['Laptops', 'Dell Latitude 5310 Core i5-10310U', 'laptop'],
            ['Apple MacBooks', 'Apple MacBook Air M4 16GB RAM', 'apple_mac'],
            ['Desktops', 'Dell OptiPlex 7010 Core i5-13500 16GB RAM', 'desktop'],
            ['Gaming Desktops', 'Lenovo Legion Tower Ryzen 7 7700 32GB RAM', 'gaming_desktop'],
            ['All-in-One', 'Lenovo IdeaCentre AIO Core i5-13400 24 inch FHD', 'all_in_one'],
            ['Monitors', 'Dell P2725H 27 inches Full HD 100Hz IPS', 'monitor'],
        ] as [$category, $title, $profile]) {
            $display = (new OperationalProductDisplay)->format(new Product(['name' => $title, 'category' => $category]));
            $this->assertFalse($display['fallback'], json_encode($display));
            $this->assertSame($profile, $display['profile']);
        }
        foreach (['16*1GB RAM', '8×2 32GB RAM', '16GB RAM or 32GB RAM'] as $memory) {
            $title = 'Dell Latitude 5310 Core i5-10310U '.$memory.' 512GB SSD';
            $display = (new OperationalProductDisplay)->format(new Product(['name' => $title, 'category' => 'Laptops']));
            $this->assertTrue($display['fallback'], json_encode($display));
            $this->assertSame($title, $display['heading']);
        }
    }

    public function test_module_totals_and_capacity_only_configurations_are_read_only(): void
    {
        foreach (['8GB/512GB' => ['8GB RAM', '512GB'], '16GB 512GB' => ['16GB RAM', '512GB'],
            '16/1TB' => ['16GB RAM', '1TB'], '16GB x 1/512' => ['16GB RAM', '512GB'],
            '1×16GB RAM' => ['16GB RAM', ''], '2×8GB RAM' => ['16GB RAM', ''],
            '8×2 16GB RAM' => ['16GB RAM', '']] as $configuration => [$ram, $storage]) {
            $values = (new ProductTitleSpecifications)->extract('Dell Latitude 5310 Core i5-10310U '.$configuration)['values'];
            $this->assertSame($ram, $values['ram']);
            $this->assertSame($storage, $values['storage'] ?? '');
        }
    }

    public function test_identifiers_keep_ean_labels_and_checksum_validation(): void
    {
        foreach (['MGDR4LL/A', 'MWUF3B/A'] as $part) {
            $display = (new OperationalProductDisplay)->format(new Product(['name' => 'Apple MacBook Pro M4 16GB RAM 1TB SSD (Model: '.$part.')']));
            $this->assertStringContainsString('P/N: '.$part, $display['identifiers']);
        }
        $display = (new OperationalProductDisplay)->format(new Product(['name' => 'Acer Aspire Lite Core i3-1305U 8GB/512GB, EAN: 4711474606433', 'category' => 'Laptops']));
        $this->assertStringContainsString('EAN: 4711474606433', $display['identifiers']);
        $this->assertStringNotContainsString('UPC: 4711474606433', $display['identifiers']);
        $invalid = (new ProductTitleSpecifications)->extract('Dell Latitude 5310 Core i5 8GB RAM EAN: 4711474606434');
        $this->assertArrayNotHasKey('ean', $invalid['values']);
        $this->assertContains('ean', $invalid['ambiguous']);
    }

    public function test_new_cpu_families_are_normalized_without_inventing_model_suffixes(): void
    {
        foreach (['intel core 3' => 'Core 3', 'Intel Core 5 120u' => 'Core 5 120U', 'Intel Core 7' => 'Core 7',
            'Intel Core™ Ultra 5 225U' => 'Core Ultra 5 225U', 'Core Ultra 7-155U' => 'Core Ultra 7 155U',
            'Core Ultra 9' => 'Core Ultra 9', 'Snapdragon X' => 'Snapdragon X',
            'Snapdragon X Plus' => 'Snapdragon X Plus', 'Snapdragon X Elite' => 'Snapdragon X Elite',
            'Snapdragon X X1-26-100' => 'Snapdragon X X1-26-100', 'AMD Ryzen AI 9 HX370' => 'Ryzen AI 9 HX370'] as $cpu => $expected) {
            $display = (new OperationalProductDisplay)->format(new Product([
                'name' => 'Sample Laptop Model '.$cpu.' 16GB RAM 512GB SSD', 'category' => 'Laptops',
            ]));
            $this->assertFalse($display['fallback']);
            $this->assertSame($expected, $display['extracted']['processor_model']);
            $this->assertStringContainsString($expected, $display['specifications']);
        }
    }

    public function test_explicit_monitor_features_and_postfix_ram_types_are_not_lost(): void
    {
        $fixtures = require dirname(__DIR__, 2).'/Fixtures/Products/owner-main-display-titles.php';
        foreach (['TPZ-000042' => ['99% sRGB', '4x USB'], 'TPZ-000044' => ['300 nits', 'Anti-Glare', 'Eye Ease'],
            'TPZ-000048' => ['95% DCI-P3', 'Integrated Speakers', '3000:1 Contrast Ratio']] as $sku => $features) {
            $display = (new OperationalProductDisplay)->format(new Product(['name' => $fixtures[$sku][0], 'category' => 'Monitors']));
            foreach ($features as $feature) {
                $this->assertStringContainsString($feature, $display['details']);
            }
        }
        $display = (new OperationalProductDisplay)->format(new Product(['name' => $fixtures['TPZ-000036'][0], 'category' => 'Laptops']));
        $this->assertStringContainsString('16GB RAM DDR4', $display['specifications']);
    }
}
