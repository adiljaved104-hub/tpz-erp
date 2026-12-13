<header class="tpz-native-sales-heading">
    <div class="tpz-native-sales-heading-title">
        <x-filament::icon :icon="$this->nativeEditAction() ? 'heroicon-o-pencil-square' : 'heroicon-o-eye'" class="size-7" />
        <div><h2>{{ $this->nativeEditAction() ? ($this->getRecord()->web_sales_channel ? 'Edit Web Sale' : 'Edit Sales Order') : ($this->getRecord()->web_sales_channel ? 'Web Sale Details' : 'Sales Order Details') }}</h2><p>{{ $this->getRecord()->reference }} · {{ $this->nativeEditAction() ? 'Authorized amendment; original stock and financial controls apply.' : 'Items, customer information, payment and operational history.' }}</p><div class="tpz-native-record-heading-badges"><x-filament::badge :color="match($this->getRecord()->status->value) {'fulfilled' => 'success', 'cancelled' => 'danger', default => 'primary'}">{{ $this->getRecord()->status->getLabel() }}</x-filament::badge><x-filament::badge color="gray">{{ $this->getRecord()->web_sales_channel ?: ($this->getRecord()->platform?->name ?? 'Manual / No Platform') }}</x-filament::badge></div></div>
    </div>
    @unless($this->nativeEditAction())
        <div class="tpz-native-sales-toolbar">@foreach($this->getCachedHeaderActions() as $headerAction)@if($headerAction->isVisible()){{ $headerAction }}@endif @endforeach</div>
    @endunless
</header>
