
<header class="tpz-native-sales-heading">
<div class="tpz-native-sales-heading-title"><x-filament::icon icon="heroicon-o-document-magnifying-glass" class="size-7"/>
<div><h2>{{ $title }}</h2><p class="whitespace-nowrap">{{ $this->getRecord()?->reference ?? 'New inspection' }}</p><div class="tpz-native-record-heading-badges">
@if($this->getRecord())<x-filament::badge>{{ method_exists($this->getRecord()->status,'getLabel')?$this->getRecord()->status->getLabel():(method_exists($this->getRecord()->status,'label')?$this->getRecord()->status->label():str($this->getRecord()->status->value)->replace('_',' ')->headline()) }}</x-filament::badge>@endif
</div></div></div>
<div class="tpz-native-sales-toolbar">@foreach($this->getCachedHeaderActions() as $action)@if($action->isVisible()){{ $action }}@endif @endforeach</div>
</header>
