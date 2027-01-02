@php
    $recentReturns = \App\Filament\Resources\CustomerReturns\CustomerReturnResource::getEloquentQuery()
        ->with('order:id,reference,warehouse_id,marketplace_platform_id,web_sales_channel,handled_by_employee_id')->withSum('items','return_quantity')->latest('id')->limit(5)->get();
@endphp
<section class="tpz-native-list-panel">
    <div class="tpz-native-panel-title"><h2>Recent Customer Returns</h2><small>Latest authorized records · all dates</small></div>
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead><tr>
                @foreach(['Reference','Sales Order','Platform','Product','Units','Return Date','Status','Actions'] as $heading)
                    <th class="p-3 whitespace-nowrap">{{ $heading }}</th>
                @endforeach
            </tr></thead>
            <tbody>
            @forelse($recentReturns as $return)
                @can('view',$return)
                <tr wire:key="recent-return-{{ $return->id }}" class="border-t dark:border-gray-700">
                    <td class="p-3 whitespace-nowrap"><button type="button" class="text-primary-600 font-semibold" wire:click="openWorkspaceRecordDialog('customer-returns','process',{{ $return->id }})">{{ $return->reference }}</button></td>
                    <td class="p-3 whitespace-nowrap">
                    @if($return->order && auth()->user()->can('view',$return->order))
                        <button type="button" wire:click="openWorkspaceRecordDialog('{{ $return->order->web_sales_channel ? 'web-sales-orders' : 'orders' }}','process',{{ $return->order_id }})">{{ $return->order->reference }}</button>
                    @else
                        {{ $return->order?->reference }}
                    @endif
                    </td>
                    <td class="p-3">{{ $return->platform?->name ?: 'Manual' }}</td>
                    <td class="p-3">{{ $return->displayItems->pluck('sku_snapshot')->join(', ') }}</td>
                    <td class="p-3">{{ $return->items_sum_return_quantity }}</td>
                    <td class="p-3 whitespace-nowrap">{{ app(\App\Services\UserTimezoneResolver::class)->date($return->reported_at,auth()->user())->format('d M Y') }}</td>
                    <td><x-filament::badge :color="$return->status->getColor()">{{ $return->status->label() }}</x-filament::badge></td>
                    <td class="p-3"><x-filament::button size="sm" wire:click="openWorkspaceRecordDialog('customer-returns','process',{{ $return->id }})">View &amp; process</x-filament::button></td>
                </tr>
                @endcan
            @empty
                <tr><td colspan="8" class="p-3">No recent returns.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>
