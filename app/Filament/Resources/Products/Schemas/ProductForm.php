<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Actions\Catalog\CreateProductBrand;
use App\Actions\Catalog\CreateProductCategory;
use App\DTOs\Catalog\CreateCatalogItemData;
use App\Enums\CatalogPermission;
use App\Enums\ProductCondition;
use App\Enums\ProductPermission;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Authorization\CatalogAuthorization;
use App\Services\Authorization\ProductAuthorization;
use App\Services\ProductIntelligence\ProductDuplicateGuard;
use App\Services\Products\ProductImageService;
use App\Services\Products\ProductResponsibilityPreviewService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components(self::components());
    }

    /** Shared form for full-page creation and the Sales Workspace Products tab. */
    public static function components(): array
    {
        return [

            // =========================
            // Basic Information
            // =========================

            TextInput::make('sku')
                ->label('SKU')
                ->disabled()
                ->dehydrated(false)
                ->placeholder('Auto Generated')
                ->maxLength(100),

            TextInput::make('name')
                ->label('Product Name')
                ->required()
                ->maxLength(255)
                ->live(debounce: 500),

            FileUpload::make('product_image')
                ->label('Product Picture (optional)')
                ->image()
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->maxSize(5120)
                ->storeFiles(false)
                ->imagePreviewHeight('130')
                ->helperText('JPG, PNG or WebP, up to 5 MB. Automatically fitted to 800 × 800 without stretching or cropping. Upload a new picture to replace the existing one.')
                ->columnSpanFull(),

            ViewField::make('image_link_fetch')
                ->view('filament.resources.products.pages.product-image-link-field')
                ->dehydrated(false)
                ->visible(fn (string $operation): bool => $operation === 'edit')
                ->columnSpanFull(),

            Placeholder::make('current_product_image')
                ->label('Current picture')
                ->visible(fn (?Product $record): bool => $record?->exists && app(ProductImageService::class)->exists($record->id))
                ->content(fn (?Product $record): HtmlString => new HtmlString($record?->exists
                    ? '<img src="'.e(route('product-images.show', $record->id)).'" alt="Current product picture" width="130" height="130" style="object-fit:contain;border-radius:8px;background:white">'
                    : ''))
                ->columnSpanFull(),

            Checkbox::make('remove_product_image')
                ->label('Remove existing product picture')
                ->visible(fn (?Product $record): bool => $record?->exists && app(ProductImageService::class)->exists($record->id))
                ->default(false)
                ->columnSpanFull(),

            Select::make('brand_id')
                ->label('Brand')
                ->options(fn (?Product $record): array => self::brandOptions($record))
                ->searchable()
                ->preload()
                ->required()
                ->live()
                ->createOptionForm([TextInput::make('name')->required()->maxLength(255)])
                ->createOptionAction(fn (Action $action): Action => $action->visible(fn (): bool => self::catalogAllowed(CatalogPermission::BrandManage)))
                ->createOptionUsing(fn (array $data): int => app(CreateProductBrand::class)->handle(new CreateCatalogItemData($data['name']), auth()->user())->id),

            Select::make('category_id')
                ->label('Category')
                ->options(fn (?Product $record): array => self::categoryOptions($record))
                ->searchable()
                ->preload()
                ->required()
                ->createOptionForm([TextInput::make('name')->required()->maxLength(255)])
                ->createOptionAction(fn (Action $action): Action => $action->visible(fn (): bool => self::catalogAllowed(CatalogPermission::CategoryManage)))
                ->createOptionUsing(fn (array $data): int => app(CreateProductCategory::class)->handle(new CreateCatalogItemData($data['name']), auth()->user())->id),

            TextInput::make('model')
                ->label('Model Number')
                ->live(debounce: 500),

            Select::make('condition')
                ->options(self::conditionOptions())
                ->default(ProductCondition::New->value)
                ->required(),

            // =========================
            // Specifications
            // =========================

            TextInput::make('processor')
                ->label('Processor (Legacy / Compatibility)')
                ->helperText('Existing Products may continue using this field. Prefer the structured processor fields below.')
                ->live(debounce: 500),

            TextInput::make('processor_class')
                ->label('Processor Class')
                ->placeholder('Core i5')
                ->live(debounce: 500),

            TextInput::make('processor_model')
                ->label('Processor Model')
                ->placeholder('i5-1334U')
                ->live(debounce: 500),

            TextInput::make('processor_generation')
                ->label('Processor Generation')
                ->placeholder('13th Gen')
                ->live(debounce: 500),

            TextInput::make('ram')
                ->label('RAM')
                ->live(debounce: 500),

            TextInput::make('storage')
                ->label('Storage')
                ->live(debounce: 500),

            TextInput::make('screen_size')
                ->label('Screen Size')
                ->live(debounce: 500),

            TextInput::make('graphics')
                ->label('Graphics')
                ->live(debounce: 500),

            TextInput::make('color')
                ->label('Color')
                ->live(debounce: 500),

            Select::make('touch_screen')
                ->label('Touch Screen')
                ->options(['1' => 'Yes', '0' => 'No'])
                ->placeholder('Not specified')
                ->native(false)
                ->live(),

            Select::make('is_convertible_360')
                ->label('360 / Convertible')
                ->options(['1' => 'Yes', '0' => 'No'])
                ->placeholder('Not specified')
                ->native(false)
                ->live(),

            TextInput::make('accounting_title_override')
                ->label('Accounting Title Override')
                ->helperText('Optional. Leave blank to use the deterministic generated title.')
                ->maxLength(255),

            TextInput::make('website_title_override')
                ->label('Website Title Override')
                ->helperText('Optional. Leave blank to use the deterministic generated title.')
                ->maxLength(255),

            Placeholder::make('operational_display_preview')
                ->dehydrated(false)
                ->label('Internal operational display preview')
                ->content(function (Get $get): HtmlString {
                    $attributes = [];
                    foreach (['name', 'model', 'processor', 'processor_class', 'processor_model', 'processor_generation', 'ram', 'storage', 'screen_size', 'graphics', 'color', 'touch_screen', 'internal_display_title', 'manufacturer_part_number', 'upc'] as $field) {
                        $attributes[$field] = $get($field);
                    }
                    $attributes['brand'] = filled($get('brand_id'))
                        ? ProductBrand::query()->whereKey($get('brand_id'))->value('name') : null;

                    return new HtmlString(view('components.products.operational-display', [
                        'product' => new Product($attributes),
                    ])->render());
                })
                ->helperText('Read-only preview from recorded specifications. Original title and official document descriptions remain unchanged.')
                ->columnSpanFull(),

            TextInput::make('internal_display_title')
                ->label('Internal Display Title Override')
                ->helperText('Operational display only. Does not replace the original product name or official document descriptions.')
                ->maxLength(255)
                ->live(debounce: 500),

            TextInput::make('manufacturer_part_number')
                ->label('Manufacturer Part Number')
                ->maxLength(255)
                ->live(debounce: 500),

            TextInput::make('upc')
                ->label('UPC / Barcode Identifier')
                ->helperText('Enter the actual identifier, preserving leading zeroes.')
                ->maxLength(64)
                ->live(debounce: 500),

            Placeholder::make('possible_duplicates')
                ->label('Possible Duplicate Products')
                ->content(fn (Get $get, ?Product $record): HtmlString => self::duplicateWarning($get, $record))
                ->visible(fn (Get $get, ?Product $record): bool => self::duplicateReviewRequired($get, $record))
                ->columnSpanFull(),

            Checkbox::make('duplicate_override_confirmed')
                ->label('Save Anyway')
                ->helperText('Confirm that you reviewed the matching Products and still need a separate catalog record.')
                ->visible(fn (Get $get, ?Product $record): bool => self::duplicateReviewRequired($get, $record))
                ->required(fn (Get $get, ?Product $record): bool => self::duplicateReviewRequired($get, $record))
                ->columnSpanFull(),

            Textarea::make('duplicate_override_reason')
                ->label('Reason to Continue With a Separate Product')
                ->helperText('Required when a normalized title or likely duplicate is found. The decision is recorded in the Activity Log.')
                ->rows(2)
                ->maxLength(500)
                ->required(fn (Get $get, ?Product $record): bool => self::duplicateReviewRequired($get, $record))
                ->visible(fn (Get $get, ?Product $record): bool => self::duplicateReviewRequired($get, $record))
                ->columnSpanFull(),

            Placeholder::make('responsibility_visibility_warning')
                ->label('Product Responsibility Warning')
                ->content('Review Product responsibilities: this product may be outside your current assignments and may not appear in your Product list.')
                ->visible(fn (Get $get, ?Product $record): bool => ! self::responsibilityVisible($get, $record))
                ->columnSpanFull(),

            Checkbox::make('responsibility_override_confirmed')
                ->label('Save Anyway')
                ->helperText('I reviewed the Product responsibility warning and confirm that this Product should still be saved.')
                ->visible(fn (Get $get, ?Product $record): bool => ! self::responsibilityVisible($get, $record))
                ->required(fn (Get $get, ?Product $record): bool => ! self::responsibilityVisible($get, $record))
                ->columnSpanFull(),

            // =========================
            // Business Information
            // =========================

            TextInput::make('warranty')
                ->label('Warranty (months)')
                ->numeric()
                ->integer()
                ->minValue(0)
                ->maxValue(600)
                ->default(12)
                ->required(),

            TextInput::make('cost_price')
                ->label('Cost Price')
                ->numeric()
                ->step(0.0001)
                ->prefix('AED')
                ->nullable()
                ->visible(fn (?Product $record): bool => self::allowed(ProductPermission::ViewCostPrice, $record))
                ->disabled(fn (?Product $record): bool => ! self::allowed(ProductPermission::EditCostPrice, $record))
                ->dehydrated(fn (?Product $record): bool => self::allowed(ProductPermission::EditCostPrice, $record)),

            TextInput::make('selling_price')
                ->label('Selling Price')
                ->numeric()
                ->step(0.01)
                ->prefix('AED')
                ->default(0)
                ->required()
                ->visible(fn (?Product $record): bool => self::allowed(ProductPermission::ViewSellingPrice, $record))
                ->disabled(fn (?Product $record): bool => ! self::allowed(ProductPermission::EditSellingPrice, $record))
                ->dehydrated(fn (?Product $record): bool => self::allowed(ProductPermission::EditSellingPrice, $record)),

            Textarea::make('description')
                ->rows(5)
                ->columnSpanFull(),

        ];
    }

    /** @return array<string, string> */
    private static function conditionOptions(): array
    {
        return collect(ProductCondition::cases())
            ->mapWithKeys(fn (ProductCondition $condition): array => [$condition->value => $condition->label()])
            ->all();
    }

    private static function allowed(ProductPermission $permission, ?Product $product = null): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(ProductAuthorization::class)->allows($user, $permission, $product);
    }

    /** @return array<int, string> */
    private static function brandOptions(?Product $record): array
    {
        return ProductBrand::query()->where(function ($query) use ($record): void {
            $query->where('status', true);
            if ($record?->brand_id !== null) {
                $query->orWhere('id', $record->brand_id);
            }
        })->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    private static function categoryOptions(?Product $record): array
    {
        return ProductCategory::query()->where(function ($query) use ($record): void {
            $query->where('status', true);
            if ($record?->category_id !== null) {
                $query->orWhere('id', $record->category_id);
            }
        })->orderBy('name')->pluck('name', 'id')->all();
    }

    private static function catalogAllowed(CatalogPermission $permission): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(CatalogAuthorization::class)->allows($user, $permission);
    }

    private static function duplicateCandidates(Get $get, ?Product $record)
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return collect();
        }

        return app(ProductDuplicateGuard::class)->candidates($user, self::attributesFromForm($get), $record?->id);
    }

    private static function duplicateReviewRequired(Get $get, ?Product $record): bool
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return false;
        }

        return app(ProductDuplicateGuard::class)->requiresReview($user, self::attributesFromForm($get), $record?->id);
    }

    private static function responsibilityVisible(Get $get, ?Product $record): bool
    {
        $user = auth()->user();
        if (! $user instanceof User || blank($get('brand_id')) || blank($get('category_id')) || blank($get('condition'))) {
            return true;
        }

        return app(ProductResponsibilityPreviewService::class)
            ->isVisible($user, self::attributesFromForm($get), $record?->id);
    }

    /** @return array<string, mixed> */
    private static function attributesFromForm(Get $get): array
    {
        return [
            'name' => $get('name'),
            'brand_id' => $get('brand_id'),
            'category_id' => $get('category_id'),
            'model' => $get('model'),
            'processor' => $get('processor'),
            'processor_class' => $get('processor_class'),
            'processor_model' => $get('processor_model'),
            'processor_generation' => $get('processor_generation'),
            'ram' => $get('ram'),
            'storage' => $get('storage'),
            'screen_size' => $get('screen_size'),
            'graphics' => $get('graphics'),
            'color' => $get('color'),
            'touch_screen' => $get('touch_screen'),
            'is_convertible_360' => $get('is_convertible_360'),
            'condition' => $get('condition'),
        ];
    }

    private static function duplicateWarning(Get $get, ?Product $record): HtmlString
    {
        $items = self::duplicateCandidates($get, $record)->map(function ($result): string {
            $reasons = collect($result->reasons)->reject->isConflict()->take(3)->pluck('message')->map('e')->implode(' ');
            $url = e(ProductResource::getUrl('view', ['record' => $result->productId]));

            return '<li class="min-w-0 rounded-lg border border-warning-200 p-3 dark:border-warning-700">'
                .'<div class="break-words font-medium">'.e($result->sku.' · '.$result->name).'</div>'
                .'<div class="break-words text-sm text-gray-600 dark:text-gray-300">'.e($result->classification->label()).' · '.$reasons.'</div>'
                .'<a class="mt-2 inline-flex text-sm font-medium text-primary-600 hover:underline" href="'.$url.'" target="_blank" rel="noopener">Review Product</a>'
                .'</li>';
        })->implode('');

        $user = auth()->user();
        $hiddenMatch = $user instanceof User && app(ProductDuplicateGuard::class)->hasUnreviewableExactTitle(
            $user, (string) $get('name'), $record?->id,
        );
        $privateMessage = $hiddenMatch
            ? '<p class="mt-3">An exact title match may exist outside your Product visibility scope. Its identity is hidden; contact an authorized reviewer.</p>'
            : '';

        return new HtmlString('<div class="min-w-0 rounded-xl bg-warning-50 p-4 text-sm dark:bg-warning-950/30"><p class="mb-3 font-medium">Review these existing Products before continuing. Nothing will be merged or changed automatically.</p><ul class="min-w-0 space-y-2">'.$items.'</ul>'.$privateMessage.'</div>');
    }
}
