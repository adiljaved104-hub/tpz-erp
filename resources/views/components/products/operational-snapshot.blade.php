@props(['snapshot' => [], 'originalTitle'])
<x-products.operational-display :display="app(\App\Services\Products\OperationalProductDisplay::class)->formatSnapshot($snapshot, $originalTitle)" />
