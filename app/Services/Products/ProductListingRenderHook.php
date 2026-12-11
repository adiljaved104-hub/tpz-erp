<?php

namespace App\Services\Products;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Pagination\Paginator;
use Livewire\ComponentHook;

/** Server lifecycle only: no public Livewire component methods or client state. */
class ProductListingRenderHook extends ComponentHook
{
    public function skip(): bool
    {
        return ! ($this->component instanceof ListProducts);
    }

    public function render(): ?Closure
    {
        $actor = auth()->user();
        if (! ($actor instanceof User)) {
            return null;
        }
        $records = $this->component->getTableRecords();
        $batch = app(ProductListingReadBatch::class);
        $batch->begin($actor, $records instanceof Paginator ? $records->getCollection() : $records);

        return fn () => $batch->end();
    }

    public function exception($exception, $stopPropagation): void
    {
        app(ProductListingReadBatch::class)->end();
    }
}
