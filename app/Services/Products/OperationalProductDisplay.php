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
    public function format(Product $product, bool $extractFromTitle = true): array
    {
        $category = $this->text($product->relationLoaded('categoryRelation')
            ? ($product->getRelation('categoryRelation')?->name ?? $product->category) : $product->category);
        $extraction = $extractFromTitle ? (new ProductTitleSpecifications)->extract((string) $product->name, $category) : ['values' => [], 'ambiguous' => []];
        $values = $extraction['values'];
        $conflicts = $extraction['ambiguous'];
        $sources = [];
        $presentation = clone $product;
        $catalogModel = $this->text($product->model);
        $identifierModel = preg_match('/^(?:\d{8,}|90N[A-Z0-9]+-[A-Z0-9]+)$/iu', $catalogModel) === 1
            || ($catalogModel !== '' && in_array($catalogModel, [$values['upc'] ?? null, $values['manufacturer_part_number'] ?? null], true));
        // Commercial names and internal catalog model codes can both be valid.
        // Their spelling difference alone is not a specification conflict.
        $descriptiveModel = filled($values['model'] ?? null);
        foreach (['model', 'processor_model', 'processor_generation', 'ram', 'storage', 'graphics', 'screen_size',
            'touch_screen', 'color', 'manufacturer_part_number', 'upc'] as $field) {
            $recorded = $product->getAttribute($field);
            if ($field === 'model' && $descriptiveModel) {
                if ($catalogModel !== '') {
                    $sources['catalog_model'] = ['source' => 'recorded', 'value' => $catalogModel];
                }
                $presentation->model = $values['model'];
                $sources['model'] = ['source' => 'title', 'value' => $values['model']];

                continue;
            }
            if ($field === 'processor_model') {
                $recorded = $product->processor_model ?: $product->processor_class ?: $product->processor;
            }
            $hasRecorded = $field === 'touch_screen' ? $recorded !== null : $this->text($recorded) !== '';
            $extracted = $values[$field] ?? null;
            if ($hasRecorded) {
                $sources[$field] = ['source' => 'recorded', 'value' => $recorded];
                // Explicit identifiers and capacities must not silently disagree.
                if ($extracted !== null && in_array($field, ['processor_model', 'graphics', 'screen_size', 'color', 'ram', 'storage', 'manufacturer_part_number', 'upc', 'touch_screen'], true)
                    && ! $this->equivalent($field, $recorded, $extracted)) {
                    $conflicts[] = $field;
                }
            } elseif ($extracted !== null && ! in_array($field, $conflicts, true)) {
                $presentation->setAttribute($field, $extracted);
                $sources[$field] = ['source' => 'title', 'value' => $extracted];
            }
        }
        // Clearly labeled screen details retain separate evidence even when the
        // recorded screen size itself is already available.
        foreach (['resolution', 'panel', 'refresh_rate', 'response_time', 'connectivity', 'display_features', 'cpu_cores', 'ean', 'gtin'] as $field) {
            if (isset($values[$field])) {
                $sources[$field] = ['source' => 'title', 'value' => $values[$field]];
            }
        }
        if (! in_array('screen_size', $conflicts, true)) {
            $screen = $this->screenDetails($presentation->screen_size, $values);
            $presentation->screen_size = $screen;
        }
        if (($sources['processor_model']['source'] ?? null) === 'title' && $presentation->processor_generation) {
            $presentation->processor_model .= ' ('.$presentation->processor_generation.')';
            $presentation->processor_generation = null;
        }
        $display = $this->recordedDisplay($presentation);
        $profile = $this->profile($product, $category);
        if ($profile === 'monitor') {
            $display['specifications'] = $this->join([$presentation->screen_size, $values['response_time'] ?? '']);
            $display['details'] = $this->join([$values['connectivity'] ?? '', $values['display_features'] ?? '',
                $presentation->touch_screen === null ? '' : ($presentation->touch_screen ? 'Touch' : 'Non-Touch'), $presentation->color]);
            $display['missing'] = array_values(array_filter(['model', 'screen_size'], fn ($key) => $this->text($presentation->$key) === ''));
        } elseif (isset($values['cpu_cores'])) {
            $display['specifications'] = $this->join([$display['specifications'], $values['cpu_cores']]);
        }
        foreach (['ean' => 'EAN', 'gtin' => 'GTIN'] as $field => $label) {
            if (isset($values[$field]) && (string) $presentation->upc !== $values[$field]) {
                $display['identifiers'] = $this->join([$display['identifiers'], $label.': '.$values[$field]]);
            }
        }
        $fromTitle = collect($sources)->contains(fn ($source): bool => $source['source'] === 'title');
        $informativeOriginal = count(preg_split('/\s+/u', $this->text($product->name))) > count(preg_split('/\s+/u', $display['heading'])) + 3;
        $useful = $profile === 'monitor' ? $presentation->screen_size !== ''
            : filled($presentation->processor_model ?: $presentation->processor_class ?: $presentation->processor)
                || ($profile !== 'generic' && (filled($presentation->ram) || filled($presentation->storage) || filled($presentation->screen_size)))
                || ($profile === 'accessory' && filled($presentation->color));
        $incomplete = $extractFromTitle && ($fromTitle || $informativeOriginal)
            && ($this->text($presentation->model) === '' || ! $useful);
        $fallback = $conflicts !== [] || $incomplete || ($extractFromTitle && $identifierModel && ! $descriptiveModel);
        if ($fallback && $this->text($product->name) !== '' && $this->text($product->internal_display_title) === '') {
            $display['heading'] = $this->text($product->name);
            $display['specifications'] = $display['details'] = '';
        }

        $status = $conflicts !== [] ? 'conflict' : ($fallback ? 'fallback' : ($display['missing'] === [] ? 'success' : 'partial'));

        return $display + ['sources' => $sources, 'conflicts' => array_values(array_unique($conflicts)),
            'fallback' => $fallback, 'extracted' => $values, 'profile' => $profile, 'status' => $status,
            'optional_missing' => $display['missing']];
    }

    private function profile(Product $product, string $category): string
    {
        $type = mb_strtolower($category);
        $title = mb_strtolower((string) $product->name);
        if (preg_match('/monitor|display panel/u', $type) || ($type === '' && preg_match('/\bmonitor\b/u', $title))) {
            return 'monitor';
        }
        if (preg_match('/all[ -]?in[ -]?one|\baio\b/u', $type.' '.$title)) {
            return 'all_in_one';
        }
        if (str_contains($type.' '.$title, 'desktop') || str_contains($type, 'workstation')) {
            return str_contains($type.' '.$title, 'gaming') ? 'gaming_desktop' : 'desktop';
        }
        if (preg_match('/accessor|adapter|cable|charger|keyboard|mouse/u', $type)) {
            return 'accessory';
        }
        if (str_contains($title, 'macbook') || str_contains($type, 'apple mac')) {
            return 'apple_mac';
        }
        if (preg_match('/laptop|notebook|latitude|thinkpad|ideapad|elitebook|probook|inspiron|vostro|vivobook|zenbook|surface/u', $type.' '.$title)) {
            if (($product->condition?->value ?? null) === 'renewed') {
                return 'renewed_laptop';
            }

            return str_contains($type.' '.$title, 'gaming') ? 'gaming_laptop' : 'laptop';
        }
        if (str_contains($type, 'tablet')) {
            return 'tablet';
        }

        return 'generic';
    }

    private function screenDetails(mixed $recorded, array $values): string
    {
        $screen = $this->text($recorded);
        foreach (['resolution', 'panel', 'refresh_rate'] as $field) {
            foreach (explode(' | ', $values[$field] ?? '') as $part) {
                if ($part !== '' && ! str_contains(mb_strtolower($screen), mb_strtolower($part))) {
                    $screen = trim($screen.' '.$part);
                }
            }
        }

        return $screen;
    }

    private function equivalent(string $field, mixed $recorded, mixed $extracted): bool
    {
        if ($field === 'touch_screen') {
            return (bool) $recorded === $extracted;
        }
        if ($field === 'ram') {
            preg_match('/\d+(?:\.\d+)?\s*(?:GB|MB|TB)/i', (string) $recorded, $left);
            preg_match('/\d+(?:\.\d+)?\s*(?:GB|MB|TB)/i', (string) $extracted, $right);

            preg_match('/(?:LP)?DDR[345][XL]?/i', (string) $recorded, $leftType);
            preg_match('/(?:LP)?DDR[345][XL]?/i', (string) $extracted, $rightType);

            return isset($left[0], $right[0]) && strcasecmp(str_replace(' ', '', $left[0]), str_replace(' ', '', $right[0])) === 0
                && (! isset($leftType[0], $rightType[0]) || strcasecmp($leftType[0], $rightType[0]) === 0);
        }
        if ($field === 'screen_size') {
            preg_match('/\d+(?:\.\d+)?/', (string) $recorded, $left);
            preg_match('/\d+(?:\.\d+)?/', (string) $extracted, $right);

            return isset($left[0], $right[0]) && (float) $left[0] === (float) $right[0];
        }
        if (in_array($field, ['processor_model', 'graphics', 'color', 'storage'], true)) {
            if ($field === 'processor_model') {
                $recorded = preg_replace('/\bCi([3579])\b/i', 'Core i$1', (string) $recorded);
            }
            $left = mb_strtolower(preg_replace('/\b(?:Intel|Core|AMD|NVIDIA|GeForce)\b|[^\pL\pN]/iu', '', (string) $recorded));
            $right = mb_strtolower(preg_replace('/\b(?:Intel|Core|AMD|NVIDIA|GeForce)\b|[^\pL\pN]/iu', '', (string) $extracted));

            return $left !== '' && $right !== '' && (str_contains($left, $right) || str_contains($right, $left));
        }

        return strcasecmp(preg_replace('/\s+/u', '', (string) $recorded), preg_replace('/\s+/u', '', (string) $extracted)) === 0;
    }

    private function recordedDisplay(Product $product): array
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
        if ($ram !== '' && ! preg_match('/\b(?:ram|memory)\b/i', $ram)) {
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
                $this->text($product->upc) !== '' ? (in_array(strlen($this->text($product->upc)), [8, 13], true) ? 'EAN: ' : (strlen($this->text($product->upc)) === 14 ? 'GTIN: ' : 'UPC: ')).$this->text($product->upc) : '',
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
        // Parse only the immutable saved title/attributes, never today's catalog.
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
