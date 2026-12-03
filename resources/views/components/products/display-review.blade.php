<div class="space-y-3">
    <p class="text-sm text-gray-600 dark:text-gray-300">Dry run of the first 50 products in your authorized filtered scope. The proposed display automatically uses clear original-title specifications when recorded attributes are missing. Extracted values are display-only, not verified metadata, and are never saved. Conflicting or incomplete extraction retains the full original title.</p>
    <div class="overflow-x-auto">
        <table class="tpz-workspace-table w-full">
            <thead><tr><th>SKU / Original Title</th><th>Actual Proposed Display</th><th>Recorded / Title-derived Evidence</th></tr></thead>
            <tbody>
                @forelse($products as $product)
                    @php
                        $formatter = app(\App\Services\Products\OperationalProductDisplay::class);
                        $display = $formatter->format($product);
                    @endphp
                    <tr>
                        <td class="max-w-sm whitespace-normal break-words"><strong>{{ $product->sku }}</strong><p>{{ $product->name }}</p>
                            @if(\App\Filament\Resources\Products\ProductResource::canEdit($product))
                                <a class="text-primary-600 underline" href="{{ \App\Filament\Resources\Products\ProductResource::getUrl('edit', ['record' => $product]) }}" target="_blank" rel="noopener">Review verified attributes</a>
                            @endif
                        </td>
                        <td><x-products.operational-display :display="$display" /></td>
                        <td class="max-w-sm whitespace-normal text-xs">
                            @foreach($display['sources'] as $field => $evidence)
                                <p><strong>{{ str_replace('_', ' ', $field) }}</strong>: {{ is_bool($evidence['value']) ? ($evidence['value'] ? 'Touch' : 'Non-Touch') : $evidence['value'] }}
                                    <span>{{ $evidence['source'] === 'recorded' ? '(recorded attribute)' : '(extracted from original title — unverified)' }}</span></p>
                            @endforeach
                            @if($display['conflicts'])<p class="font-semibold text-amber-700 dark:text-amber-300">Conflicting / ambiguous: {{ implode(', ', $display['conflicts']) }}. Original title retained.</p>@endif
                            @if($display['fallback'])<p>Full original title fallback; no specifications are guessed or saved.</p>@endif
                            @if($display['missing'])<p>Unavailable: {{ implode(', ', $display['missing']) }}</p>@endif
                        </td>
                    </tr>
                @empty<tr><td colspan="3">No products in your authorized filtered scope.</td></tr>@endforelse
            </tbody>
        </table>
    </div>
</div>
