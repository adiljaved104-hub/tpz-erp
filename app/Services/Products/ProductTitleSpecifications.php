<?php

namespace App\Services\Products;

/** Conservative, read-only title parsing. Output is presentation evidence, not catalog metadata. */
final class ProductTitleSpecifications
{
    public function extract(string $title): array
    {
        $values = [];
        $ambiguous = [];
        $spans = [];
        $patterns = [
            'processor_model' => '~\b(?:(?:Intel\s+)?Core\s+Ultra\s+[3579](?:\s+\d{3}[A-Z]{0,3})?|(?:Intel\s+)?(?:(?:Core\s*)?i|Ci)[3579](?:[\s-]*(?:N\d{3}|\d{4,5}[A-Z]{0,4}))?|(?:AMD\s+)?Ryzen\s+AI\s+Max\+?\s*\d{3}|(?:AMD\s+)?Ryzen\s*(?:AI\s+)?[3579](?:[\s-]+(?:PRO\s+)?(?:HX\s*)?\d{3,4}[A-Z]{0,3})?|(?:Apple\s+)?M[1-9]\d?(?:\s+(?:Pro|Max|Ultra))?)\b~iu',
            'processor_generation' => '~\b(?:[2-9]|1[0-9])(?:st|nd|rd|th)(?:\s+Gen(?:eration)?)?\b~iu',
            'graphics' => '~\b(?:(?:NVIDIA\s+)?(?:GeForce\s+)?(?:RTX|GTX)\s*(?:PRO\s+)?A?\d{3,4}(?:\s+(?:Ti|SUPER|Ada))?|(?:AMD\s+)?Radeon\s+(?:(?:RX|Pro)\s*)?(?:\d{3,4}[A-Z]{0,3}|Vega\s+\d+|Graphics)|(?:Intel\s+)?(?:Iris\s+Xe(?:\s+Graphics)?|UHD(?:\s+Graphics)?(?:\s+\d{3})?|Arc\s+(?:[AB]?\d{3}[A-Z]?|Graphics))|Intel\s+(?:Integrated\s+Graphics|HD\s+Graphics(?:\s+\d{3})?)|(?:Apple\s+)?\d{1,2}[ -]core\s+(?:integrated\s+)?GPU|Apple\s+integrated\s+GPU)\b(?:\s*[/,-]?\s*\d+(?:\.\d+)?\s*GB\b(?!\s*(?:DDR[345]|LPDDR|RAM|Memory))(?:\s*(?:G?DDR[3-7]X?|VRAM))?)?~iu',
            'ram' => '~\b\d+(?:\.\d+)?\s*(?:GB|MB|TB)\s*(?:\(\s*\d+\s*[x×]\s*\d+\s*\)\s*)?(?:(?:LP)?DDR[345][XL]?(?:[- ]\d{3,5})?\s*(?:RAM|Memory)?\b|(?:Unified\s+)?(?:RAM|Memory)\b)~iu',
            'storage' => '~\b(?:\d+(?:\.\d+)?\s*(?:TB|GB)\s*(?:(?:M\.?2|PCIe(?:\s*\d(?:\.\d)?)?|NVMe|SATA)\s*)*(?:SSD|HDD)|(?:SSD|HDD)\s*\d+(?:\.\d+)?\s*(?:TB|GB))\b~iu',
            'screen_size' => '~(?<![\w.])(?:[5-9]|[1-4]\d)(?:\.\d)?\s*(?:[″”"]|[- ]?inch(?:es)?\b|\s+in\b)~iu',
            'resolution' => '~(?<!\w)(?:WUXGA|WQXGA|FHD|QHD|UHD|HD|[23458](?:\.[58])?K|\d{3,4}\s*[x×]\s*\d{3,4})\+?(?!\w)~iu',
            'refresh_rate' => '~\b\d{2,3}(?:\.\d)?\s*Hz\b~iu',
            'panel' => '~\b(?:OLED|IPS|AMOLED|Mini[ -]LED)\b~iu',
            'touch_screen' => '~\b(?:Non[ -]Touch|No\s+Touch|Touchscreen|Touch\s+Screen|Touch)\b~iu',
            'color' => '~\b(?:(?:Space|Eclipse|Arctic|Mecha|Storm|Luna|Jaeger|Cloud|Ice|Mineral|Cosmic|Abyss|Thunder|Platinum|Graphite|Natural|Mica|Lunar|Mist|Onyx|Iron|Slate|Dark|Light|Soft|Quiet|Cool)\s+(?:Gray|Grey|Black|Silver|White|Blue|Gold|Green|Pink|Red)|Midnight|Starlight|Graphite|Silver|Black|Gray|Grey|White|Blue|Gold|Green|Pink|Red)\b~iu',
            'manufacturer_part_number' => '~\b(?:D?P/N|MPN|MTM|(?:Manufacturer\s+)?Part\s*(?:Number|No\.?))\s*[:#-]?\s*([A-Z0-9][A-Z0-9._/-]{2,40})\b~iu',
            'upc' => '~\b(?:UPC|EAN|GTIN(?:-?(?:8|12|13|14))?)\s*[:#-]?\s*(\d{14}|\d{13}|\d{12}|\d{8})\b~iu',
        ];
        foreach ($patterns as $field => $pattern) {
            preg_match_all($pattern, $title, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            $found = [];
            foreach ($matches as $match) {
                // GPU-adjacent memory is never a second source of system RAM.
                if ($field === 'ram' && $this->overlaps($match[0], $spans['graphics'] ?? [])) {
                    continue;
                }
                // UHD/HD inside a GPU name describe graphics, not the panel.
                if ($field === 'resolution' && $this->overlaps($match[0], $spans['graphics'] ?? [])) {
                    continue;
                }
                $raw = trim($match[in_array($field, ['manufacturer_part_number', 'upc'], true) ? 1 : 0][0]);
                $raw = preg_replace('/\s+/u', ' ', $raw);
                if ($field === 'processor_model') {
                    $raw = preg_replace('/^(?:Intel|AMD)\s+/i', '', $raw);
                    $raw = preg_replace('/^Ci([3579])/i', 'Core i$1', $raw);
                } elseif ($field === 'processor_generation') {
                    $raw = preg_replace('/\s+Generation$/i', ' Gen', $raw);
                    $raw = preg_match('/Gen$/i', $raw) ? $raw : $raw.' Gen';
                } elseif ($field === 'graphics') {
                    $raw = preg_replace('/^(?:NVIDIA\s+)?GeForce\s+|^NVIDIA\s+/i', '', $raw);
                } elseif ($field === 'screen_size') {
                    $raw = preg_replace('/\s*(?:["”]|[- ]?inch(?:es)?|\s+in)$/iu', '″', $raw);
                }
                $found[mb_strtolower($raw)] = $raw;
                $spans[$field][] = $match[0];
            }
            $found = array_values($found);
            if (count($found) > 1 && ! in_array($field, ['storage', 'resolution', 'panel'], true)) {
                $ambiguous[] = $field;
            }
            if ($found !== []) {
                $values[$field] = implode(' | ', $found);
            }
        }
        // Renewed shorthand requires both a CPU and a recognizable laptop
        // family. Bare fractions/dates must never become specifications.
        if (isset($values['processor_model']) && preg_match('/\b(?:Laptop|Notebook|Latitude|ThinkPad|EliteBook|ProBook|MacBook|Vostro|Precision|IdeaPad|Inspiron)\b/i', $title)) {
            preg_match_all('~(?<![\w/])(?:4|8|12|16|24|32|48|64|96|128)\s*/\s*(?:128|256|512|1024|2048)(?:\s*GB)?(?:\s*(?:SSD|HDD))?(?![\w/])~i', $title, $configs, PREG_OFFSET_CAPTURE);
            foreach ($configs[0] as $config) {
                preg_match('~^(\d+)\s*/\s*(\d+)(?:\s*GB)?(?:\s*(SSD|HDD))?$~i', $config[0], $capacity);
                foreach (['ram' => $capacity[1].'GB RAM', 'storage' => $capacity[2].'GB'.(isset($capacity[3]) ? ' '.strtoupper($capacity[3]) : '')] as $field => $value) {
                    if (isset($values[$field])) {
                        if (! preg_match('/\b'.preg_quote($capacity[$field === 'ram' ? 1 : 2], '/').'\s*GB\b/i', $values[$field])) {
                            $ambiguous[] = $field;
                        }
                    } else {
                        $values[$field] = $value;
                    }
                    $spans[$field][] = $config;
                }
            }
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
        // Recognize only the distinctive ASUS manufacturer-part format, not
        // arbitrary model-like codes. Unlabeled UPC/EAN candidates additionally
        // require a GS1 check digit and explicit parentheses/end-of-title context.
        preg_match_all('/\b90N[A-Z0-9]{4,9}-[A-Z0-9]{5,9}\b/iu', $title, $parts, PREG_OFFSET_CAPTURE);
        foreach ($parts[0] as $part) {
            $this->identifier($values, $ambiguous, 'manufacturer_part_number', $part[0]);
            $spans['manufacturer_part_number'][] = $part;
        }
        // Contextual Lenovo MTM / Dell commercial codes are identifiers, not
        // product headings. Arbitrary pipe-delimited words are not accepted.
        $partPattern = preg_match('/\bLenovo\b/i', $title)
            ? '~\|\s*((?:F0|[28][0-9])[A-Z0-9]{8})\s*$~i'
            : (preg_match('/\bDell\b/i', $title) ? '~\|\s*(D[A-Z]\d{5})\s*$~i' : null);
        if ($partPattern && preg_match($partPattern, $title, $part, PREG_OFFSET_CAPTURE)) {
            $this->identifier($values, $ambiguous, 'manufacturer_part_number', $part[1][0]);
            $spans['manufacturer_part_number'][] = $part[1];
        }
        preg_match_all('/\((\d{12,14})\)|\b(\d{12,14})\s*$/u', $title, $codes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($codes as $code) {
            $number = ($code[1][0] ?? '') ?: ($code[2][0] ?? '');
            if ($this->validGtin($number)) {
                $this->identifier($values, $ambiguous, 'upc', $number);
                $spans['upc'][] = $code[0];
            }
        }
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
                $prefix = preg_replace('/[()*]+/u', '', $prefix);
                $prefix = preg_replace('/\b(?:Desktop\s+Computer|Business\s+Laptop|Gaming\s+Laptop|Laptop|Notebook)\s*$/iu', '', $prefix);
                $values['model'] = trim(preg_replace('/\s+/u', ' ', $prefix), ' ,|-/');
            }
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

    private function identifier(array &$values, array &$ambiguous, string $field, string $value): void
    {
        if (isset($values[$field]) && strcasecmp($values[$field], $value) !== 0) {
            $ambiguous[] = $field;
        } else {
            $values[$field] = $value;
        }
    }

    private function validGtin(string $number): bool
    {
        if (! in_array(strlen($number), [12, 13, 14], true)) {
            return false;
        }
        $sum = 0;
        for ($index = strlen($number) - 2, $weight = 3; $index >= 0; $index--, $weight = 4 - $weight) {
            $sum += (int) $number[$index] * $weight;
        }

        return (10 - $sum % 10) % 10 === (int) substr($number, -1);
    }
}
