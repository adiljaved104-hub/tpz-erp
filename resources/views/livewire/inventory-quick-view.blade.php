<div class="tpz-b74-quick-view">
    <div class="tpz-b74-product"><img src="{{ route('product-images.show', $row->product_id) }}" alt="{{ $row->product?->sku }} photo" width="96" height="72" onerror="this.hidden=true" /><div><strong>{{ $row->product?->sku }}</strong><x-products.operational-display :product="$row->product" /></div></div>
    <p class="tpz-b74-note">Selected location: <strong>{{ $row->warehouse?->name }}</strong></p>
    <div class="tpz-b74-quick-totals"><div><small>On hand</small><strong>{{ $row->available_quantity }}</strong></div><div><small>Reserved</small><strong>{{ $row->reserved_quantity }}</strong></div><div><small>Available</small><strong>{{ $row->available_quantity - $row->reserved_quantity }}</strong></div>
        @if($buckets)<div><small>Damaged</small><strong>{{ $buckets->damaged_quantity }}</strong></div><div><small>QC pending</small><strong>{{ $buckets->qc_pending_quantity }}</strong></div>@endif
    </div>
    @if($breakdown)
        <h3>Employee allocations — {{ $row->warehouse?->name }}</h3>
        <div class="tpz-b74-table-scroll"><table class="tpz-workspace-table"><thead><tr><th>Stock holder</th><th>Allocated</th><th>Reserved</th><th>Available</th></tr></thead><tbody>
        @forelse($breakdown['lines'] as $line)<tr><td>{{ $line['label'] }}</td><td>{{ $line['allocated'] }}</td><td>{{ $line['reserved'] }}</td><td>{{ $line['sellable'] }}</td></tr>@empty<tr><td colspan="4">Holder details are outside your authorized scope.</td></tr>@endforelse
        </tbody></table></div>
        @if(! $breakdown['reconciled'])<p class="tpz-b74-note">Ledger reconciliation needs review. No allocation is inferred or changed.</p>@endif
    @endif
    <p class="tpz-b74-note">Allocations are included in on-hand stock; they are not additional physical units.</p>
</div>
