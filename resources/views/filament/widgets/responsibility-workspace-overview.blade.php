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
</x-filament-widgets::widget>
