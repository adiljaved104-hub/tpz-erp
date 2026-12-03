<?php

namespace App\Services\Products;

use App\Models\Product;

/** Read-only operational presentation. Never used to generate document snapshots. */
final class OperationalProductDisplay
{
    /** Non-financial attributes suitable for eager loading an already-authorized product. */
    public const COLUMNS = [
        'id', 'sku', 'name', 'status', 'brand', 'brand_id', 'category', 'category_id', 'model', 'condition',
        'processor', 'processor_class', 'processor_model', 'processor_generation', 'ram', 'storage',
        'screen_size', 'graphics', 'color', 'touch_screen', 'internal_display_title', 'manufacturer_part_number', 'upc',
    ];

    public const SEARCH_COLUMNS = [
        'products.sku', 'products.name', 'products.brand', 'products.category', 'products.model',
        'products.processor', 'products.processor_class', 'products.processor_model', 'products.processor_generation',
        'products.ram', 'products.storage', 'products.graphics', 'products.screen_size', 'products.color',
        'products.internal_display_title', 'products.manufacturer_part_number', 'products.upc',
    ];

    /** Bulk eager-load presentation fields only, on an already-authorized parent query. */
    public static function eagerLoads(string $relation = 'product'): array
    {
        return [$relation => static fn ($query) => $query->select(self::COLUMNS)
            ->with(['brandRelation:id,name', 'categoryRelation:id,name'])];
    }

    /** @return array{heading: string, specifications: string, details: string, identifiers: string, original: string, missing: list<string>} */
    public function format(Product $product): array
    {
        // Only read already-loaded relations. Formatting a table must not issue queries.
        $brand = $product->relationLoaded('brandRelation')
            ? ($product->getRelation('brandRelation')?->name ?? $product->brand)
            : $product->brand;
        $original = $this->text($product->name);
        $model = $this->text($product->model);
        $brand = $this->text($brand);
        $modelIncludesBrand = $brand !== '' && preg_match('/^'.preg_quote($brand, '/').'\b/iu', $model);
        $heading = $model === '' ? ($original ?: ($product->sku ?: 'Product')) : ($modelIncludesBrand ? $model : $this->join([$brand, $model], ' '));
        $heading = $this->text($product->internal_display_title) ?: $heading;
        $structuredHeading = $model !== '' || $this->text($product->internal_display_title) !== '';

        $processor = $this->text($product->processor_model ?: $product->processor_class ?: $product->processor);
        $generation = $this->text($product->processor_generation);
        if ($generation !== '' && ! str_contains(mb_strtolower($processor), mb_strtolower($generation))) {
            $processor = $this->join([$processor, $generation], ' ');
        }

        $ram = $this->text($product->ram);
        if ($ram !== '' && ! preg_match('/\bram\b/i', $ram)) {
            $ram .= ' RAM';
        }

        // Nullable touch_screen distinguishes unknown from an explicitly recorded No.
        $touch = $product->touch_screen === null ? '' : ($product->touch_screen ? 'Touch' : 'Non-Touch');
        $category = mb_strtolower($this->text($product->relationLoaded('categoryRelation')
            ? ($product->getRelation('categoryRelation')?->name ?? $product->category) : $product->category));
        $monitor = str_contains($category, 'monitor');
        $accessory = preg_match('/accessor|adapter|cable|charger|keyboard|mouse/u', $category) === 1;
        $desktop = str_contains($category, 'desktop') && ! preg_match('/all[ -]?in[ -]?one/u', $category);
        $missing = [
            'model' => $model === '',
            ...(! $monitor && ! $accessory ? [
                'processor' => $processor === '', 'ram' => $ram === '',
                'storage' => $this->text($product->storage) === '',
            ] : []),
            ...(! $monitor && ! $accessory ? ['graphics' => $this->text($product->graphics) === ''] : []),
            ...(! $accessory && ! $desktop ? [
                'screen_size' => $this->text($product->screen_size) === '',
                'touch_screen' => $product->touch_screen === null,
            ] : []),
        ];

        return [
            'heading' => $heading,
            'specifications' => ! $structuredHeading ? '' : ($monitor ? $this->text($product->screen_size) : $this->join([$processor, $ram, $product->storage])),
            'details' => ! $structuredHeading ? '' : $this->join([$product->graphics, $monitor ? '' : $product->screen_size, $touch, $product->color]),
            // Identifiers are recorded explicitly, never inferred from marketplace IDs.
            'identifiers' => $this->join([
                $this->text($product->manufacturer_part_number) !== '' ? 'P/N: '.$this->text($product->manufacturer_part_number) : '',
                $this->text($product->upc) !== '' ? 'UPC: '.$this->text($product->upc) : '',
            ]),
            'original' => $original,
            'missing' => array_values(array_keys(array_filter($missing))),
        ];
    }

    /** Use only issuance-time attributes; never substitute today's catalog configuration for a historical item.
     * @return array{heading: string, specifications: string, details: string, identifiers: string, original: string, missing: list<string>}
     */
    public function formatSnapshot(array $snapshot, string $originalTitle): array
    {
        $attributes = ['name' => $originalTitle];
        foreach (['brand', 'category', 'model', 'processor', 'processor_class', 'processor_model', 'processor_generation',
            'ram', 'storage', 'screen_size', 'graphics', 'color', 'manufacturer_part_number', 'upc'] as $field) {
            if (isset($snapshot[$field]) && (is_string($snapshot[$field]) || is_int($snapshot[$field]) || is_float($snapshot[$field]))) {
                $attributes[$field] = (string) $snapshot[$field];
            }
        }
        $touch = $snapshot['touch_screen'] ?? null;
        $attributes['touch_screen'] = in_array($touch, [true, false, 0, 1, '0', '1'], true) ? (bool) $touch : null;
        $display = $this->format(new Product($attributes));
        $display['original'] = $originalTitle;

        return $display;
    }

    /** Title-derived suggestions are review-only and never become verified specifications automatically.
     * @return array{suggestions: array<string, list<string>>, ambiguous: list<string>}
     */
    public function review(Product $product): array
    {
        $suggestions = [];
        foreach ([
            'ram' => '/\b(\d+(?:\.\d+)?\s*(?:GB|MB))\s*RAM\b/iu',
            'storage' => '/\b(\d+(?:\.\d+)?\s*(?:TB|GB)\s*(?:SSD|HDD))\b/iu',
        ] as $field => $pattern) {
            if ($this->text($product->getAttribute($field)) !== '') {
                continue;
            }
            preg_match_all($pattern, (string) $product->name, $matches);
            $candidates = array_values(array_unique(array_map(fn (string $match): string => mb_strtoupper($this->text($match)), $matches[1] ?? [])));
            if ($candidates !== []) {
                $suggestions[$field] = $candidates;
            }
        }

        return [
            'suggestions' => $suggestions,
            'ambiguous' => array_keys(array_filter($suggestions, fn (array $candidates): bool => count($candidates) > 1)),
        ];
    }

    /** @param array<int, mixed> $parts */
    private function join(array $parts, string $separator = ' | '): string
    {
        $unique = [];
        foreach ($parts as $part) {
            $text = $this->text($part);
            if ($text !== '') {
                $unique[mb_strtolower($text)] = $text;
            }
        }

        return implode($separator, array_values($unique));
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '') : '';
    }
}
