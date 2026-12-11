<div class="tpz-native-reservation-metrics" aria-label="Recorded reservation quantities">
    @foreach(['Reserved Qty' => $reservation->status->value === 'active' ? $reservation->quantity : 0, 'Released Qty' => $reservation->status->value === 'released' ? $reservation->quantity : 0, 'Fulfilled Qty' => $reservation->status->value === 'fulfilled' ? $reservation->quantity : 0] as $label => $quantity)
        <div><x-filament::icon icon="heroicon-o-cube" class="size-6"/><span>{{ $label }}</span><strong>{{ number_format($quantity) }}</strong></div>
    @endforeach
    <div><x-filament::icon icon="heroicon-o-bookmark" class="size-6"/><span>Status</span><strong>{{ $reservation->status->value === 'active' ? 'Active' : ucfirst($reservation->status->value) }}</strong></div>
</div>
