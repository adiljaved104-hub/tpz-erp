<?php

namespace App\Livewire;

use App\Services\Dashboard\EmployeeStockHoldingsReadService;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Livewire\Component;

class EmployeeStockHoldingsPanel extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public string $employeeSearch = '';

    public string $holderScope = 'all';

    public function employeeHoldingsAction(): Action
    {
        return Action::make('employeeHoldings')->label('Employee Stock Holdings')
            ->modalHeading('Employee Stock Holdings — Main Warehouse')->modalWidth('6xl')
            ->extraModalWindowAttributes(['class' => 'tpz-b74-dialog'])
            ->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->authorize(fn (): bool => app(EmployeeStockHoldingsReadService::class)->allowed(auth()->user()))
            ->modalContent(fn (array $arguments) => view('filament.widgets.dashboard.employee-holdings-dialog', [
                'employeeId' => isset($arguments['employeeId']) ? (int) $arguments['employeeId'] : null,
            ]));
    }

    public function render()
    {
        $this->validate(['employeeSearch' => ['string', 'max:100'], 'holderScope' => ['in:all,mine']]);
        $user = auth()->user();
        abort_unless($user && app(EmployeeStockHoldingsReadService::class)->allowed($user), 403);
        $cards = app(EmployeeStockHoldingsReadService::class)->cards($user)
            ->filter(fn ($row) => ($this->holderScope !== 'mine' || $row['employee_id'] === $user->employee->id)
                && ($this->employeeSearch === '' || str_contains(mb_strtolower($row['name']), mb_strtolower($this->employeeSearch))));

        return view('livewire.employee-stock-holdings-panel', ['employee_holdings' => $cards]);
    }
}
