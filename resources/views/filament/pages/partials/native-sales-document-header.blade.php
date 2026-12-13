<header class="tpz-native-sales-heading tpz-native-document-heading">
    <div class="tpz-native-sales-heading-title">
        <x-filament::icon :icon="$icon" class="size-7" />
        <div><h2>{{ $title }}</h2><p>{{ $this->getRecord()->reference ?? $this->getRecord()->invoice_number }} · Authorized details and existing processing actions.</p></div>
    </div>
    <div class="tpz-native-sales-toolbar">@foreach($this->getCachedHeaderActions() as $headerAction)@if($headerAction->isVisible())@unless($headerAction instanceof \Filament\Actions\Action && in_array($headerAction->getName(), ['email','accept','convertOrder','convertInvoice'], true)){{ $headerAction }}@endunless @endif @endforeach</div>
    <div class="tpz-native-document-workflows">@foreach($this->getCachedHeaderActions() as $headerAction)@if($headerAction->isVisible() && $headerAction instanceof \Filament\Actions\Action && in_array($headerAction->getName(), ['email','accept','convertOrder','convertInvoice'], true)){{ $headerAction }}@endif @endforeach</div>
</header>
