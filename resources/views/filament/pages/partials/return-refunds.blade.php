@php
$ledger=app(\App\Services\Returns\RefundWorkspace::class)->read(auth()->user(),$this->refundSearch,$this->refundFilter,$this->refundAge,$this->refundPage);
@endphp
<section class="tpz-native-list-panel tpz-return-ui">
<header class="tpz-native-panel-title"><h2>Accounts · Refunds</h2><small>Authorized finance scope · independent of physical receipt</small></header>
<p>Payment and receipt are independent. Aging starts when both a payment and a company receipt obligation exist.</p>
<div class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-4 my-4">
@foreach($ledger['labels'] as $i=>$label)
<button type="button" class="tpz-sales-kpi tpz-sales-kpi--{{ ['amber','green','violet','rose','blue','amber','green'][$i] }}" wire:click="filterRefunds('{{ $label }}')" aria-pressed="{{ $this->refundFilter===$label?'true':'false' }}">
<span class="tpz-sales-kpi-icon"><x-filament::icon icon="heroicon-o-banknotes" class="size-5"/></span><span class="tpz-sales-kpi-body"><span>{{ $label }}</span><strong>{{ $label==='Outstanding'?'AED '.number_format($ledger['stats']->outstanding,2):$ledger['stats']->{'n'.$i} }}</strong></span></button>
@endforeach
</div>
<div class="flex flex-wrap items-center gap-3">
<x-filament::input.wrapper><x-filament::input type="search" wire:model.live.debounce.400ms="refundSearch" placeholder="Return, order, customer, platform or employee"/></x-filament::input.wrapper>
<x-filament::input.wrapper><x-filament::input.select wire:model.live="refundAge" aria-label="Age"><option value="0">All ages</option>@foreach([7,14,30,60,90] as $days)<option value="{{ $days }}">{{ $days }}+ days outstanding</option>@endforeach</x-filament::input.select></x-filament::input.wrapper>
<x-filament::button color="gray" wire:click="filterRefunds('')">Clear filters</x-filament::button>
<strong>{{ $this->refundFilter }}</strong>
</div>
<div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr>
@foreach(['Return / Order','Customer / Platform','Handler','Physical status','Receipt / custody','Refund status','Recorded / due (AED)','Refund date / reference','Actions'] as $h)<th class="p-3">{{ $h }}</th>@endforeach
</tr></thead><tbody>
@forelse($ledger['rows'] as $row)
<tr class="border-t dark:border-gray-700" wire:key="refund-row-{{ $row->id }}">
<td class="p-3 whitespace-nowrap"><button class="font-bold text-primary-600" wire:click="openReturnQuickView('customer',{{ $row->id }})">{{ $row->reference }}</button><br>{{ $row->sale }}<br>{{ app(\App\Services\UserTimezoneResolver::class)->date($row->reported_at,auth()->user())->toDateString() }}</td>
<td>{{ $row->customer_name ?: '—' }}<br>{{ $row->platform ?: 'Manual' }}</td><td>{{ $row->employee }}</td>
<td>{{ \App\Enums\CustomerReturnStatus::from($row->status)->label() }}<br>{{ $row->received_at ? app(\App\Services\UserTimezoneResolver::class)->date($row->received_at,auth()->user())->toDateString() : '—' }}</td>
<td>{{ $row->transit>0?'In transit':($row->owed?($row->disposition?$row->source:'Awaiting company receipt'):($row->disposition?$row->source:'—')) }}
@if($row->owed && $row->refund_date)
<br>{{ (int)\Carbon\CarbonImmutable::parse(max($row->aging_date,substr($row->requested??$row->first_bad??$row->reported_at,0,10)))->diffInDays(today(),true) }} days outstanding
@endif</td>
<td><x-filament::badge>{{ $row->paid>0?($row->balance>0?'Partial':'Refunded'):($row->balance>0?'Pending':($row->ceiling===null?'Unassessed':'No balance')) }}</x-filament::badge>@if($row->review) Unverified report @endif @if($row->historical) Read only @endif</td>
<td>{{ number_format($row->paid,2) }} / {{ $row->ceiling===null?'—':number_format($row->balance,2) }}</td>
<td>{{ $row->refund_date }}<br>{{ $row->external_refund_reference }}
@if(isset($ledger['history'][$row->id]))<details><summary>History</summary>@foreach($ledger['history'][$row->id] as $entry)<p>#{{ $entry->id }} {{ str($entry->kind)->replace('_',' ')->headline() }} {{ $entry->amount }} · {{ $entry->effective_date }} · {{ $entry->method }} {{ $entry->reference }} · {{ $entry->name }} {{ $entry->note }}</p>@endforeach</details>@endif</td>
<td>@if(!$row->historical && $ledger['canPost'])<x-filament::button size="sm" wire:click="openRefund({{ $row->id }})">Manage</x-filament::button>@endif</td>
</tr>
@empty<tr><td colspan="9" class="p-4">No matching returns.</td></tr>@endforelse
</tbody></table></div>
@if($this->refundPage>1)<x-filament::button wire:click="$set('refundPage',{{ $this->refundPage-1 }})">Previous</x-filament::button>@endif
@if($ledger['rows']->hasMorePages())<x-filament::button wire:click="$set('refundPage',{{ $this->refundPage+1 }})">Next</x-filament::button>@endif
</section>
