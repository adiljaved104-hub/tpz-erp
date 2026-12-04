<?php

namespace App\Filament\Resources\Products\Pages;

use App\Enums\ProductPermission;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\ProductAuthorization;
use App\Services\Products\ProductImageLinkImport;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportProductImageLinks extends Page
{
    use WithFileUploads;

    protected static string $resource = ProductResource::class;

    protected string $view = 'filament.resources.products.pages.import-product-image-links';

    public mixed $csv = null;

    public bool $blankOnly = true;

    #[Locked]
    public array $rows = [];

    #[Locked]
    public array $thumbnails = [];

    #[Locked]
    public string $token = '';

    #[Locked]
    public ?int $saved = null;

    public static function canAccess(array $parameters = []): bool
    {
        return auth()->user() instanceof User && app(ProductAuthorization::class)->allows(auth()->user(), ProductPermission::Update);
    }

    public function updatedCsv(): void
    {
        $this->clearPreview();
    }

    private function clearPreview(): void
    {
        if ($this->token !== '') {
            Cache::forget($this->key());
        }
        $this->reset('token', 'rows', 'thumbnails', 'saved');
    }

    private function key(): string
    {
        return 'product-image-links:'.auth()->id().':'.session()->getId().':'.$this->token;
    }

    public function exportProducts(): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);
        app(ProductAuthorization::class)->authorize(auth()->user(), ProductPermission::Export);
        $blankOnly = $this->blankOnly;
        $user = auth()->user();

        return response()->streamDownload(function () use ($blankOnly, $user): void {
            $stream = fopen('php://output', 'wb');
            fputcsv($stream, ['sku', 'title', 'image_link'], escape: '');
            $query = Product::query()->products()->select(['id', 'sku', 'name', 'internal_display_title']);
            app(ProductAuthorization::class)->applyVisibilityScope($query, $user);
            if ($blankOnly) {
                $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('product_images')->whereColumn('product_id', 'products.id'));
            }
            foreach ($query->orderBy('id')->lazyById() as $product) {
                if (app(ProductAuthorization::class)->allows($user, ProductPermission::Update, $product)) {
                    fputcsv($stream, [$product->sku, $product->internal_display_title ?: $product->name, ''], escape: '');
                }
            }
            fclose($stream);
        }, 'product-image-links.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function previewImport(ProductImageLinkImport $imports): void
    {
        abort_unless(static::canAccess(), 403);
        $this->clearPreview();
        $this->validate(['csv' => ['required', 'file', 'extensions:csv', 'max:4096']]);
        $batch = $imports->preview($imports->mappings($this->csv), auth()->user());
        $this->rows = $batch['rows'];
        foreach ($batch['images'] as $url => $image) {
            $small = imagescale(imagecreatefromstring(base64_decode($image)), 80, 80);
            ob_start();
            imagejpeg($small);
            $this->thumbnails[$url] = base64_encode(ob_get_clean());
        }
        $this->token = (string) Str::uuid();
        Cache::put($this->key(), ['batch' => $batch, 'hash' => hash_file('sha256', $this->csv->getRealPath())], now()->addMinutes(15));
    }

    public function applyImport(ProductImageLinkImport $imports): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate(['csv' => ['required', 'file', 'extensions:csv', 'max:4096']]);
        $cached = $this->token ? Cache::get($this->key()) : null;
        if (! $cached || $cached['hash'] !== hash_file('sha256', $this->csv->getRealPath())) {
            throw ValidationException::withMessages(['csv' => 'Preview the file again. Previews expire after 15 minutes.']);
        }
        // Persist the validated preview copy. No second network request can change the approved image.
        $this->saved = $imports->apply($cached['batch'], auth()->user());
        Cache::forget($this->key());
        $this->token = '';
    }
}
