<div class="grid grid-cols-1 gap-3 lg:grid-cols-3 tpz-b6-invoice-inputs">
    @if($showCustomerFields)
    <div>
        <label class="mb-1 block text-sm font-medium" for="{{ $invoiceStatePath }}-invoice-name">Customer Name <span class="text-xs font-normal text-gray-500">(optional)</span></label>
        <x-filament::input.wrapper><x-filament::input id="{{ $invoiceStatePath }}-invoice-name" type="text" maxlength="255" wire:model.blur="{{ $invoiceStatePath }}.invoice_customer_name" /></x-filament::input.wrapper>
        @error($invoiceStatePath.'.invoice_customer_name')<p class="mt-1 text-xs text-danger-600">{{ $message }}</p>@enderror
    </div>
    <div>
        <label class="mb-1 block text-sm font-medium" for="{{ $invoiceStatePath }}-invoice-address">Customer Address <span class="text-xs font-normal text-gray-500">(optional)</span></label>
        <x-filament::input.wrapper><x-filament::input id="{{ $invoiceStatePath }}-invoice-address" type="text" maxlength="2000" wire:model.blur="{{ $invoiceStatePath }}.invoice_customer_address" /></x-filament::input.wrapper>
        @error($invoiceStatePath.'.invoice_customer_address')<p class="mt-1 text-xs text-danger-600">{{ $message }}</p>@enderror
    </div>
    <div>
        <label class="mb-1 block text-sm font-medium" for="{{ $invoiceStatePath }}-invoice-trn">Customer TRN Number <span class="text-xs font-normal text-gray-500">(optional)</span></label>
        <x-filament::input.wrapper><x-filament::input id="{{ $invoiceStatePath }}-invoice-trn" type="text" inputmode="numeric" maxlength="15" wire:model.blur="{{ $invoiceStatePath }}.invoice_customer_trn" /></x-filament::input.wrapper>
        @error($invoiceStatePath.'.invoice_customer_trn')<p class="mt-1 text-xs text-danger-600">{{ $message }}</p>@enderror
    </div>
    @endif
    @foreach($invoiceItems as $itemKey => $invoiceItem)
        <div @class(['lg:col-start-3' => !$showCustomerFields]) wire:key="b6-invoice-title-{{ $itemKey }}">
            <label class="mb-1 block text-sm font-medium" for="{{ $invoiceStatePath }}-invoice-title-{{ $itemKey }}">Product Title for Tax Invoice @if($invoiceItemNumber > 1)<span class="text-xs text-gray-500">— item {{ $invoiceItemNumber }}</span>@endif</label>
            <x-filament::input.wrapper><x-filament::input id="{{ $invoiceStatePath }}-invoice-title-{{ $itemKey }}" type="text" maxlength="2000" wire:model.blur="{{ $invoiceStatePath }}.items.{{ $itemKey }}.invoice_description" /></x-filament::input.wrapper>
            @error($invoiceStatePath.'.items.'.$itemKey.'.invoice_description')<p class="mt-1 text-xs text-danger-600">{{ $message }}</p>@enderror
        </div>
    @endforeach
    @if($showCustomerFields)<p class="text-xs text-gray-500 lg:col-span-3">Customer Name, Address and every Product Title are needed for automatic stamped Paid Tax Invoice generation after authorized shipment. Customer TRN is optional; when supplied, enter 15 numeric digits. Product catalog names are not changed.</p>@endif
</div>
