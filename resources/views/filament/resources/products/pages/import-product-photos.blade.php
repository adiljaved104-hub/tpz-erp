<x-filament-panels::page>
    <form wire:submit="previewImport" class="space-y-4">
        <p>Map each exact ERP SKU to a filename using the CSV header <code>sku,filename</code>. Reuse a filename only for products with the same exterior/model, size and color.</p>
        <label class="block">CSV mapping (100 rows, 128 KB)<input required type="file" accept=".csv" wire:model="csv"></label>
        @error('csv') <p role="alert">{{ $message }}</p> @enderror
        <label class="block">ZIP of JPG, PNG or WebP images (10 MB)<input required type="file" accept=".zip" wire:model="archive"></label>
        <p>Place up to 20 images at the ZIP root, up to 5 MB each and 20 MB total expanded.</p>
        @error('archive') <p role="alert">{{ $message }}</p> @enderror
        <x-filament::button type="submit" wire:loading.attr="disabled">Preview photos</x-filament::button>
    </form>
    @if ($rows)
        <table><thead><tr><th>SKU</th><th>Product title</th><th>Mapped image</th><th>Result</th></tr></thead>
        <tbody>@foreach ($rows as $row)
            <tr><td>{{ $row['sku'] }}</td><td>{{ $row['title'] }}</td><td>
            @isset($thumbnails[$row['filename']])<img width="80" height="80" src="data:image/jpeg;base64,{{ $thumbnails[$row['filename']] }}" alt="Mapped photo">@endisset
            {{ $row['filename'] }}</td><td>{{ $row['status'] }} {{ $row['reason'] }}</td></tr>
        @endforeach</tbody></table>
        @if ($signature && collect($rows)->contains('status','Ready'))
            <x-filament::button wire:click="applyImport" wire:loading.attr="disabled">Apply ready photos</x-filament::button>
        @endif
    @endif
    @if ($saved !== null)<p role="status">{{ $saved }} photos saved.</p>@endif
</x-filament-panels::page>
