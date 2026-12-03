@props(['id'])
<x-filament::modal :id="$id" width="6xl" :sticky-header="true" :sticky-footer="true"
    :extra-modal-window-attribute-bag="new \Illuminate\View\ComponentAttributeBag(['class' => 'tpz-operational-form-dialog'])">
    @isset($heading)
        <x-slot name="heading">{{ $heading }}</x-slot>
    @endisset
    @isset($description)
        <x-slot name="description">{{ $description }}</x-slot>
    @endisset
    {{ $slot }}
    @isset($footerActions)
        <x-slot name="footerActions">{{ $footerActions }}</x-slot>
    @endisset
</x-filament::modal>
