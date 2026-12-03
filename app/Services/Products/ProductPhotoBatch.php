<?php

namespace App\Services\Products;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class ProductPhotoBatch
{
    public function mappings(UploadedFile $csv): array
    {
        $stream = fopen($csv->getRealPath(), 'rb');
        try {
            $header = fgetcsv($stream, escape: '');
            if ($header && isset($header[0])) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            }
            if ($header !== ['sku', 'filename']) {
                $this->invalid('csv', 'Use the header sku,filename.');
            }
            $rows = [];
            while (($row = fgetcsv($stream, escape: '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                if (count($row) !== 2 || ! mb_check_encoding($row, 'UTF-8') || strlen($row[0]) > 255 || strlen($row[1]) > 255 || count($rows) >= 100) {
                    $this->invalid('csv', 'Use up to 100 rows with two UTF-8 fields each, up to 255 bytes per field.');
                }
                $rows[] = $row;
            }
            if (! $rows) {
                $this->invalid('csv', 'Include at least one mapping.');
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    public function images(UploadedFile $upload): array
    {
        $zip = new ZipArchive;
        if ($zip->open($upload->getRealPath(), ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            $this->invalid('archive', 'Upload a valid ZIP file.');
        }
        try {
            if ($zip->numFiles < 1 || $zip->numFiles > 20) {
                $this->invalid('archive', 'Use 1 to 20 images per ZIP.');
            }
            $images = [];
            $seen = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $name = $entry['name'];
                $total += $entry['size'];
                if (! preg_match('/\A[A-Za-z0-9_-][A-Za-z0-9 _.()-]{0,160}\.(jpe?g|png|webp)\z/i', $name, $match)
                    || isset($seen[strtolower($name)]) || $entry['size'] > 5 * 1024 * 1024 || $total > 20 * 1024 * 1024
                    || ($entry['encryption_method'] ?? 0) !== 0
                    || ! $zip->getExternalAttributesIndex($i, $os, $attributes)
                    || ($os === ZipArchive::OPSYS_UNIX && ! in_array(($attributes >> 16) & 0170000, [0, 0100000], true))) {
                    $this->invalid('archive', 'Use unique, plain JPG, PNG or WebP filenames at the ZIP root. Limits are 5 MB per image and 20 MB expanded.');
                }
                $seen[strtolower($name)] = true;
                $bytes = $zip->getFromIndex($i, 5 * 1024 * 1024 + 1);
                if ($bytes === false || strlen($bytes) !== $entry['size'] || crc32($bytes) !== $entry['crc']) {
                    $this->invalid('archive', 'The ZIP contains unreadable image data.');
                }
                $expected = match (strtolower($match[1])) {
                    'jpg', 'jpeg' => IMAGETYPE_JPEG,
                    'png' => IMAGETYPE_PNG,
                    'webp' => IMAGETYPE_WEBP,
                };
                $images[$name] = null;
                if ((@getimagesizefromstring($bytes)[2] ?? null) !== $expected) {
                    continue;
                }
                $file = tmpfile();
                try {
                    if (fwrite($file, $bytes) !== strlen($bytes)) {
                        $this->invalid('archive', 'Image processing failed.');
                    }
                    $path = stream_get_meta_data($file)['uri'];
                    $images[$name] = app(ProductImageService::class)->normalize(new UploadedFile($path, $name, test: true));
                } catch (ValidationException) {
                    // An invalid image flags every mapping that references it.
                } finally {
                    fclose($file);
                }
            }

            return $images;
        } finally {
            $zip->close();
        }
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
