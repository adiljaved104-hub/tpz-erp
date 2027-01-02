
<nav class="tpz-return-ui" aria-label="Returns and QC workspace navigation"><div class="tpz-workspace-tabs">
<button type="button" class="tpz-workspace-tab {{ !$this->showAccounts && $activeModule==='overview'?'is-active':'' }}" wire:click="selectModule('overview')" aria-current="{{ !$this->showAccounts && $activeModule==='overview'?'page':'false' }}"><x-filament::icon icon="heroicon-o-squares-2x2" class="size-4"/>Overview</button>
@foreach($moduleTabs as $index=>$tab)
<button type="button" class="tpz-workspace-tab {{ !$this->showAccounts && $activeModule===(string)$index?'is-active':'' }}" wire:click="selectModule('{{ $index }}')" aria-current="{{ !$this->showAccounts && $activeModule===(string)$index?'page':'false' }}">
<x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve($tab['icon'])" class="size-4"/>{{ $tab['label'] }}
@if(isset($tab['class']) && is_subclass_of($tab['class'],\Filament\Resources\Resource::class) && $tab['class']::canViewAny())
<span class="text-xs">{{ number_format($tab['class']::getEloquentQuery()->count()) }}</span>
@endif
</button>
@endforeach
@if($this->canReadRefunds())<button type="button" class="tpz-workspace-tab {{ $this->showAccounts?'is-active':'' }}" wire:click="$set('showAccounts',true)" aria-current="{{ $this->showAccounts?'page':'false' }}"><x-filament::icon icon="heroicon-o-banknotes" class="size-4"/>Refunds</button>@endif
</div></nav>
