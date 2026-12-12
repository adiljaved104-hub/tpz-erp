<div class="tpz-sales-row-actions">
    <x-filament::button type="button" color="gray" size="xs" icon="heroicon-o-eye" wire:click="openSalesRecord('{{ $type }}', {{ $id }})">View</x-filament::button>
    @if($canEdit)<x-filament::button type="button" size="xs" icon="heroicon-o-pencil-square" wire:click="openSalesRecord('{{ $type }}', {{ $id }}, true)">Edit</x-filament::button>@endif
    <details class="tpz-sales-row-menu"><summary aria-label="More actions for {{ $reference }}">⋯</summary><div>
        <button type="button" wire:click="openSalesRecord('{{ $type }}', {{ $id }})">View order &amp; authorized actions</button>
        @if($canEdit)<button type="button" wire:click="openSalesRecord('{{ $type }}', {{ $id }}, true)">Edit order</button>@endif
    </div></details>
</div>
