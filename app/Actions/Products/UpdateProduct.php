<?php

namespace App\Actions\Products;

use App\DTOs\Products\UpdateProductData;
use App\Enums\ProductCondition;
use App\Enums\ProductPermission;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\ProductAuthorization;
use App\Services\ProductIntelligence\ProductDuplicateGuard;
use App\Services\Products\ProductImageService;
use App\Services\Products\ProductResponsibilityPreviewService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateProduct
{
    public function __construct(
        private readonly ProductAuthorization $authorization,
        private readonly ActivityLogger $activity,
        private readonly ProductDuplicateGuard $duplicates,
        private readonly ProductResponsibilityPreviewService $responsibilityPreview,
    ) {}

    public function handle(Product $product, UpdateProductData $data, User $actor): Product
    {
        $this->authorization->authorize($actor, ProductPermission::Update, $product);
        $this->authorizeFinancialFields($data, $actor, $product);
        $image = app(ProductImageService::class)->normalize($data->productImage);
        $validated = Validator::make($this->attributes($data), $this->rules($data))->validate();
        $withinResponsibility = $this->responsibilityPreview->isVisible($actor, $validated, $product->id);
        if (! $withinResponsibility && ! $data->responsibilityOverrideConfirmed) {
            throw ValidationException::withMessages([
                'responsibility_override_confirmed' => 'Review the Product visibility warning and explicitly confirm Save Anyway.',
            ]);
        }

        return DB::transaction(function () use ($product, $data, $validated, $actor, $withinResponsibility, $image): Product {
            // Serialize Product updates with creation validation to prevent concurrent duplicate variants.
            DB::table('reference_sequences')->where('key', 'product_sku')->lockForUpdate()->first();

            $duplicateCandidates = $this->duplicates->validateContinuation($actor, [
                ...$validated,
                'duplicate_override_reason' => $data->duplicateOverrideReason,
            ], $product->id, $data->duplicateOverrideConfirmed);
            $hiddenExactTitleMatch = $this->duplicates->hasUnreviewableExactTitle($actor, $validated['name'], $product->id);

            $product = Product::query()->lockForUpdate()->findOrFail($product->getKey());
            $brand = ProductBrand::query()->lockForUpdate()->findOrFail($validated['brand_id']);
            $category = ProductCategory::query()->lockForUpdate()->findOrFail($validated['category_id']);

            if ((! $brand->status && $brand->id !== $product->brand_id)
                || (! $category->status && $category->id !== $product->category_id)) {
                throw ValidationException::withMessages(['brand_id' => 'Only active catalog values may be newly assigned.']);
            }

            $attributes = collect($validated)->except(['cost_price', 'selling_price'])->all();
            $attributes['brand'] = $brand->name;
            $attributes['category'] = $category->name;

            if ($data->costPriceProvided) {
                $attributes['cost_price'] = $validated['cost_price'];
            }

            if ($data->sellingPriceProvided) {
                $attributes['selling_price'] = $validated['selling_price'];
            }

            $displayBefore = $product->only(['internal_display_title', 'manufacturer_part_number', 'upc']);
            $product->forceFill($attributes);
            $changed = array_keys($product->getDirty());
            $product->save();

            $financial = array_values(array_intersect($changed, ['cost_price', 'selling_price']));
            $operational = array_values(array_diff($changed, ['cost_price', 'selling_price']));

            if ($operational !== []) {
                $this->activity->log('product.updated', $actor, $product, ['changed_fields' => $operational]);
            }

            $displayChanges = array_values(array_intersect($changed, array_keys($displayBefore)));
            if ($displayChanges !== []) {
                $this->activity->log('product.operational_display_changed', $actor, $product, [
                    'before' => array_intersect_key($displayBefore, array_flip($displayChanges)),
                    'after' => $product->only($displayChanges),
                ]);
            }

            if ($financial !== []) {
                $this->activity->log('product.financial_fields_changed', $actor, $product, ['changed_fields' => $financial]);
            }

            if ($duplicateCandidates->isNotEmpty() || $hiddenExactTitleMatch) {
                $this->activity->log('product.duplicate_warning_overridden', $actor, $product, [
                    'candidate_product_ids' => $duplicateCandidates->pluck('productId')->all(),
                    'classifications' => $duplicateCandidates->pluck('classification')->map->value->all(),
                    'unreviewable_exact_title_match' => $hiddenExactTitleMatch,
                    'reason' => trim((string) $data->duplicateOverrideReason),
                ]);
            }

            if (! $withinResponsibility) {
                $this->activity->log('product.responsibility_visibility_override_confirmed', $actor, $product, [
                    'brand_id' => $product->brand_id,
                    'category_id' => $product->category_id,
                    'condition' => $product->condition?->value,
                ]);
            }

            app(ProductImageService::class)->persist($product, $actor, $image, $data->removeProductImage);

            return $product;
        });
    }

    private function authorizeFinancialFields(UpdateProductData $data, User $actor, Product $product): void
    {
        if ($data->costPriceProvided) {
            $this->authorization->authorize($actor, ProductPermission::EditCostPrice, $product);
        }

        if ($data->sellingPriceProvided) {
            $this->authorization->authorize($actor, ProductPermission::EditSellingPrice, $product);
        }
    }

    /** @return array<string, mixed> */
    private function attributes(UpdateProductData $data): array
    {
        return [
            'name' => trim($data->name),
            'brand_id' => $data->brandId,
            'category_id' => $data->categoryId,
            'condition' => $data->condition instanceof ProductCondition ? $data->condition->value : $data->condition,
            'model' => $this->nullable($data->model),
            'processor' => $this->nullable($data->processor),
            'processor_class' => $this->nullable($data->processorClass),
            'processor_model' => $this->nullable($data->processorModel),
            'processor_generation' => $this->nullable($data->processorGeneration),
            'ram' => $this->nullable($data->ram),
            'storage' => $this->nullable($data->storage),
            'screen_size' => $this->nullable($data->screenSize),
            'graphics' => $this->nullable($data->graphics),
            'color' => $this->nullable($data->color),
            'touch_screen' => $data->touchScreen,
            'is_convertible_360' => $data->isConvertible360,
            'accounting_title_override' => $this->nullable($data->accountingTitleOverride),
            'website_title_override' => $this->nullable($data->websiteTitleOverride),
            ...($data->displayMetadataProvided ? [
                'internal_display_title' => $this->nullable($data->internalDisplayTitle),
                'manufacturer_part_number' => $this->nullable($data->manufacturerPartNumber),
                'upc' => $this->nullable($data->upc),
            ] : []),
            'warranty' => $data->warranty,
            'cost_price' => $data->costPrice,
            'selling_price' => $data->sellingPrice,
            'description' => $this->nullable($data->description),
        ];
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(UpdateProductData $data): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'brand_id' => ['required', 'integer', Rule::exists('product_brands', 'id')],
            'category_id' => ['required', 'integer', Rule::exists('product_categories', 'id')],
            'condition' => ['required', Rule::enum(ProductCondition::class)],
            'model' => ['nullable', 'string', 'max:255'],
            'processor' => ['nullable', 'string', 'max:255'],
            'processor_class' => ['nullable', 'string', 'max:255'],
            'processor_model' => ['nullable', 'string', 'max:255'],
            'processor_generation' => ['nullable', 'string', 'max:255'],
            'ram' => ['nullable', 'string', 'max:255'],
            'storage' => ['nullable', 'string', 'max:255'],
            'screen_size' => ['nullable', 'string', 'max:255'],
            'graphics' => ['nullable', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:255'],
            'touch_screen' => ['nullable', 'boolean'],
            'is_convertible_360' => ['nullable', 'boolean'],
            'accounting_title_override' => ['nullable', 'string', 'max:255'],
            'website_title_override' => ['nullable', 'string', 'max:255'],
            'internal_display_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'manufacturer_part_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'upc' => ['sometimes', 'nullable', 'string', 'max:64'],
            'warranty' => ['required', 'integer', 'min:0', 'max:600'],
            'cost_price' => $data->costPriceProvided
                ? ['nullable', 'regex:/^\d{1,11}(?:\.\d{1,4})?$/']
                : ['nullable'],
            'selling_price' => $data->sellingPriceProvided
                ? ['required', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/']
                : ['nullable'],
            'description' => ['nullable', 'string', 'max:10000'],
        ];
    }

    private function nullable(?string $value): ?string
    {
        return filled($value) ? trim($value) : null;
    }
}
