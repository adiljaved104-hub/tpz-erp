<div class="space-y-3">
    <label for="product-image-link">Direct public HTTPS image link</label>
    <input id="product-image-link" type="url" wire:model.live.debounce.500ms="imageLink" class="w-full" placeholder="https://">
    @error('imageLink')<p role="alert">{{ $message }}</p>@enderror
    @error('image_link')<p role="alert">{{ $message }}</p>@enderror
    <x-filament::button wire:click="fetchImageLink" wire:loading.attr="disabled">Fetch and preview</x-filament::button>
    @if ($this->imageLinkPreview)
        <img width="130" height="130" alt="Fetched product photo" src="data:image/jpeg;base64,{{ $this->imageLinkPreview }}">
        <label class="block"><input type="checkbox" wire:model="useImageLink"> Use this fetched image when saving the product</label>
        <label class="block"><input type="checkbox" wire:model="replaceFromImageLink"> Replace the existing picture with this fetched image</label>
    @endif
</div>
