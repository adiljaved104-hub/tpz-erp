@php
    $formatter = app(\App\Services\Products\OperationalProductDisplay::class);
    $reviewRows = $products->map(fn ($product) => ['product' => $product, 'display' => $formatter->format($product)]);
    $reviewCounts = $reviewRows->countBy(fn ($row) => $row['display']['status']);
    $reviewLabels = ['success' => 'Complete', 'partial' => 'Partial', 'conflict' => 'Conflicts', 'fallback' => 'Original-title fallback'];
@endphp
<div class="tpz-display-review space-y-3" x-data="{ filter: 'all' }">
    <p class="text-sm text-gray-600 dark:text-gray-300">Read-only preview of up to 50 products in your authorized filtered scope. Recorded attributes take priority. Title-derived values are unverified presentation only and are never saved. Missing optional specifications are not extraction failures.</p>
    <div class="tpz-display-review-controls">
        <label class="text-sm">Show
            <select x-model="filter" aria-label="Filter product display results" class="rounded border-gray-300 bg-white text-gray-950 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
                <option value="all">All reviewed products ({{ $reviewRows->count() }})</option>
                @foreach($reviewLabels as $status => $label)<option value="{{ $status }}">{{ $label }} ({{ $reviewCounts->get($status, 0) }})</option>@endforeach
            </select>
        </label>
        <p class="text-xs" role="status">Reviewed: {{ $reviewRows->count() }} · @foreach($reviewLabels as $status => $label){{ $label }}: {{ $reviewCounts->get($status, 0) }}{{ $loop->last ? '' : ' · ' }}@endforeach</p>
    </div>
    <table class="tpz-workspace-table tpz-display-review-table">
        <thead><tr><th>SKU / Original Title</th><th>Proposed Compact Display</th><th>Evidence / Review</th></tr></thead>
        <tbody>
            @forelse($reviewRows as $row)
                @php($product = $row['product'])
                @php($display = $row['display'])
                <tr data-status="{{ $display['status'] }}" x-show="filter === 'all' || filter === $el.dataset.status">
                    <td data-label="SKU / Original Title"><strong>{{ $product->sku }}</strong><p>{{ $product->name }}</p>
                        @if(\App\Filament\Resources\Products\ProductResource::canEdit($product))
                            <a class="text-primary-600 underline" href="{{ \App\Filament\Resources\Products\ProductResource::getUrl('edit', ['record' => $product]) }}" target="_blank" rel="noopener">Review verified attributes</a>
                        @endif
                    </td>
                    <td data-label="Proposed Compact Display"><x-products.operational-display :display="$display" /></td>
                    <td data-label="Evidence / Review">
                        <p class="font-semibold">{{ $reviewLabels[$display['status']] }} · {{ str_replace('_', ' ', $display['profile']) }}</p>
                        @if($display['conflicts'])<p class="text-amber-700 dark:text-amber-300">Needs review: {{ implode(', ', $display['conflicts']) }}.</p>@endif
                        @if($display['fallback'])<p>Original title retained to avoid a misleading compact display.</p>@endif
                        @if($display['optional_missing'])<p class="text-gray-500 dark:text-gray-400">Optional / unavailable: {{ implode(', ', $display['optional_missing']) }}.</p>@endif
                        <details>
                            <summary>Attribute evidence ({{ count($display['sources']) }})</summary>
                            @foreach($display['sources'] as $field => $evidence)
                                <p><strong>{{ str_replace('_', ' ', $field) }}</strong>: {{ is_bool($evidence['value']) ? ($evidence['value'] ? 'Touch' : 'Non-Touch') : $evidence['value'] }} <span>{{ $evidence['source'] === 'recorded' ? '[Recorded]' : '[Title-derived]' }}</span></p>
                            @endforeach
                        </details>
                    </td>
                </tr>
            @empty<tr><td colspan="3">No products in your authorized filtered scope.</td></tr>@endforelse
        </tbody>
    </table>
</div>
