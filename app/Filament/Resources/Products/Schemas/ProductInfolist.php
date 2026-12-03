<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Enums\ProductCondition;
use App\Enums\ProductPermission;
use App\Enums\ProductStatus;
use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\ProductAuthorization;
use App\Services\Products\ProductImageService;
use App\Services\Products\ProductTitleService;
use App\Services\UserTimezoneResolver;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class ProductInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('product_picture')
                    ->label('Product Picture')
                    ->state(fn (Product $record): HtmlString => new HtmlString(app(ProductImageService::class)->exists($record->id)
                        ? '<img src="'.e(route('product-images.show', $record->id)).'" alt="Product picture" width="160" height="160" style="object-fit:contain;border-radius:8px;background:white">'
                        : 'No picture uploaded'))
                    ->columnSpanFull(),
                TextEntry::make('sku')
                    ->label('SKU'),
                TextEntry::make('name'),
                TextEntry::make('operational_display')
                    ->label('Internal Operational Display')
                    ->state(fn (Product $record): HtmlString => new HtmlString(view('components.products.operational-display', ['product' => $record])->render()))
                    ->columnSpanFull(),
                TextEntry::make('brandRelation.name')->label('Brand')->state(fn (Product $record): string => $record->displayBrandName()),
                TextEntry::make('categoryRelation.name')->label('Category')->state(fn (Product $record): string => $record->displayCategoryName()),
                TextEntry::make('model')
                    ->placeholder('-'),
                TextEntry::make('condition')
                    ->badge()
                    ->formatStateUsing(fn (ProductCondition $state): string => $state->label()),
                TextEntry::make('processor')
                    ->placeholder('-'),
                TextEntry::make('processor_class')->label('Processor Class')->placeholder('-'),
                TextEntry::make('processor_model')->label('Processor Model')->placeholder('-'),
                TextEntry::make('processor_generation')->label('Generation')->placeholder('-'),
                TextEntry::make('ram')
                    ->placeholder('-'),
                TextEntry::make('storage')
                    ->placeholder('-'),
                TextEntry::make('screen_size')
                    ->placeholder('-'),
                TextEntry::make('graphics')
                    ->placeholder('-'),
                TextEntry::make('color')
                    ->placeholder('-'),
                TextEntry::make('touch_screen')->label('Touch Screen')->formatStateUsing(fn (?bool $state): string => $state === null ? 'Not specified' : ($state ? 'Yes' : 'No')),
                TextEntry::make('is_convertible_360')->label('360 / Convertible')->formatStateUsing(fn (?bool $state): string => $state === null ? 'Not specified' : ($state ? 'Yes' : 'No')),
                TextEntry::make('accounting_title')->label('Accounting / Short Title')->state(fn (Product $record): string => app(ProductTitleService::class)->accounting($record))->columnSpanFull(),
                TextEntry::make('website_title')->label('Website / Customer Title')->state(fn (Product $record): string => app(ProductTitleService::class)->website($record))->columnSpanFull(),
                TextEntry::make('warranty')
                    ->formatStateUsing(fn (int $state): string => Product::warrantyLabel($state)),
                TextEntry::make('cost_price')
                    ->label('Cost Price')
                    ->money('AED', decimalPlaces: 2)
                    ->visible(fn (Product $record): bool => self::allowed(ProductPermission::ViewCostPrice, $record)),
                TextEntry::make('selling_price')
                    ->money('AED')
                    ->visible(fn (Product $record): bool => self::allowed(ProductPermission::ViewSellingPrice, $record)),
                TextEntry::make('description')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('status')
                    ->badge()
                    ->formatStateUsing(fn (ProductStatus $state): string => $state->label())
                    ->color(fn (ProductStatus $state): string => $state->color()),
                TextEntry::make('created_at')
                    ->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state))
                    ->placeholder('-'),
                TextEntry::make('updated_at')
                    ->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state))
                    ->placeholder('-'),
            ]);
    }

    private static function allowed(ProductPermission $permission, Product $product): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(ProductAuthorization::class)->allows($user, $permission, $product);
    }
}
