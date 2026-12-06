<div class="tpz-b74-holdings-panel">
    <div class="tpz-b74-holdings-filters">
        <label>Search employee<x-filament::input.wrapper><x-filament::input wire:model.live.debounce.350ms="employeeSearch" placeholder="Search authorized employee holdings" /></x-filament::input.wrapper></label>
        <label>Responsibility<x-filament::input.wrapper><x-filament::input.select wire:model.live="holderScope"><option value="all">All authorized holdings</option><option value="mine">My holdings</option></x-filament::input.select></x-filament::input.wrapper></label>
    </div>
    @include('filament.widgets.dashboard.employee-holdings-section')
    @if($employee_holdings->isEmpty())<p class="tpz-b74-note">No employee holdings match your authorized scope and filters.</p>@endif
    <x-filament-actions::modals />
</div>
