<?php

namespace App\Filament\Resources\Products\Pages;

use App\Enums\EmployeeRole;
use App\Enums\ProductPermission;
use App\Filament\Resources\Products\ProductResource;
use App\Models\User;
use App\Services\Authorization\ProductAuthorization;
use App\Services\Products\ProductListingReadBatch;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\Paginator;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    public function rendering(): void
    {
        if (($actor = auth()->user()) instanceof User) {
            $records = $this->getTableRecords();
            app(ProductListingReadBatch::class)->begin($actor, $records instanceof Paginator
                ? $records->getCollection() : $records);
        }
    }

    public function rendered(): void
    {
        app(ProductListingReadBatch::class)->end();
    }

    public function exception($exception, $stopPropagation): void
    {
        app(ProductListingReadBatch::class)->end();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importProducts')->label('Import Products')->icon('heroicon-o-arrow-up-tray')->url(ProductResource::getUrl('import'))
                ->visible(fn (): bool => ($user = auth()->user()) instanceof User
                    && in_array($user->employee?->role, [EmployeeRole::Owner, EmployeeRole::Admin], true)
                    && app(ProductAuthorization::class)->allows($user, ProductPermission::Create)),
            Action::make('importPhotos')->label('Import photos')->url(ProductResource::getUrl('import-photos'))->visible(fn (): bool => ImportProductPhotos::canAccess()),
            Action::make('imageLinks')->label('Image links')->url(ProductResource::getUrl('image-links'))->visible(fn (): bool => ImportProductImageLinks::canAccess()),
            CreateAction::make()->label('New Product'),
        ];
    }
}
