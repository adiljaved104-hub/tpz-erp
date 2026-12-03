<?php

namespace App\Filament\Resources\Products\Pages;

use App\Enums\ProductPermission;
use App\Services\Authorization\ProductAuthorization;
use App\Services\Products\ProductImageLinkFetcher;
use App\Services\Products\ProductImageService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait FetchesProductImageLinks
{
    public string $imageLink = '';

    public bool $useImageLink = false;

    public bool $replaceFromImageLink = false;

    #[Locked]
    public string $fetchedImageLink = '';

    #[Locked]
    public string $imageLinkPreview = '';

    #[Locked]
    public string $imageLinkPhotoHash = '';

    public function updatedImageLink(): void
    {
        $this->reset('useImageLink', 'replaceFromImageLink', 'fetchedImageLink', 'imageLinkPreview', 'imageLinkPhotoHash');
    }

    public function fetchImageLink(): void
    {
        app(ProductAuthorization::class)->authorize(auth()->user(), ProductPermission::Update, $this->record);
        $this->reset('useImageLink', 'replaceFromImageLink', 'fetchedImageLink', 'imageLinkPreview', 'imageLinkPhotoHash');
        $this->imageLinkPreview = app(ProductImageLinkFetcher::class)->fetch($this->imageLink);
        $this->fetchedImageLink = $this->imageLink;
        $this->imageLinkPhotoHash = $this->currentImageLinkPhotoHash();
    }

    private function currentImageLinkPhotoHash(): string
    {
        return hash('sha256', (string) DB::table('product_images')->where('product_id', $this->record->id)->value('jpeg_base64'));
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $this->useImageLink) {
            return $this->updateProduct($record, $data);
        }
        if ($this->fetchedImageLink !== $this->imageLink || $this->imageLinkPreview === ''
            || filled($data['product_image'] ?? null) || ($data['remove_product_image'] ?? false)) {
            throw ValidationException::withMessages(['imageLink' => 'Fetch the link again and choose either the fetched image or a manual upload/removal.']);
        }

        $updated = DB::transaction(function () use ($record, $data): Model {
            $record = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
            app(ProductAuthorization::class)->authorize(auth()->user(), ProductPermission::Update, $record);
            $photo = DB::table('product_images')->where('product_id', $record->id)->value('jpeg_base64');
            if ($this->currentImageLinkPhotoHash() !== $this->imageLinkPhotoHash || ($photo !== null && ! $this->replaceFromImageLink)) {
                throw ValidationException::withMessages(['imageLink' => 'The current picture needs explicit replacement approval. Fetch again if it changed.']);
            }
            $updated = $this->updateProduct($record, $data);
            app(ProductImageService::class)->persist($updated, auth()->user(), $this->imageLinkPreview);

            return $updated;
        }, 3);
        $this->reset('imageLink', 'useImageLink', 'replaceFromImageLink', 'fetchedImageLink', 'imageLinkPreview', 'imageLinkPhotoHash');

        return $updated;
    }
}
