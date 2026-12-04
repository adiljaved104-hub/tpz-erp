<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\ActivityLogger;
use GdImage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductImageService
{
    public const SIZE = 800;

    /** Normalize before opening a product write transaction; no untrusted file is persisted. */
    public function normalize(mixed $upload): ?string
    {
        if ($upload === null) {
            return null;
        }

        if (! $upload instanceof UploadedFile || ! $upload->isValid() || $upload->getSize() > 5 * 1024 * 1024) {
            $this->invalid();
        }

        $bytes = $upload->get();
        if (! is_string($bytes) || strlen($bytes) > 5 * 1024 * 1024) {
            $this->invalid();
        }

        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $info[0] < 1 || $info[1] < 1 || $info[0] > 8000 || $info[1] > 8000
            || $info[0] * $info[1] > 16_000_000) {
            $this->invalid();
        }

        if (! function_exists('imagecreatefromstring')) {
            throw ValidationException::withMessages(['product_image' => 'Image processing is unavailable. Please contact an administrator.']);
        }

        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            $this->invalid();
        }

        if ($info[2] === IMAGETYPE_JPEG) {
            if (! function_exists('exif_read_data')) {
                throw ValidationException::withMessages(['product_image' => 'JPEG orientation processing is unavailable. Please contact an administrator.']);
            }

            $exif = @exif_read_data($upload->getPathname(), 'IFD0');
            $source = $this->orient($source, (int) ($exif['Orientation'] ?? 1));
        }

        $canvas = imagecreatetruecolor(self::SIZE, self::SIZE);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
        imagealphablending($canvas, true);
        $scale = min((self::SIZE - 32) / imagesx($source), (self::SIZE - 32) / imagesy($source), 1);
        $width = max(1, (int) round(imagesx($source) * $scale));
        $height = max(1, (int) round(imagesy($source) * $scale));
        imagecopyresampled($canvas, $source, intdiv(self::SIZE - $width, 2), intdiv(self::SIZE - $height, 2), 0, 0, $width, $height, imagesx($source), imagesy($source));

        ob_start();
        try {
            $ok = imagejpeg($canvas, null, 85);
            $jpeg = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        if (! $ok || ! is_string($jpeg) || $jpeg === '' || strlen($jpeg) > 1024 * 1024) {
            $this->invalid();
        }

        return base64_encode($jpeg);
    }

    /** Called only by the authorized product create/update transaction. */
    public function persist(Product $product, User $actor, ?string $normalized, bool $remove = false): void
    {
        if ($normalized !== null) {
            DB::table('product_images')->upsert([
                'product_id' => $product->id,
                'jpeg_base64' => $normalized,
                'created_at' => now(),
                'updated_at' => now(),
            ], ['product_id'], ['jpeg_base64', 'updated_at']);
            app(ActivityLogger::class)->log('product.image_saved', $actor, $product);
        } elseif ($remove && DB::table('product_images')->where('product_id', $product->id)->delete()) {
            app(ActivityLogger::class)->log('product.image_removed', $actor, $product);
        }
    }

    /** Caller holds the authorized product write lock. Existing pictures are preserved. */
    public function persistIfEmpty(Product $product, User $actor, string $normalized): bool
    {
        if ($this->exists($product->id)) {
            return false;
        }
        try {
            DB::table('product_images')->insert([
                'product_id' => $product->id,
                'jpeg_base64' => $normalized,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->exists($product->id)) {
                throw $exception;
            }

            return false;
        }
        app(ActivityLogger::class)->log('product.image_saved', $actor, $product);

        return true;
    }

    public function exists(int $productId): bool
    {
        return DB::table('product_images')->where('product_id', $productId)->exists();
    }

    private function orient(GdImage $source, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($source, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($source, IMG_FLIP_VERTICAL);
        }

        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        if ($angle === 0) {
            return $source;
        }

        $rotated = imagerotate($source, $angle, 0);
        if ($rotated === false) {
            $this->invalid();
        }

        return $rotated;
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['product_image' => 'Upload a valid JPG, PNG or WebP image up to 5 MB and 16 megapixels.']);
    }
}
