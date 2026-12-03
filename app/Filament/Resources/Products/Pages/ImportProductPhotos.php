<?php

namespace App\Filament\Resources\Products\Pages;

use App\Enums\ProductPermission;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\ProductAuthorization;
use App\Services\Products\ProductPhotoBatch;
use Filament\Resources\Pages\Page;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;

class ImportProductPhotos extends Page
{
    use WithFileUploads;

    protected static string $resource = ProductResource::class;

    protected string $view = 'filament.resources.products.pages.import-product-photos';

    public mixed $csv = null;

    public mixed $archive = null;

    #[Locked]
    public array $rows = [];

    #[Locked]
    public array $thumbnails = [];

    #[Locked]
    public string $signature = '';

    #[Locked]
    public ?int $saved = null;

    public function updated(string $property): void
    {
        if (in_array($property, ['csv', 'archive'], true)) {
            $this->reset('signature', 'rows', 'thumbnails', 'saved');
        }
    }

    public static function canAccess(array $parameters = []): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(ProductAuthorization::class)->allows($user, ProductPermission::Update);
    }

    private function validateFiles(): string
    {
        abort_unless(static::canAccess(), 403);
        $this->validate([
            'csv' => ['required', 'file', 'extensions:csv', 'max:128'],
            'archive' => ['required', 'file', 'extensions:zip', 'max:10240'],
        ]);

        return hash_file('sha256', $this->csv->getRealPath()).hash_file('sha256', $this->archive->getRealPath());
    }

    public function previewImport(ProductPhotoBatch $batch): void
    {
        $this->reset('signature', 'rows', 'thumbnails', 'saved');
        $signature = $this->validateFiles();
        $rows = $batch->mappings($this->csv);
        $images = $batch->images($this->archive);
        $counts = array_count_values(array_column($rows, 0));
        foreach ($rows as [$sku, $filename]) {
            $product = Product::query()->products()->where('sku', $sku)->first();
            if ($product && ($product->sku !== $sku || ! app(ProductAuthorization::class)->allows(auth()->user(), ProductPermission::Update, $product))) {
                $product = null;
            }
            $reason = match (true) {
                $counts[$sku] > 1 => 'Duplicate SKU',
                ! $product => 'SKU unavailable',
                ! isset($images[$filename]) => 'Missing or invalid image',
                default => '',
            };
            $status = $reason ? 'Needs review' : (DB::table('product_images')->where('product_id', $product->id)->exists() ? 'Already has photo' : 'Ready');
            $this->rows[] = ['sku' => $sku, 'filename' => $filename, 'id' => $product?->id, 'title' => $product?->internal_display_title ?: $product?->name, 'status' => $status, 'reason' => $reason];
            if (isset($images[$filename]) && ! isset($this->thumbnails[$filename])) {
                $small = imagescale(imagecreatefromstring(base64_decode($images[$filename])), 80, 80);
                ob_start();
                imagejpeg($small);
                $this->thumbnails[$filename] = base64_encode(ob_get_clean());
            }
        }
        $this->signature = $signature;
    }

    public function applyImport(ProductPhotoBatch $batch): void
    {
        $signature = $this->validateFiles();
        if ($signature !== $this->signature) {
            throw ValidationException::withMessages(['csv' => 'Preview these files before applying.']);
        }
        $images = $batch->images($this->archive);
        $this->saved = 0;
        foreach ($this->rows as &$row) {
            if ($row['status'] !== 'Ready') {
                continue;
            }
            try {
                $inserted = DB::transaction(function () use ($row, &$images) {
                    $product = Product::query()->products()->lockForUpdate()->find($row['id']);
                    if (! $product || $product->sku !== $row['sku'] || ! isset($images[$row['filename']])) {
                        return null;
                    }
                    app(ProductAuthorization::class)->authorize(auth()->user(), ProductPermission::Update, $product);
                    $photos = DB::table('product_images');
                    if ($photos->where('product_id', $product->id)->exists()) {
                        return false;
                    }
                    DB::table('product_images')->insert(['product_id' => $product->id, 'jpeg_base64' => $images[$row['filename']], 'created_at' => now(), 'updated_at' => now()]);
                    app(ActivityLogger::class)->log('product.image_saved', auth()->user(), $product);

                    return true;
                }, 3);
            } catch (UniqueConstraintViolationException $exception) {
                if (! DB::table('product_images')->where('product_id', $row['id'])->exists()) {
                    throw $exception;
                }
                $inserted = false;
            }
            $this->saved += (int) $inserted;
            $row['status'] = $inserted === null ? 'Needs review' : 'Already has photo';
        }
        unset($row);
        $this->signature = '';
    }
}
