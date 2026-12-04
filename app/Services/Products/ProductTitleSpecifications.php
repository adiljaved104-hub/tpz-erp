<?php

namespace App\Services\Products;

/** Conservative, read-only title parsing. Output is presentation evidence, not catalog metadata. */
final class ProductTitleSpecifications
{
    public function extract(string $title, string $category = ''): array
    {
        // Normalize a private presentation copy only. Spans below all refer to
        // this copy; the catalog title and immutable snapshots are untouched.
        $title = trim(preg_replace('/\s+/u', ' ', str_replace(['™', '®', '“'], ['', '', '"'], $title)));
        $title = preg_replace('/\bGrphics\b/i', 'Graphics', $title);
        $values = [];
        $ambiguous = [];
        $spans = [];
        $patterns = [
            'processor_model' => '~\b(?:(?:Intel\s+)?Core\s+(?:Ultra\s+)?[3579](?:[ -]+\d{3}[A-Z]{0,3})?|Ultra\s+[579](?:[ -]+\d{3}[A-Z]{0,3})?|(?:Intel\s+)?(?:(?:Core\s*)?i|Ci)[3579](?:[\s-]*(?:N\d{3}|\d{4,5}[A-Z]{0,4}))?|(?:AMD\s+)?Ryzen\s+AI\s+Max\+?\s*\d{3}|(?:AMD\s+)?Ryzen\s*(?:AI\s+)?[3579](?:[\s-]+(?:PRO\s+)?(?:HX\s*)?\d{2,4}[A-Z]{0,3})?|(?:Qualcomm\s+)?Snapdragon\s+X(?:\s+(?:Plus|Elite))?(?:\s+X1[A-Z]?-\d{2}-\d{3})?|(?:Apple\s+)?M[1-9]\d?(?:\s+(?:Pro|Max|Ultra))?)\b~iu',
            'processor_generation' => '~\b(?:[2-9]|1[0-9])(?:st|nd|rd|th)(?:\s+Gen(?:eration)?)?\b~iu',
            'graphics' => '~\b(?:(?:NVIDIA\s+)?(?:GeForce\s+)?(?:RTX|GTX)\s*(?:PRO\s+)?A?\d{3,4}(?:\s+(?:Ti|SUPER|Ada))?|(?:AMD\s+)?Radeon\s+(?:(?:RX|Pro)\s*)?(?:\d{3,4}[A-Z]{0,3}|Vega\s+\d+|Graphics)|(?:Intel\s+)?(?:Iris\s+Xe(?:\s+Graphics)?|Arc\s+(?:[AB]?\d{3}[A-Z]?|Graphics))|Intel\s+(?:(?:Integrated\s+)?(?:UHD|HD)?\s*Graphics(?:\s+\d{3})?|(?:UHD|HD)(?:\s+Graphics)?(?:\s+\d{3})?)|(?:UHD|HD)\s+Graphics(?:\s+\d{3})?|(?:Apple\s+)?\d{1,2}[ -]core\s+(?:integrated\s+)?GPU|Apple\s+integrated\s+GPU)\b(?:\s*[/,-]?\s*\d+(?:\.\d+)?\s*GB\b(?!\s*(?:DDR[345]|LPDDR|RAM|(?:Unified\s+)?Memory))(?:\s*(?:G?DDR[3-7]X?|VRAM))?)?~iu',
            'cpu_cores' => '~\b\d{1,2}[ -]core\s+CPU\b~iu',
            'ram' => '~\b\d+(?:\.\d+)?\s*(?:GB|MB|TB)\s*(?:\(\s*\d+\s*[x×]\s*\d+\s*\)\s*)?(?:(?:LP)?DDR[345][XL]?(?:[- ]\d{3,5})?\s*(?:RAM|Memory)?\b|(?:Unified\s+)?(?:RAM|Memory)\b(?:\s+(?:LP)?DDR[345][XL]?(?:[- ]\d{3,5})?)?)~iu',
            'storage' => '~\b(?:\d+(?:\.\d+)?\s*(?:TB|GB)\s*(?:(?:M\.?2|PCIe(?:\s*\d(?:\.\d)?)?|NVMe|SATA)\s*)*(?:SSD|HDD)|(?:SSD|HDD)\s*\d+(?:\.\d+)?\s*(?:TB|GB))\b~iu',
            'screen_size' => '~(?<![\w.])(?:[5-9]|[1-4]\d)(?:\.\d)?\s*(?:[″”"]|[- ]?inch(?:es)?\b|\s+in\b)~iu',
            'resolution' => '~(?<!\w)(?:Full[ -]HD|WUXGA|WQXGA|FHD|QHD|UHD|HD|[23458](?:\.[58])?K|\d{3,4}\s*[x×]\s*\d{3,4})\+?(?!\w)~iu',
            'refresh_rate' => '~\b\d{2,3}(?:\.\d)?\s*Hz\b~iu',
            'panel' => '~\b(?:QD[ -]OLED|AMOLED|OLED|IPS\s+Black|IPS|VA|TN|Mini[ -]LED|LED|LCD)\b~iu',
            'response_time' => '~\b\d+(?:\.\d+)?\s*ms(?:\s*\(?(?:GTG|MPRT)\)?)?\b~iu',
            'connectivity' => '~\b(?:[1-9]\s*[x×]?\s+)?(?:HDMI(?:\s+[12]\.\d)?|DisplayPort(?:\s+[12]\.\d)?|USB(?:[ -]?[AC])?(?:\s+\d\.\d)?|Thunderbolt(?:\s+[345])?|RJ[ -]?45|VGA)\b~iu',
            'display_features' => '~\b(?:HDR\d*|DisplayHDR\s*\d+|FreeSync(?:\s+(?:Premium|Pro))?|G[ -]Sync|Adaptive[ -]Sync|Curved|Anti[ -]Glare|Eye\s+Ease(?:\s+Technology)?|Height\s+Adjustment|(?:Built[ -]in|Integrated)\s+Speakers|\d{2,3}%\s*(?:sRGB|DCI-P3)|\d{3,4}\s+nits|\d{3,5}:1\s+Contrast\s+Ratio)\b~iu',
            'touch_screen' => '~\b(?:Non[ -]Touch|No\s+Touch|Touchscreen|Touch\s+Screen|Touch)\b~iu',
            'color' => '~\b(?:(?:Pure|Space|Eclipse|Arctic|Mecha|Storm|Luna|Jaeger|Cloud|Ice|Mineral|Cosmic|Abyss|Thunder|Platinum|Graphite|Natural|Mica|Lunar|Mist|Onyx|Iron|Slate|Dark|Light|Soft|Quiet|Cool)\s+(?:Gray|Grey|Black|Silver|White|Blue|Gold|Green|Pink|Red)|Midnight|Starlight|Graphite|Silver|Black|Gray|Grey|White|Blue|Gold|Green|Pink|Red)\b~iu',
            'manufacturer_part_number' => '~\b(?:D?P/N|MPN|MTM|(?:Manufacturer\s+)?Part\s*(?:Number|No\.?))\s*[:#-]?\s*([A-Z0-9][A-Z0-9._/#-]{2,40})\b~iu',
        ];
        foreach ($patterns as $field => $pattern) {
            preg_match_all($pattern, $title, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            $found = [];
            foreach ($matches as $match) {
                if ($field === 'color' && (preg_match('/^\s*(?:Backlit|Backlight|Backclit|Bakclit|Backit|Baklite|Baklit|Keyboard|K\/B|RGB)\b/i', substr($title, $match[0][1] + strlen($match[0][0])))
                    || preg_match('/(?:RGB|Backlight|Keyboard\s+Lighting|\bIPS)\s*[:,-]?\s*$/i', substr($title, 0, $match[0][1])))) {
                    continue;
                }
                // GPU-adjacent memory is never a second source of system RAM.
                if ($field === 'ram' && $this->overlaps($match[0], $spans['graphics'] ?? [])) {
                    continue;
                }
                // UHD/HD inside a GPU name describe graphics, not the panel.
                if ($field === 'resolution' && $this->overlaps($match[0], $spans['graphics'] ?? [])) {
                    continue;
                }
                $raw = trim($match[$field === 'manufacturer_part_number' ? 1 : 0][0]);
                $raw = preg_replace('/\s+/u', ' ', $raw);
                if ($field === 'processor_model') {
                    $raw = preg_replace('/^(?:Intel|AMD)\s+/i', '', $raw);
                    $raw = preg_replace('/^Ci([3579])/i', 'Core i$1', $raw);
                    $raw = preg_replace('/\b(Core(?:\s+Ultra)?\s+[3579])-(?=\d)/i', '$1 ', $raw);
                    $raw = preg_replace('/^Ultra\b/i', 'Core Ultra', $raw);
                    $raw = preg_replace('/^(?:Core\s*)?i([3579])/i', 'Core i$1', $raw);
                    $raw = preg_replace('/\bcore\s+ultra\b/i', 'Core Ultra', $raw);
                    $raw = preg_replace('/\bcore\b/i', 'Core', $raw);
                    $raw = preg_replace('/\bryzen\b/i', 'Ryzen', $raw);
                    $raw = preg_replace('/\bsnapdragon\b/i', 'Snapdragon', $raw);
                    $raw = preg_replace('/\bapple\b/i', 'Apple', $raw);
                    $raw = preg_replace_callback('/\b(?:ai|hx|n\d{3}|\d{3,5}[a-z]{1,4})\b/i', fn ($token) => strtoupper($token[0]), $raw);
                    $raw = preg_replace_callback('/\b(?:pro|max|elite|plus)\b/i', fn ($token) => ucfirst(strtolower($token[0])), $raw);
                } elseif ($field === 'processor_generation') {
                    $raw = preg_replace('/\s+Generation$/i', ' Gen', $raw);
                    $raw = preg_match('/Gen$/i', $raw) ? $raw : $raw.' Gen';
                } elseif ($field === 'graphics') {
                    $raw = preg_replace('/^(?:NVIDIA\s+)?GeForce\s+|^NVIDIA\s+/i', '', $raw);
                    // Shared/integrated graphics followed by "8GB/512GB" must
                    // not steal system RAM as unlabelled dedicated VRAM.
                    if (! preg_match('/RTX|GTX|Radeon\s+(?:RX|Pro)|Arc\s+[AB]\d/i', $raw)
                        && preg_match('~\s*[/,-]?\s*\d+(?:\.\d+)?\s*GB$~i', $raw, $memory)) {
                        $raw = trim(substr($raw, 0, -strlen($memory[0])));
                        $match[0][0] = preg_replace('~\s*[/,-]?\s*\d+(?:\.\d+)?\s*GB$~i', '', $match[0][0]);
                    }
                } elseif ($field === 'screen_size') {
                    $raw = preg_replace('/\s*(?:["”]|[- ]?inch(?:es)?|\s+in)$/iu', '″', $raw);
                } elseif ($field === 'resolution') {
                    $raw = preg_replace('/Full[ -]HD/i', 'FHD', mb_strtoupper($raw));
                } elseif ($field === 'panel') {
                    $raw = mb_strtoupper($raw);
                } elseif ($field === 'ram') {
                    $raw = preg_replace('/(?<!Unified )\bMemory\b/i', 'RAM', $raw);
                } elseif ($field === 'storage') {
                    $raw = preg_replace('/(TB|GB)(SSD|HDD)/i', '$1 $2', $raw);
                }
                $found[mb_strtolower($raw)] = $raw;
                $spans[$field][] = $match[0];
            }
            $found = array_values($found);
            if (count($found) > 1 && ! in_array($field, ['storage', 'resolution', 'panel', 'connectivity', 'display_features'], true)) {
                $ambiguous[] = $field;
            }
            if ($found !== []) {
                $values[$field] = implode(' | ', $found);
            }
        }
        $this->memoryConfigurations($title, $category, $values, $ambiguous, $spans);
        if (! isset($values['cpu_cores']) && isset($values['processor_model'])
            && preg_match('/\b(\d{1,2})[ -]core\b(?!\s+GPU)(?=\s*[,|]|\s+(?:Intel|Core|AMD|Ryzen|Snapdragon)\b)/iu', $title, $cores)) {
            $values['cpu_cores'] = $cores[1].'-core CPU';
        }
        // A bare screen number is accepted only immediately before an explicit
        // resolution/panel descriptor, never from CPU/model/identifier digits.
        if (! isset($values['screen_size']) && preg_match('/(?<![\w.])((?:[5-9]|[1-4]\d)(?:\.\d)?)\s+(?=(?:Full[ -]HD|FHD|QHD|WUXGA|UHD|[23458]K|IPS|OLED)\b)/iu', $title, $screen, PREG_OFFSET_CAPTURE)) {
            $values['screen_size'] = $screen[1][0].'″';
            $spans['screen_size'][] = $screen[0];
        }
        if (! isset($values['touch_screen']) && (isset($values['processor_model']) || isset($values['screen_size']))
            && preg_match('/(?<![\w-])TS(?![\w-])/u', $title, $touch, PREG_OFFSET_CAPTURE)) {
            $values['touch_screen'] = true;
            $spans['touch_screen'][] = $touch[0];
        }
        $monitor = preg_match('/\bMonitor\b|PC\s+Display/iu', $title.' '.$category) === 1;
        if ($monitor && ! isset($values['screen_size'])
            && preg_match('/\b(\d{2}(?:\.\d)?)\s+(?:Plus\s+)?Monitor\b/iu', $title, $screen, PREG_OFFSET_CAPTURE)) {
            $values['screen_size'] = $screen[1][0].'″';
            $spans['screen_size'][] = $screen[0];
        }
        // Decode only the well-defined conventional Intel Core i 2nd–14th
        // generation naming. Do not infer Ultra/AMD/Apple generations.
        if (! isset($values['processor_generation']) && isset($values['processor_model'])
            && preg_match('/\b(?:Core\s*)?i[3579][ -]+(\d{4,5})[A-Z0-9]*\b/i', $values['processor_model'], $cpu)) {
            $generation = (int) substr($cpu[1], 0, 2);
            if ($generation < 10 || $generation > 14) {
                $generation = (int) $cpu[1][0];
            }
            if ($generation >= 2 && $generation <= 14) {
                $values['processor_generation'] = $generation.match ($generation) {
                    2 => 'nd', 3 => 'rd', default => 'th'
                }.' Gen';
            }
        }
        $this->identifiers($title, $values, $ambiguous, $spans);
        // Two SSD options are ambiguous, unlike one SSD plus one HDD.
        if (isset($values['storage'])) {
            foreach (['SSD', 'HDD'] as $kind) {
                $count = preg_match_all('/\b'.$kind.'\b/i', $values['storage']);
                if ($count > 1) {
                    $ambiguous[] = 'storage';
                }
            }
        }
        if (isset($values['ram']) && preg_match('/^(\d+)\s*GB\s*\(\s*(\d+)\s*[x×]\s*(\d+)\s*\)/iu', $values['ram'], $ram)
            && (int) $ram[1] !== (int) $ram[2] * (int) $ram[3]) {
            $ambiguous[] = 'ram';
        }
        if (isset($values['touch_screen'])) {
            $values['touch_screen'] = preg_match('/^(?:Non|No)[ -]/i', $values['touch_screen']) !== 1;
        }
        // Never infer a model from a part number/UPC or from an arbitrary token.
        // A meaningful title prefix before an explicit specification is retained.
        $starts = [];
        foreach ($spans as $fieldSpans) {
            foreach ($fieldSpans as $span) {
                $starts[] = $span[1];
            }
        }
        if ($starts !== []) {
            $prefix = preg_replace('/\s+-\s+/u', ' ', trim(mb_strcut($title, 0, min($starts), 'UTF-8'), ' ,|-/('));
            if (preg_match('/^\p{L}[^|,]*\s+\S+/u', $prefix)
                && ! preg_match('/\b(?:UPC|GTIN|EAN|MPN|Part|P\/N)\b|\d{8,}/iu', $prefix)) {
                // Remove decorative punctuation and generic type wording,
                // retaining complete model tokens such as 2-in-1/G615JMR-AS74.
                $prefix = str_replace(['–', '—'], '-', preg_replace('/[()*]+/u', '', $prefix));
                $prefix = trim($prefix, ' ,|-/');
                $prefix = preg_replace('/\b(?:Desktop\s+Computer|Business\s+Laptop|Gaming\s+Laptop|Laptop|Notebook)\s*$/iu', '', $prefix);
                if ($monitor) {
                    $prefix = preg_replace('/\b(?:Monitor|PC\s+Display)\b|\s+-\s+/iu', ' ', $prefix);
                }
                $prefix = trim(preg_replace('/\s+/u', ' ', $prefix), ' ,|-/');
                if (preg_match('/\S+\s+\S+/u', $prefix)) {
                    $values['model'] = $prefix;
                }
            }
        }

        if ($monitor && preg_match('/\b(?:[PSU]\d{4}[A-Z]{1,3}|\d{3}[A-Z]{2})\b/iu', $title, $model)
            && ! str_contains(mb_strtolower($values['model'] ?? ''), mb_strtolower($model[0]))
            && preg_match('/^\s*(Dell|HP|Lenovo|ASUS|Acer|Samsung)\b/iu', $title, $brand)) {
            $values['model'] = $brand[1].' '.$model[0];
        }

        return ['values' => $values, 'ambiguous' => array_values(array_unique($ambiguous))];
    }

    private function overlaps(array $match, array $spans): bool
    {
        foreach ($spans as [$text, $offset]) {
            if ($match[1] < $offset + strlen($text) && $offset < $match[1] + strlen($match[0])) {
                return true;
            }
        }

        return false;
    }

    private function memoryConfigurations(string $title, string $category, array &$values, array &$ambiguous, array &$spans): void
    {
        // An asterisk configuration or excessive module count is review-only.
        // Never salvage the trailing "1GB RAM" from "16*1GB RAM".
        preg_match_all('/(?<!\w)(\d+)\s*([x×*])\s*(\d+)\s*GB\s*(?:RAM|Memory)\b/iu', $title, $modules, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($modules as $module) {
            $count = (int) $module[1][0];
            $capacity = (int) $module[3][0];
            if ($module[2][0] === '*' || $count < 1 || $count > 8 || ! in_array($capacity, [2, 4, 8, 12, 16, 24, 32, 48, 64], true)) {
                $ambiguous[] = 'ram';
                unset($values['ram']);

                continue;
            }
            $ramSpans = $spans['ram'] ?? [];
            if ($ramSpans !== [] && count(array_filter($ramSpans, fn ($span) => ! $this->overlaps($span, [$module[0]]))) === 0) {
                unset($values['ram']);
            }
            $this->memoryValue($values, $ambiguous, 'ram', ($count * $capacity).'GB RAM');
            $spans['ram'][] = $module[0];
        }
        preg_match_all('/(?<!\w)(\d+)\s*[x×*]\s*(\d+)\s+(\d+)\s*GB\s*RAM\b/iu', $title, $totals, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($totals as $total) {
            if ((int) $total[1][0] * (int) $total[2][0] !== (int) $total[3][0]) {
                $ambiguous[] = 'ram';
            }
            $spans['ram'][] = $total[0];
        }
        if (! isset($values['processor_model']) || (! preg_match('/\b(?:Laptop|Notebook|Latitude|ThinkPad|EliteBook|ProBook|MacBook|Vostro|Precision|IdeaPad|Inspiron|Yoga|LOQ|ThinkBook|TUF|ROG|Vivobook|Zenbook|OmniBook)\b/i', $title)
            && ! preg_match('/laptop|notebook|desktop|all.in.one|gaming|\bmac\b/i', $category))) {
            return;
        }
        if (preg_match('~\b(?:4|8|12|16|24|32|48|64|96|128)(?:GB)?\s*/\s*\d+(?:GB|TB)?\s*/~i', $title)) {
            $ambiguous[] = 'memory_configuration';
        }
        preg_match_all('~(?<![\w/*×])((?:4|8|12|16|24|32|48|64|96|128))(GB)?(?:\s*[x×]\s*([1-8]))?(\s*/\s*|\s+)(128|256|512|1024|2048|[1248])\s*(GB|TB)?(?:\s*(SSD|HDD))?(?![\w/])~i', $title, $pairs, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($pairs as $pair) {
            $unit = strtoupper($pair[6][0] ?? '');
            $capacity = (int) $pair[5][0];
            if ($this->overlaps($pair[0], $spans['graphics'] ?? [])
                || (! str_contains($pair[4][0], '/') && (($pair[2][0] ?? '') === '' || $unit === ''))
                || ($unit !== 'TB' && $capacity < 128)) {
                continue;
            }
            $ram = (int) $pair[1][0] * (int) (($pair[3][0] ?? '') ?: 1);
            $this->memoryValue($values, $ambiguous, 'ram', $ram.'GB RAM');
            $this->memoryValue($values, $ambiguous, 'storage', $capacity.($unit ?: 'GB').(filled($pair[7][0] ?? '') ? ' '.strtoupper($pair[7][0]) : ''));
            $spans['ram'][] = $spans['storage'][] = $pair[0];
        }
    }

    private function memoryValue(array &$values, array &$ambiguous, string $field, string $value): void
    {
        if (isset($values[$field])) {
            preg_match('/(\d+(?:\.\d+)?)\s*(GB|TB)/i', $values[$field], $left);
            preg_match('/(\d+(?:\.\d+)?)\s*(GB|TB)/i', $value, $right);
            if (! isset($left[1], $right[1]) || (float) $left[1] * (strtoupper($left[2]) === 'TB' ? 1024 : 1)
                !== (float) $right[1] * (strtoupper($right[2]) === 'TB' ? 1024 : 1)) {
                $ambiguous[] = $field;
            }
        } else {
            $values[$field] = $value;
        }
    }

    private function identifier(array &$values, array &$ambiguous, string $field, string $value): void
    {
        if (isset($values[$field]) && strcasecmp($values[$field], $value) !== 0) {
            $ambiguous[] = $field;
        } else {
            $values[$field] = $value;
        }
    }

    private function identifiers(string $title, array &$values, array &$ambiguous, array &$spans): void
    {
        $formats = [
            'Apple|MacBook' => '~\bM[A-Z0-9]{4,9}/[A-Z]\b~i',
            'ASUS' => '~\b90N[A-Z0-9]{4,9}-[A-Z0-9]{5,9}\b~i',
            'Lenovo' => '~\b(?:F0|[28][0-9])[A-Z0-9]{8}\b~i',
            'Acer' => '~\b(?:NX\.[A-Z0-9]{5}\.[A-Z0-9]{3}|AG\d{2}-[A-Z0-9]{3}-[A-Z0-9]{4})\b~i',
            'HP|Hewlett' => '~\b[A-Z0-9]{5}(?:UA|AA|EA|AV|UT|PA)(?:\#[A-Z0-9]{3})?\b~i',
            'Dell' => '~\b(?:D[A-Z]\d{5}|0[A-Z0-9]{5})\b~i',
        ];
        foreach ($formats as $brands => $pattern) {
            if (! preg_match('/\b(?:'.$brands.')\b/i', $title)) {
                continue;
            }
            preg_match_all($pattern, $title, $parts, PREG_OFFSET_CAPTURE);
            foreach ($parts[0] as $part) {
                // A commercial Acer model or short Dell token is not a part
                // number without a label/separator/bracket context.
                if (($brands === 'Dell' || str_starts_with(strtoupper($part[0]), 'AG'))
                    && ! preg_match('/(?:[|,\[(]|\b(?:Model|P\/N|DP\/N|MPN)\s*[:#]?)\s*$/i', substr($title, 0, $part[1]))) {
                    continue;
                }
                $this->identifier($values, $ambiguous, 'manufacturer_part_number', strtoupper($part[0]));
                $spans['manufacturer_part_number'][] = $part;
            }
        }
        preg_match_all('/\b(?:UPC|EAN|GTIN(?:-?(?:8|12|13|14))?)\s*[:#-]?\s*(\d{14}|\d{13}|\d{12}|\d{8})\b/iu', $title, $labelled, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($labelled as $code) {
            $field = $this->codeField($code[1][0]);
            if ($this->validGtin($code[1][0])) {
                $this->identifier($values, $ambiguous, $field, $code[1][0]);
            } else {
                $ambiguous[] = $field;
            }
            $spans[$field][] = $code[0];
        }
        preg_match_all('/(?:[\[(|,]\s*)(\d{14}|\d{13}|\d{12}|\d{8})(?=\s*(?:[\])|,]|$))|\b(\d{14}|\d{13}|\d{12})\s*$/u', $title, $codes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($codes as $code) {
            $number = ($code[1][0] ?? '') ?: ($code[2][0] ?? '');
            if ($this->validGtin($number)) {
                $field = $this->codeField($number);
                $this->identifier($values, $ambiguous, $field, $number);
                $spans[$field][] = $code[0];
            }
        }
    }

    private function codeField(string $number): string
    {
        return match (strlen($number)) {
            12 => 'upc', 8, 13 => 'ean', default => 'gtin',
        };
    }

    private function validGtin(string $number): bool
    {
        if (! in_array(strlen($number), [8, 12, 13, 14], true)) {
            return false;
        }
        $sum = 0;
        for ($index = strlen($number) - 2, $weight = 3; $index >= 0; $index--, $weight = 4 - $weight) {
            $sum += (int) $number[$index] * $weight;
        }

        return (10 - $sum % 10) % 10 === (int) substr($number, -1);
    }
}
