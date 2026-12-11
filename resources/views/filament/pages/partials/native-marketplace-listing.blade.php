<div x-show="listingId === {{ $listing->id }}" x-cloak class="fixed inset-0 z-[100] flex justify-end" x-on:keydown.escape.window="if (listingId === {{ $listing->id }}) listingId = null">
    <button type="button" class="absolute inset-0 bg-gray-950/50" x-on:click="listingId = null" aria-label="Close listing details"></button>
    <section role="dialog" aria-modal="true" aria-label="Monitored Listing {{ $listing->listing_sku ?: $listing->id }}" x-trap.noscroll="listingId === {{ $listing->id }}" class="relative flex h-full w-full max-w-xl flex-col bg-white p-5 text-gray-950 shadow-xl dark:bg-gray-900 dark:text-white">
        <header class="flex items-center justify-between gap-3 border-b pb-4"><h2 class="text-xl font-bold">Monitored Listing Details</h2><x-filament::button type="button" color="gray" x-on:click="listingId = null">Close</x-filament::button></header>
        <div class="min-h-0 flex-1 overflow-y-auto space-y-5 py-5">
            @if($listing->product)<x-products.operational-display :product="$listing->product"/>@else<p>Unavailable product</p>@endif
            <dl class="space-y-3"><div><dt>SKU</dt><dd>{{ $listing->listing_sku ?: $listing->product?->sku }}</dd></div><div><dt>Platform / Account</dt><dd>{{ $listing->platform?->name }} · {{ $listing->account?->name ?? 'Default' }}</dd></div><div><dt>Buy Box</dt><dd>{{ match($listing->featured_offer_state) {'yes' => 'Held', 'no' => 'Lost', default => 'Unknown'} }}</dd></div><div><dt>Responsible</dt><dd>{{ $listingPresentation[$listing->id]['responsible'] ?? 'Not assigned' }}</dd></div><div><dt>Recorded Stock Exposure</dt><dd>{{ isset($listingPresentation[$listing->id]['quantity']) ? number_format($listingPresentation[$listing->id]['quantity']).' units' : 'Not recorded / restricted' }}</dd></div><div><dt>Last successful check</dt><dd>{{ $listing->last_successful_observation_at?->format('d M Y, h:i A') ?? 'Not checked' }}</dd></div></dl>
            <p class="text-sm text-gray-500">Read-only recorded monitoring data. A failed check never establishes a lost Buy Box. No pricing or marketplace operation is triggered here.</p>
        </div>
        <footer class="border-t pt-4"><x-filament::button type="button" x-on:click="listingId = null; section = 'history'">Activity History</x-filament::button></footer>
    </section>
</div>
