<?php

namespace App\Livewire;

use App\Services\Dashboard\EmployeeStockHoldingsReadService;
use App\Services\Products\OperationalProductDisplay;
use App\Services\Search\SearchQuery;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/** Reauthorizes every render; employee IDs are filters, never an access grant. */
class EmployeeStockHoldings extends Component
{
    use WithPagination;

    #[Locked]
    public ?int $employeeId = null;

    public string $search = '';

    public string $stock = 'all';

    public function updatedSearch(): void
    {
        $this->resetPage('holdings-page');
    }

    public function updatedStock(): void
    {
        $this->resetPage('holdings-page');
    }

    public function render()
    {
        $user = auth()->user();
        $service = app(EmployeeStockHoldingsReadService::class);
        abort_unless($user && $service->allowed($user), 403);
        $this->validate(['search' => ['string', 'max:200'], 'stock' => ['in:all,available,reserved']]);
        $query = $service->balances($user);
        if ($this->employeeId !== null) {
            abort_unless($service->cards($user)->contains('employee_id', $this->employeeId), 403);
            $query->whereHas('account', fn (Builder $q) => $q->where('employee_id', $this->employeeId));
        }
        if (trim($this->search) !== '') {
            $query->whereHas('inventory.product', function (Builder $q): void {
                foreach (SearchQuery::tokens($this->search) as $token) {
                    $q->where(fn ($match) => SearchQuery::matchModel($match, OperationalProductDisplay::SEARCH_COLUMNS, $token));
                }
            });
        }
        $query->when($this->stock === 'available', fn ($q) => $q->whereColumn('allocated_quantity', '>', 'reserved_quantity'))
            ->when($this->stock === 'reserved', fn ($q) => $q->where('reserved_quantity', '>', 0));

        return view('livewire.employee-stock-holdings', [
            'holdings' => $query->with(['account.employee', 'inventory.warehouse', ...OperationalProductDisplay::eagerLoads('inventory.product')])
                ->orderBy('account_id')->orderBy('product_inventory_id')->paginate(20, pageName: 'holdings-page'),
        ]);
    }
}
