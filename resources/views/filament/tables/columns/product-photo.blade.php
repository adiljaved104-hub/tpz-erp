@if($getRecord()->has_product_photo)
    @include('components.products.detail-picture', [
        'productId' => $getRecord()->id,
        'productName' => $getRecord()->name,
        'listPreview' => true,
    ])
@endif
