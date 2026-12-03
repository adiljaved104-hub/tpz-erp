<?php

namespace App\Services\Products;

use App\Enums\ProductPermission;
use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\ProductAuthorization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductImageLinkImport
{
    public function mappings(UploadedFile $csv): array
    {
        $stream = fopen($csv->getRealPath(), 'rb');
        try {
            $header = fgetcsv($stream, escape: '');
            if ($header && isset($header[0])) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            }
            if ($header !== ['sku', 'title', 'image_link']) {
                $this->invalid();
            }
            $rows = [];
            while (($row = fgetcsv($stream, escape: '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                if (count($row) !== 3 || ! mb_check_encoding($row, 'UTF-8') || strlen($row[0]) > 255 || strlen($row[1]) > 2048 || strlen($row[2]) > 2048 || count($rows) >= 10000) {
                    $this->invalid();
                }
                $rows[] = $row;
            }
            if (! $rows || count(array_filter(array_column($rows, 2), fn ($link) => trim($link) !== '')) > 20) {
                $this->invalid();
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    public function product(string $sku, User $user): ?Product
    {
        $product = Product::query()->products()->where('sku', $sku)->first();

        return $product && $product->sku === $sku && app(ProductAuthorization::class)->allows($user, ProductPermission::Update, $product) ? $product : null;
    }

    public function preview(array $mappings, User $user): array
    {
        app(ProductAuthorization::class)->authorize($user, ProductPermission::Update);
        $counts = array_count_values(array_column($mappings, 0));
        $rows = [];
        $images = [];
        foreach ($mappings as [$sku, $ignoredTitle, $url]) {
            $product = $this->product($sku, $user);
            $status = match (true) {
                $counts[$sku] > 1 => 'Needs review',
                ! $product => 'Needs review',
                app(ProductImageService::class)->exists($product->id) => 'Already has photo',
                trim($url) === '' => 'Blank link skipped',
                default => 'Ready',
            };
            $reason = $counts[$sku] > 1 ? 'Duplicate SKU' : (! $product ? 'SKU unavailable' : '');
            if ($status === 'Ready') {
                try {
                    $images[$url] ??= app(ProductImageLinkFetcher::class)->fetch($url);
                } catch (ValidationException) {
                    $status = 'Needs review';
                    $reason = 'Broken, unsafe or invalid image link';
                }
            }
            $rows[] = ['sku' => $sku, 'title' => $product?->internal_display_title ?: $product?->name, 'url' => $url, 'status' => $status, 'reason' => $reason];
        }

        return ['rows' => $rows, 'images' => $images];
    }

    public function apply(array $batch, User $user): int
    {
        app(ProductAuthorization::class)->authorize($user, ProductPermission::Update);
        $saved = 0;
        foreach ($batch['rows'] as $row) {
            if ($row['status'] !== 'Ready') {
                continue;
            }
            $saved += DB::transaction(function () use ($row, $batch, $user): int {
                $product = $this->product($row['sku'], $user);
                if (! $product) {
                    return 0;
                }
                $product = Product::query()->products()->lockForUpdate()->findOrFail($product->id);
                app(ProductAuthorization::class)->authorize($user, ProductPermission::Update, $product);
                if ($product->sku !== $row['sku'] || app(ProductImageService::class)->exists($product->id)) {
                    return 0;
                }

                return (int) app(ProductImageService::class)->persistIfEmpty($product, $user, $batch['images'][$row['url']]);
            }, 3);
        }

        return $saved;
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['csv' => 'Use sku,title,image_link with 1 to 10000 UTF-8 rows and up to 20 filled image links.']);
    }
}
