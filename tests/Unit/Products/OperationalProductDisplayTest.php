<?php

namespace Tests\Unit\Products;

use App\Models\Product;
use App\Services\Products\OperationalProductDisplay;
use PHPUnit\Framework\TestCase;

class OperationalProductDisplayTest extends TestCase
{
    public function test_structured_display_preserves_original_and_unknown_values(): void
    {
        $product = new Product([
            'name' => 'Original marketplace listing title', 'brand' => 'ASUS',
            'model' => 'ROG Strix G16 G614', 'processor_model' => 'Core i9',
            'processor_generation' => '14th Gen', 'ram' => '32GB', 'storage' => '1TB SSD',
            'graphics' => 'RTX 4070 8GB', 'screen_size' => '16″ QHD',
            'touch_screen' => false, 'color' => 'Gray',
        ]);
        $before = $product->getAttributes();
        $display = (new OperationalProductDisplay)->format($product);
        $this->assertSame('ASUS ROG Strix G16 G614', $display['heading']);
        $this->assertSame('Core i9 14th Gen | 32GB RAM | 1TB SSD', $display['specifications']);
        $this->assertSame('RTX 4070 8GB | 16″ QHD | Non-Touch | Gray', $display['details']);
        $this->assertSame('', $display['identifiers']);
        $this->assertSame($before, $product->getAttributes());
        $this->assertSame([], $product->getRelations());
    }

    public function test_missing_specifications_fall_back_without_guessing(): void
    {
        $product = new Product(['name' => 'Apple MacBook Pro full original title']);
        $display = (new OperationalProductDisplay)->format($product);
        $this->assertSame($product->name, $display['heading']);
        $this->assertSame('', $display['specifications']);
        $this->assertSame('', $display['details']);
        $this->assertContains('touch_screen', $display['missing']);
    }

    public function test_existing_brand_and_generation_are_not_repeated(): void
    {
        $product = new Product([
            'brand' => 'Dell', 'model' => 'Dell Latitude 7420',
            'processor_model' => 'Core i7 11th Gen', 'processor_generation' => '11th Gen',
            'ram' => '32GB RAM',
        ]);
        $display = (new OperationalProductDisplay)->format($product);
        $this->assertSame('Dell Latitude 7420', $display['heading']);
        $this->assertSame('Core i7 11th Gen | 32GB RAM', $display['specifications']);
    }

    public function test_internal_override_and_identifiers_preserve_original_and_leading_zeroes(): void
    {
        $product = new Product([
            'name' => 'Original full name', 'internal_display_title' => 'Approved internal heading',
            'manufacturer_part_number' => 'MHWU4', 'upc' => '001234567890',
            'accounting_title_override' => 'Official invoice heading',
        ]);
        $display = (new OperationalProductDisplay)->format($product);
        $this->assertSame('Approved internal heading', $display['heading']);
        $this->assertSame('P/N: MHWU4 | UPC: 001234567890', $display['identifiers']);
        $this->assertSame('Original full name', $display['original']);
        $this->assertSame('Official invoice heading', $product->accounting_title_override);
    }

    public function test_title_extraction_is_review_only_and_reports_multiple_candidates(): void
    {
        $product = new Product(['name' => 'Laptop with 16GB RAM or 32GB RAM, 512GB SSD']);
        $formatter = new OperationalProductDisplay;
        $this->assertSame('', $formatter->format($product)['specifications']);
        $review = $formatter->review($product);
        $this->assertSame(['16GB', '32GB'], $review['suggestions']['ram']);
        $this->assertSame(['512GB SSD'], $review['suggestions']['storage']);
        $this->assertSame(['ram'], $review['ambiguous']);
        $this->assertNull($product->ram);
    }

