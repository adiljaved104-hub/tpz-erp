<details class="tpz-sales-date-control">
    <summary><x-filament::icon icon="heroicon-o-calendar-days" class="size-5" /><span>{{ $from !== '' ? ($overviewCharts['from'] ?? $from) : 'All records' }}{{ $to !== '' ? ' — '.($overviewCharts['to'] ?? $to) : '' }}</span><span aria-hidden="true">⌄</span></summary>
    <div class="tpz-sales-date-options" x-on:keydown.escape.stop="$el.closest('details').open = false">
        <div class="flex flex-wrap gap-2">@foreach(['today' => 'Today', 'week' => 'Week', 'month' => 'Month', 'all' => 'All'] as $period => $label)<x-filament::button size="sm" color="gray" type="button" wire:click="setOverviewPeriod('{{ $period }}')">{{ $label }}</x-filament::button>@endforeach</div>
        <label>From<input type="date" wire:model.live="from" aria-label="Sales overview from date" /></label>
        <label>To<input type="date" wire:model.live="to" aria-label="Sales overview to date" /></label>
        <small>Order dates for sales; quotation and invoice dates for their cards. Reservations are the current active snapshot.</small>
    </div>
</details>
