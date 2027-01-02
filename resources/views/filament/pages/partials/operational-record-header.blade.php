
<header class="tpz-native-sales-heading">
<div class="tpz-native-sales-heading-title"><x-filament::icon icon="heroicon-o-document-magnifying-glass" class="size-7"/>
<div><h2>{{ $title }}</h2><p class="whitespace-nowrap">{{ $this->getRecord()->reference }}</p><div class="tpz-native-record-heading-badges">
<x-filament::badge>{{ method_exists($this->getRecord()->status,'getLabel')?$this->getRecord()->status->getLabel():$this->getRecord()->status->label() }}</x-filament::badge>
</div></div></div>
<div class="tpz-native-sales-toolbar">@foreach($this->getCachedHeaderActions() as $action)@if($action->isVisible()){{ $action }}@endif @endforeach</div>
</header>