    public function test_snapshot_fallback_never_invents_a_model_or_repeats_specs_in_the_original_title(): void
    {
        $formatter = new OperationalProductDisplay;
        $display = $formatter->formatSnapshot(['ram' => '16GB', 'touch_screen' => 'No'], 'Historical model 16GB RAM');
        $this->assertSame('Historical model 16GB RAM', $display['heading']);
        $this->assertSame('', $display['specifications']);
        $this->assertSame('', $display['details']);
        $this->assertContains('touch_screen', $display['missing']);
        $snapshot = ['brand' => 'Apple', 'model' => 'MacBook Pro', 'ram' => '16GB', 'storage' => '1TB SSD',
            'internal_display_title' => 'Do not replace historical identity', 'upc' => '001234567890'];
        $display = $formatter->formatSnapshot($snapshot, 'Original historical title');
        $this->assertSame('Apple MacBook Pro', $display['heading']);
        $this->assertSame('16GB RAM | 1TB SSD', $display['specifications']);
        $this->assertSame('Original historical title', $display['original']);
        $this->assertSame('UPC: 001234567890', $display['identifiers']);
    }

    public function test_graphics_are_not_limited_to_nvidia_and_categories_do_not_invent_fields(): void
    {
        foreach (['AMD Radeon 780M', 'Intel Arc', 'Intel Iris Xe', 'Intel UHD', 'Apple 19-core GPU', 'NVIDIA GTX 1650', 'Professional RTX A2000'] as $graphics) {
            $product = new Product(['name' => 'Original', 'brand' => 'Verified brand', 'model' => 'Verified model', 'graphics' => $graphics]);
            $this->assertSame($graphics, (new OperationalProductDisplay)->format($product)['details']);
        }
        foreach (['Monitor', 'Tablet', 'Accessories', 'Desktop', 'All-in-One'] as $category) {
            $product = new Product(['name' => 'Original', 'category' => $category, 'brand' => 'Dell', 'model' => 'Verified model']);
            $display = (new OperationalProductDisplay)->format($product);
            $this->assertSame('', $display['specifications']);
            $this->assertSame('', $display['details']);
        }
    }

    public function test_verified_compound_specs_and_category_specific_values_are_retained_without_inference(): void
    {
        $formatter = new OperationalProductDisplay;
        foreach ([
            ['category' => 'Desktop', 'brand' => 'Lenovo', 'model' => 'ThinkStation', 'processor_model' => 'Ryzen 9', 'ram' => '64GB', 'storage' => '1TB SSD + 2TB HDD', 'graphics' => 'AMD Radeon Pro 16GB', 'color' => 'Black'],
            ['category' => 'Apple Mac', 'brand' => 'Apple', 'model' => 'MacBook Pro 14-inch (2023)', 'processor_model' => 'M2 Pro', 'ram' => '16GB', 'storage' => '1TB SSD', 'graphics' => '19-core GPU', 'screen_size' => '14″', 'color' => 'Space Gray'],
            ['category' => 'Monitor', 'brand' => 'Dell', 'model' => 'UltraSharp', 'screen_size' => '27″ 4K IPS 60Hz', 'touch_screen' => false],
            ['category' => 'Tablet', 'brand' => 'Apple', 'model' => 'iPad Pro', 'storage' => '256GB', 'screen_size' => '11″', 'touch_screen' => true],
            ['category' => 'Accessories', 'brand' => 'HP', 'model' => 'USB-C Dock', 'color' => 'Black'],
        ] as $attributes) {
            $product = new Product($attributes + ['name' => 'Full original preserved', 'manufacturer_part_number' => 'TEST-PN', 'upc' => '001234567890']);
            $before = $product->getAttributes();
            $display = $formatter->format($product);
            $combined = implode(' ', [$display['heading'], $display['specifications'], $display['details']]);
            foreach (['storage', 'graphics', 'screen_size', 'color'] as $field) {
                if (isset($attributes[$field])) {
                    $this->assertStringContainsString($attributes[$field], $combined);
                }
            }
            $this->assertSame('P/N: TEST-PN | UPC: 001234567890', $display['identifiers']);
            $this->assertSame($before, $product->getAttributes());
            $this->assertSame([], $product->getRelations());
        }
    }
}
