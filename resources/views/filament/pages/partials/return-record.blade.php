
<x-filament-panels::page>
@php
$r=$this->getRecord();
$r->loadMissing(['items.marketplaceDispositions','items.removalItems.removal.destinationWarehouse','items.removalItems.quantityEvents','statusEvents.actor','platform','fulfillmentWarehouse','receivingWarehouse','order']);
$financial=app(\App\Services\Authorization\CustomerReturnAuthorization::class)->allows(auth()->user(),\App\Enums\CustomerReturnPermission::ViewRefundAmount,$r);
$entries=$financial?\Illuminate\Support\Facades\DB::table('return_refund_entries as e')->join('users as u','u.id','=','e.actor_id')->where('e.customer_return_id',$r->id)->orderByDesc('e.id')->get(['e.kind','e.amount','e.effective_date','e.reference','e.note','e.reverses','u.name']):collect();
$intake=\Illuminate\Support\Facades\DB::table('return_refund_assessments')->where('customer_return_id',$r->id)->value('intake');
$groups=$intake?json_decode($intake,true):[];
@endphp
@include('filament.pages.partials.returns-styles')
<div class="tpz-native-sales-record tpz-return-ui" x-data="{section:'summary'}">
<nav class="tpz-workspace-tabs mb-4" aria-label="Return detail sections">
@foreach(['summary'=>'Summary & items','custody'=>'Custody & receipt','qc'=>'QC & evidence','history'=>'Activity']+($financial?['refund'=>'Refund history']:[]) as $key=>$label)
<button type="button" class="tpz-workspace-tab" :class="{ 'is-active': section==='{{ $key }}' }" :aria-selected="section==='{{ $key }}'" @click="section='{{ $key }}'">{{ $label }}</button>
@endforeach
</nav>
<section x-show="section==='summary'" class="tpz-sales-chart-card">
<h2>Return summary</h2><div class="grid grid-cols-2 gap-3 my-4">
@foreach(['Sales Order'=>$r->order?->reference,'Customer'=>$r->order?->customer_name,'Platform'=>$r->platform?->name??'Manual','Original fulfillment'=>$r->fulfillmentWarehouse?->name,'Return date'=>app(\App\Services\UserTimezoneResolver::class)->format($r->reported_at,'d M Y'),'Company receipt'=>app(\App\Services\UserTimezoneResolver::class)->format($r->received_at,'d M Y')] as $label=>$value)
<div><small class="return-muted">{{ $label }}</small><p>{{ $value?:'—' }}</p></div>
@endforeach
</div>
<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr><th class="p-2 text-left">Product / SKU</th><th>Units</th><th>Reported condition</th><th>Reason</th></tr></thead><tbody>
@foreach($r->items as $item)<tr><td class="p-2"><x-products.operational-snapshot :original-title="$item->product_name_snapshot"/><small>{{ $item->sku_snapshot }}</small></td><td>{{ $item->return_quantity }}</td><td>@if(isset($groups[$item->order_fulfillment_item_id]))Sellable {{ $groups[$item->order_fulfillment_item_id]['sellable'] }} / Non-Sellable {{ $groups[$item->order_fulfillment_item_id]['non_sellable'] }}@else Not recorded @endif</td><td>{{ $item->return_reason->label() }}</td></tr>@endforeach
</tbody></table></div>
</section>
<section x-show="section==='custody'" class="tpz-sales-chart-card">
<h2>Marketplace disposition & physical receipt</h2><p class="return-muted my-3">{{ app(\App\Services\Returns\CustomerReturnReadService::class)->returnHandlingGuidance($r->fulfillmentWarehouse) }}</p>
@foreach($r->items as $item)
<h3 class="font-semibold mt-4">{{ $item->sku_snapshot }} · {{ $item->product_name_snapshot }}</h3>
@foreach($item->marketplaceDispositions as $d)<div class="return-kv"><span>{{ str($d->result instanceof \BackedEnum?$d->result->value:$d->result)->replace('_',' ')->headline() }} at {{ $r->fulfillmentWarehouse?->name }}</span><strong>{{ $d->quantity }} units · {{ app(\App\Services\UserTimezoneResolver::class)->format($d->disposed_at,'d M Y') }}</strong></div>@endforeach
@forelse($item->removalItems as $line)<div class="return-kv"><span>{{ $line->removal->reference }} → {{ $line->removal->destinationWarehouse?->name }}<br>{{ $line->removal->status->label() }}</span><span>Requested {{ $line->quantity }} · dispatched {{ $line->dispatched_quantity }} · received {{ $line->received_quantity }} · cancelled {{ $line->quantityEvents->where('event_type','cancel')->sum('quantity') }}</span></div>
@empty<p class="return-muted">No removal for this line. Company stock is credited only through actual receipt and required QC.</p>@endforelse
@endforeach
</section>
<section x-show="section==='qc'">
@include('returns.qc-results',['getRecord'=>fn()=>$r])
<div class="tpz-sales-chart-card mt-4"><h2>Evidence</h2>@include('returns.evidence-gallery',['getRecord'=>fn()=>$r])</div>
</section>
<section x-show="section==='history'" class="tpz-sales-chart-card"><h2>Return activity</h2>
@forelse($r->statusEvents as $event)<div class="return-kv"><span>{{ $event->to_status->label() }} · {{ $event->actor?->name }}</span><span>{{ app(\App\Services\UserTimezoneResolver::class)->format($event->created_at,'d M Y H:i') }}</span></div>@empty<p>No status changes recorded.</p>@endforelse
</section>
@if($financial)<section x-show="section==='refund'" class="tpz-sales-chart-card"><h2>Refund journal</h2><p class="return-muted">Physical receipt and financial status are independent. Historical summaries remain read only where reconciliation is required.</p>
<p class="my-3">Recorded net · AED {{ number_format((float)($r->refund?->refund_amount??0),2) }}</p>
@forelse($entries as $entry)<div class="return-kv"><span>{{ str($entry->kind)->replace('_',' ')->headline() }} · AED {{ number_format($entry->amount,2) }}<br>{{ $entry->reference }} {{ $entry->note }}</span><span>{{ $entry->effective_date }}<br>{{ $entry->name }}@if($entry->reverses)<br>Reverses #{{ $entry->reverses }}@endif</span></div>@empty<p>No journal entries. Existing refund information is shown above.</p>@endforelse
</section>@endif
</div>
</x-filament-panels::page>
