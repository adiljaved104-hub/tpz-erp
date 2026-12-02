<div class="space-y-3">
    <p class="text-sm text-gray-600 dark:text-gray-300">Dry run of the first 50 products matching your current search, filters and responsibility scope. Generated displays are calculated without saving. Title-derived suggestions require manual verification in Product Edit; they are never automatically applied.</p>
    <div class="overflow-x-auto">
        <table class="tpz-workspace-table w-full">
            <thead><tr><th>SKU / Original Title</th><th>Generated Display</th><th>Review Required</th></tr></thead>
            <tbody>
                @forelse($products as $product)
                    @php
                        $formatter = app(\App\Services\Products\OperationalProductDisplay::class);
                        $display = $formatter->format($product);
                        $review = $formatter->review($product);
                    @endphp
                    <tr>
                        <td class="max-w-sm whitespace-normal break-words"><strong>{{ $product->sku }}</strong><p>{{ $product->name }}</p>
                            @if(\App\Filament\Resources\Products\ProductResource::canEdit($product))
                                <a class="text-primary-600 underline" href="{{ \App\Filament\Resources\Products\ProductResource::getUrl('edit', ['record' => $product]) }}" target="_blank" rel="noopener">Review verified attributes</a>
                            @endif
                        </td>
                        <td><x-products.operational-display :product="$product" /></td>
                        <td class="max-w-sm whitespace-normal text-xs">
                            @if($display['missing'])<p>Not recorded: {{ implode(', ', $display['missing']) }}</p>@endif
                            @foreach($review['suggestions'] as $field => $candidates)<p>Unverified {{ $field }} in original title: {{ implode(' / ', $candidates) }}</p>@endforeach
                            @if($review['ambiguous'])<p class="font-semibold text-amber-700 dark:text-amber-300">Multiple candidates — manual review: {{ implode(', ', $review['ambiguous']) }}</p>@endif
                            @if(!$display['missing'] && !$review['suggestions'])<span>Recorded specifications used.</span>@endif
                        </td>
                    </tr>
                @empty<tr><td colspan="3">No products in your authorized filtered scope.</td></tr>@endforelse
            </tbody>
        </table>
    </div>
</div>
