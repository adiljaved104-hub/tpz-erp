@php
    $finance = $this instanceof \App\Filament\Pages\FinanceWorkspace;
    $selectedGroup = ctype_digit($activeModule) ? ($moduleTabs->get((int) $activeModule)['group'] ?? null) : null;
@endphp
<nav class="tpz-workspace-tabs" aria-label="{{ $workspace['title'] }} sections">
    <button type="button" class="tpz-workspace-tab {{ $activeModule === 'overview' ? 'is-active' : '' }}" wire:click="selectModule('overview')" aria-current="{{ $activeModule === 'overview' ? 'page' : 'false' }}">
        <x-filament::icon icon="heroicon-o-squares-2x2" class="size-5" /> Overview
    </button>
    @if($finance)
        @foreach($moduleTabs->groupBy('group') as $group => $tabs)
            @php($firstIndex = $moduleTabs->search(fn ($tab) => $tab['url'] === $tabs->first()['url']))
            <button type="button" class="tpz-workspace-tab {{ $selectedGroup === $group ? 'is-active' : '' }}" wire:click="selectModule('{{ $firstIndex }}')" aria-current="{{ $selectedGroup === $group ? 'page' : 'false' }}">{{ $group }}</button>
        @endforeach
    @else
        @foreach($moduleTabs as $index => $tab)
            <button type="button" class="tpz-workspace-tab {{ $activeModule === (string) $index ? 'is-active' : '' }}" wire:click="selectModule('{{ $index }}')" aria-current="{{ $activeModule === (string) $index ? 'page' : 'false' }}">
                <x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve($tab['icon'])" class="size-4" /> {{ $tab['label'] }}
            </button>
        @endforeach
    @endif
</nav>
@if($finance && $selectedGroup)
    <nav class="tpz-workspace-tabs tpz-b77-subtabs" aria-label="{{ $selectedGroup }} modules">
        @foreach($moduleTabs as $index => $tab)
            @if($tab['group'] === $selectedGroup)
                <button type="button" class="tpz-workspace-tab {{ $activeModule === (string) $index ? 'is-active' : '' }}" wire:click="selectModule('{{ $index }}')" aria-current="{{ $activeModule === (string) $index ? 'page' : 'false' }}">{{ $tab['label'] }}</button>
            @endif
        @endforeach
    </nav>
@endif
