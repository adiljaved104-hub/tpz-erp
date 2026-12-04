<x-filament-panels::page>
    <div class="space-y-4">
        <label><input type="checkbox" wire:model="blankOnly"> Export products with blank pictures only</label>
        @if (app(\App\Services\Authorization\ProductAuthorization::class)->allows(auth()->user(), \App\Enums\ProductPermission::Export))
            <x-filament::button wire:click="exportProducts">Export products CSV</x-filament::button>
        @endif
        <p>Fill direct public HTTPS image links in the exported CSV, then upload it here. SKU identifies each product. Title is for reference. Fill up to 20 links per upload. Blank links and existing pictures are skipped.</p>
        <p>JPG, PNG or WebP, up to 5 MB per image. Redirects are blocked. Previews expire after 15 minutes.</p>
        <form wire:submit="previewImport" class="space-y-4">
            <label>CSV with sku,title,image_link (up to 4 MB)<input type="file" required accept=".csv" wire:model="csv"></label>
            @error('csv')<p role="alert">{{ $message }}</p>@enderror
            <x-filament::button type="submit" wire:loading.attr="disabled">Preview image links</x-filament::button>
        </form>
        @if ($rows)
            <div class="overflow-auto"><table><thead><tr><th>SKU</th><th>Current title</th><th>Image</th><th>Result</th></tr></thead><tbody>
            @foreach ($rows as $row)
                <tr><td>{{ $row['sku'] }}</td><td>{{ $row['title'] }}</td><td>
                    @isset($thumbnails[$row['url']])<img width="80" height="80" alt="Fetched image preview" src="data:image/jpeg;base64,{{ $thumbnails[$row['url']] }}">@endisset
                    {{ $row['url'] }}
                </td><td>{{ $row['status'] }} {{ $row['reason'] }}</td></tr>
            @endforeach
            </tbody></table></div>
            @if ($token && collect($rows)->contains('status','Ready'))
                <x-filament::button wire:click="applyImport" wire:loading.attr="disabled">Apply ready photos</x-filament::button>
            @endif
        @endif
        @if ($saved !== null)<p role="status">{{ $saved }} photos saved.</p>@endif
    </div>
</x-filament-panels::page>
