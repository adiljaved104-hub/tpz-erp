<x-filament-widgets::widget wire:poll.30s.visible>
    <div class="tpz-home-kpis" aria-label="Authorized responsibility overview">
        @foreach ($this->overviewStats() as $stat)
            <div class="tpz-home-kpi {{ ['blue', 'green', 'amber', 'indigo', 'blue', 'rose'][$loop->index] }}">
                <x-filament::icon :icon="$stat->getIcon()" class="h-6 w-6" />
                <div class="tpz-native-kpi-copy">
                    <span>{{ $stat->getLabel() }}</span>
                    <strong>{{ is_numeric($stat->getValue()) ? number_format($stat->getValue()) : $stat->getValue() }}</strong>
                </div>
            </div>
        @endforeach
    </div>
    @if ($holders = $this->inactiveStockHolders())
        <x-filament::section icon="heroicon-o-exclamation-triangle" compact class="mt-3" role="status">
            <x-slot name="heading">Inactive employees still hold recorded stock.</x-slot>
            @foreach ($holders as $holder)
                <p>{{ $holder['name'] }} (Inactive): {{ $holder['allocated'] }} allocated · {{ $holder['reserved'] }} reserved · {{ $holder['held'] }} held · {{ $holder['stock_rows'] }} stock rows.</p>
            @endforeach
            <p>Review Stock ownership / Reconciliation. Held stock remains in its existing QC/transfer workflow. No responsibility or stock transfer is automatic.</p>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
