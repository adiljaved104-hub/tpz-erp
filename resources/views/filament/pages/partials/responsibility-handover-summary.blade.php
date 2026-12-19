@php
    $ready = app(\App\Services\Responsibilities\ResponsibilityStockReconciliationService::class)->suggestedTargets($plan);
    $units = collect($plan)->whereIn('balance_id', array_keys($ready))->sum('quantity');
@endphp
<div class="space-y-3 text-sm">
    <div class="grid grid-cols-2 gap-3 md:grid-cols-3">
        <div><strong>{{ count($plan) }}</strong> stock rows reviewed</div>
        <div><strong>{{ $units }}</strong> units suggested automatically</div>
        <div><strong>{{ count($plan) - count($ready) }}</strong> exceptions retained</div>
    </div>
    <p>Suggestions use current operational scope, never default receipt ownership. Confirming applies all eligible suggestions and your explicit exception choices atomically. Any changed stock or authority stops the batch.</p>
    @if(count($plan))
        <table class="w-full table-fixed text-left text-xs">
            <thead><tr><th class="w-2/5 py-2">Product / SKU / location</th><th class="w-1/6 py-2">Custody</th><th class="py-2">Handover / exception</th></tr></thead>
            <tbody>
                @foreach($plan as $row)
                    <tr class="border-t border-gray-200 dark:border-gray-700">
                        <td class="break-words py-2 pr-2">
                            @if(filled($productNames[$row['product_id']] ?? null))
                                <strong>{{ $productNames[$row['product_id']] }}</strong><br>
                            @endif
                            {{ $row['sku'] }}<br>{{ $row['warehouse'] }}<br>{{ ucfirst($row['condition'] ?? '') }}
                        </td>
                        <td class="py-2 pr-2">{{ $row['quantity'] }} held<br>{{ $row['reserved'] }} reserved</td>
                        <td class="break-words py-2">
                            @if(isset($ready[$row['balance_id']]))
                                {{ $row['destinations'][0]['name'] }}: {{ $row['destinations'][0]['allocated_before'] }} → {{ $row['destinations'][0]['allocated_before'] + $row['quantity'] }}
                            @else
                                {{ implode('; ', $row['blocked']) ?: ($row['source_still_authorized'] ? 'Current holder still has matching scope — Owner review' : 'Multiple eligible successors — Owner review') }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
