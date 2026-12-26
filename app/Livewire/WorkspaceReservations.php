<?php

namespace App\Livewire;

use App\DTOs\Inventory\ReleaseReservationData;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationStatus;
use App\Enums\OrderPermission;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\InventoryReservation;
use App\Models\MarketplacePlatform;
use App\Models\Warehouse;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Inventory\InventoryReadService;
use App\Services\Inventory\ManualReservationOrderConversion;
use App\Services\Inventory\ManualStockReservationService;
use App\Services\Inventory\SalesReservationService;
use App\Services\Orders\OrderReservationReleaseService;
use App\Services\Products\OperationalProductDisplay;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WorkspaceReservations extends Component
{
    use WithPagination;

    public string $search = '';

    public string $reason = '';

    public string $status = '';

    public string $location = '';

    public string $platform = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    #[Locked]
    public ?int $convertReservationId = null;

    public string $convertExternalId = '';

    public string $convertSellingPrice = '';

    public bool $confirmShipment = false;

    public string $convertInvoiceName = '';

    public string $convertInvoiceAddress = '';

    public string $convertInvoiceTitle = '';

    #[Locked]
    public ?int $salesReservationId = null;

    #[Locked]
    public ?string $salesReservationAction = null;

    public string $salesReleaseReason = '';

    public function prepareSalesReservation(int $id, string $action): void
    {
        abort_unless(in_array($action, ['convert', 'release'], true), 422);
        $record = $this->salesReservationQuery()->findOrFail($id);
        abort_unless($record->converted_order_id === null && $record->released_at === null, 422);
        $this->authorizeSalesReservationAction($action);
        $this->resetValidation();
        $this->salesReservationId = $record->id;
        $this->salesReservationAction = $action;
        $this->salesReleaseReason = '';
    }

    public function confirmSalesReservation(): void
    {
        $record = $this->salesReservationQuery()->findOrFail($this->salesReservationId);
        $service = app(SalesReservationService::class);
        $action = $this->salesReservationAction;
        $this->authorizeSalesReservationAction($action);
        try {
            if ($action === 'convert') {
                $order = $service->convert($record->id, auth()->user());
                Notification::make()->success()->title('Converted to '.$order->reference)
                    ->actions([Action::make('openSalesOrder')->label('Open Sales Order')->dispatch('sales-workspace-linked-order', ['id' => $order->id])])->send();
            } else {
                $service->release($record->id, $this->salesReleaseReason, auth()->user());
                Notification::make()->success()->title('Sales Reservation released')->send();
            }
        } catch (ValidationException|AuthorizationException|HttpException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $this->addError('reservation', 'The stock or order state could not be verified. No partial change was saved.');

            return;
        }
        $this->cancelSalesReservation();
        $this->dispatch('workspace-stock-changed');
    }

    public function cancelSalesReservation(): void
    {
        $this->reset('salesReservationId', 'salesReservationAction', 'salesReleaseReason');
        $this->resetValidation();
    }

    private function authorizeSalesReservationAction(?string $action): void
    {
        abort_unless(match ($action) {
            'convert' => app(SalesReservationService::class)->canCreate(auth()->user()),
            'release' => app(InventoryAuthorization::class)->allows(auth()->user(), InventoryPermission::ReleaseReservation),
            default => false,
        }, 403);
    }

    private function salesReservationQuery(): Builder
    {
        abort_unless($this->salesOnly && $this->includeIndependentSalesHolds, 403);

        return app(SalesReservationService::class)->visible(auth()->user());
    }

    public function prepareConvert(int $id): void
    {
        $record = $this->query(false)->findOrFail($id);
        abort_unless(app(ManualReservationOrderConversion::class)->eligible(auth()->user(), $record), 403);
        $this->releaseReservationId = null;
        $this->convertReservationId = $id;
        $this->convertExternalId = $record->external_order_number ?? '';
        $this->convertSellingPrice = '';
        $this->confirmShipment = false;
        $this->convertInvoiceName = '';
        $this->convertInvoiceAddress = '';
        $this->convertInvoiceTitle = $record->product?->name ?? '';
    }

    public function confirmConvert(): void
    {
        $this->performConversion(false);
    }

    public function confirmConvertAndShip(): void
    {
        app(OrderAuthorization::class)->authorize(auth()->user(), OrderPermission::Fulfill);
        $this->validate(['confirmShipment' => ['accepted']]);
        $this->performConversion(true);
    }

    private function performConversion(bool $ship): void
    {
        $record = $this->query(false)->findOrFail($this->convertReservationId);
        $order = app(ManualReservationOrderConversion::class)->convert($record->id, auth()->user(),
            $this->convertExternalId, $this->convertSellingPrice === '' ? null : $this->convertSellingPrice, ship: $ship,
            invoiceMetadata: ['invoice_customer_name' => $this->convertInvoiceName, 'invoice_customer_address' => $this->convertInvoiceAddress, 'invoice_description' => $this->convertInvoiceTitle]);
        $this->convertReservationId = null;
        $this->dispatch('workspace-stock-changed');
        $open = Action::make('openSalesOrder')->label('Open Sales Order');
        if ($this->salesOnly && $this->includeIndependentSalesHolds) {
            $open->dispatch('sales-workspace-linked-order', ['id' => $order->id]);
        } else {
            $open->url(OrderResource::getUrl('view', ['record' => $order]));
        }
        Notification::make()->success()->title(($ship ? 'Converted and shipped: ' : 'Converted to ').$order->reference)
            ->actions([$open])->send();
    }

    public function cancelConvert(): void
    {
        $this->convertReservationId = null;
    }

    public function applyFilters(): void
    {
        $this->validate(['search' => ['string', 'max:200'], 'status' => ['in:,active,released,fulfilled'], 'location' => ['nullable', 'integer', 'min:1'], 'platform' => ['nullable', 'integer', 'min:1'],
            'dateFrom' => ['nullable', 'date_format:Y-m-d'], 'dateTo' => ['nullable', 'date_format:Y-m-d', ...($this->dateFrom !== '' ? ['after_or_equal:dateFrom'] : [])]]);
        $this->resetPage('reservation-page');
        $this->resetPage('sales-reservation-page');
    }

    public function selectStatus(string $status): void
    {
        abort_unless(in_array($status, ['', 'active', 'fulfilled', 'released'], true), 422);
        $this->status = $status;
        $this->resetPage('reservation-page');
        $this->resetPage('sales-reservation-page');
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'status', 'location', 'platform', 'dateFrom', 'dateTo');
        $this->resetPage('reservation-page');
        $this->resetPage('sales-reservation-page');
    }

    #[Locked]
    public ?int $releaseReservationId = null;

    #[Locked]
    public ?string $operationKey = null;

    #[Locked]
    public ?int $inventoryId = null;

    #[Locked]
    public ?int $orderId = null;

    #[Locked]
    public bool $salesOnly = false;

    #[Locked]
    public bool $includeIndependentSalesHolds = false;

    #[Locked]
    public bool $manualContext = false;

    private function query(bool $filters = true)
    {
        $user = auth()->user();
        abort_unless($user && app(InventoryAuthorization::class)->allows($user, InventoryPermission::View), 403);

        $includeIndependent = $this->salesOnly && $this->includeIndependentSalesHolds;
        if ($includeIndependent) {
            app(OrderAuthorization::class)->authorize($user, OrderPermission::View);
        }

        $read = app(InventoryReadService::class);

        return ($includeIndependent ? $read->salesReservations($user) : $read->reservations($user))
            ->when($this->inventoryId !== null, fn ($q) => $q->where('product_inventory_id', $this->inventoryId))
            ->when($this->orderId !== null, fn ($q) => $q->whereHas('orderItem', fn ($q) => $q->where('order_id', $this->orderId)))
            ->when($this->salesOnly && ! $includeIndependent, fn ($q) => $q->whereHas('orderItem.order', fn ($q) => $q->whereNull('web_sales_channel')))
            ->when($filters && $this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->when($filters && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->dateFrom), fn ($q) => $q->whereDate('reserved_at', '>=', $this->dateFrom))
            ->when($filters && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->dateTo), fn ($q) => $q->whereDate('reserved_at', '<=', $this->dateTo))
            ->when($filters && $this->location !== '', fn ($q) => $q->where('warehouse_id', $this->location))
            ->when($filters && $this->platform !== '', fn ($q) => $q->where(fn ($q) => $q->where('marketplace_platform_id', $this->platform)->orWhereHas('orderItem.order', fn ($q) => $q->where('marketplace_platform_id', $this->platform))))
            ->with([...OperationalProductDisplay::eagerLoads(), 'warehouse:id,name', 'orderItem.order', 'reservedBy:id,name', 'inventory'])
            ->when($filters && trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q->where('reference', 'like', '%'.addcslashes(trim($this->search), '%_').'%')->orWhere('external_order_number', 'like', '%'.addcslashes(trim($this->search), '%_').'%')->orWhereHas('product', fn ($q) => $q->where('sku', 'like', '%'.addcslashes(trim($this->search), '%_').'%')->orWhere('name', 'like', '%'.addcslashes(trim($this->search), '%_').'%'))->orWhereHas('orderItem.order', fn ($q) => $q->where('reference', 'like', '%'.addcslashes(trim($this->search), '%_').'%'))));
    }

    private function canRelease(InventoryReservation $record): bool
    {
        if ($record->status !== InventoryReservationStatus::Active) {
            return false;
        }
        $actor = auth()->user();
        if ($record->orderItem?->order) {
            return ! $this->manualContext && app(OrderReservationReleaseService::class)->allows($actor, $record->orderItem->order);
        }

        return (! $this->salesOnly || $this->includeIndependentSalesHolds) && $this->orderId === null && app(ManualStockReservationService::class)->allowsRelease($actor, $record);
    }

    public function prepareRelease(int $reservationId): void
    {
        $this->convertReservationId = null;
        $record = $this->query()->find($reservationId);
        abort_unless($record, 404);
        abort_unless($this->canRelease($record), 403);
        $this->releaseReservationId = $record->id;
        $this->reason = '';
        $this->operationKey = (string) Str::uuid();
    }

    public function confirmRelease(): void
    {
        $this->validate(['reason' => ['required', 'string', 'max:2000']]);
        $record = $this->query()->findOrFail($this->releaseReservationId);
        abort_unless($this->operationKey && $this->canRelease($record), 403);
        $isOrder = $record->orderItem?->order !== null;
        try {
            if ($isOrder) {
                app(OrderReservationReleaseService::class)->release($record->orderItem->order, auth()->user(), $this->reason, $this->operationKey);
            } else {
                app(ManualStockReservationService::class)->release($record, new ReleaseReservationData($this->reason, $this->operationKey), auth()->user());
            }
        } catch (ValidationException|AuthorizationException|HttpException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            Notification::make()->warning()->title('Reservations were not released')
                ->body('Stock or order state could not be verified. Refresh and ask an authorized manager to review. No partial release was saved.')->send();

            return;
        }
        $this->releaseReservationId = null;
        $this->operationKey = null;
        $this->dispatch('workspace-stock-changed');
        Notification::make()->success()->title($isOrder ? 'Order reservations released; order returned to Draft' : 'Temporary stock reservation released')->send();
    }

    public function cancelRelease(): void
    {
        $this->releaseReservationId = null;
    }

    public function render()
    {
        $pending = $this->releaseReservationId ? $this->query()->findOrFail($this->releaseReservationId) : null;
        $rows = $this->query()->latest('reserved_at')->orderByDesc('id')->paginate(15, pageName: 'reservation-page');
        $releaseAllowed = $rows->getCollection()->mapWithKeys(fn ($row) => [$row->id => $this->canRelease($row)]);

        $groupBase = $this->salesOnly && $this->includeIndependentSalesHolds ? $this->salesReservationQuery() : null;
        $status = InventoryReservationStatus::tryFrom($this->status);
        $salesGroups = $groupBase !== null
            ? (clone $groupBase)->withHoldState()
                ->when($status !== null, fn ($q) => $q->inStockStatus($status))
                ->when($this->location !== '', fn ($q) => $q->where('warehouse_id', $this->location))
                ->when($this->platform !== '', fn ($q) => $q->where('marketplace_platform_id', $this->platform))
                ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->dateFrom), fn ($q) => $q->whereDate('created_at', '>=', $this->dateFrom))
                ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->dateTo), fn ($q) => $q->whereDate('created_at', '<=', $this->dateTo))
                ->when(trim($this->search) !== '', function ($q): void {
                    $keyword = '%'.addcslashes(trim($this->search), '%_').'%';
                    $q->where(fn ($search) => $search->where('reference', 'like', $keyword)
                        ->orWhereHas('convertedOrder', fn ($order) => $order->where('reference', 'like', $keyword))
                        ->orWhereHas('holds.product', fn ($product) => $product->where('sku', 'like', $keyword)->orWhere('name', 'like', $keyword)));
                })
                ->with(['holds' => fn ($q) => $q->whereNull('sales_reservation_recipe_line_id')->orderBy('sales_reservation_line'),
                    'holds.product:id,sku,name', 'holds.warehouse:id,name', 'convertedOrder'])
                ->latest('id')->paginate(10, pageName: 'sales-reservation-page')
            : null;

        $groupSummary = $groupBase === null ? collect() : DB::query()
            ->fromSub((clone $groupBase)->select(['warehouse_id', 'marketplace_platform_id'])->withHoldState()->toBase(), 'visible_sales_groups')
            ->selectRaw('warehouse_id, marketplace_platform_id, COUNT(*) AS total,
                SUM(CASE WHEN has_active_hold THEN 1 ELSE 0 END) AS active,
                SUM(CASE WHEN NOT has_active_hold AND has_released_hold THEN 1 ELSE 0 END) AS released,
                SUM(CASE WHEN NOT has_active_hold AND NOT has_released_hold THEN 1 ELSE 0 END) AS fulfilled')
            ->groupBy('warehouse_id', 'marketplace_platform_id')
            ->get();
        $reservationCounts = null;
        if ($groupBase !== null) {
            $reservationCounts = $this->query(false)->reorder()->toBase()
                ->selectRaw("COUNT(*) AS total, SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active, SUM(CASE WHEN status = 'fulfilled' THEN 1 ELSE 0 END) AS fulfilled, SUM(CASE WHEN status = 'released' THEN 1 ELSE 0 END) AS released")
                ->first();
            foreach (['total', 'active', 'fulfilled', 'released'] as $key) {
                $reservationCounts->{$key} = (int) $reservationCounts->{$key} + (int) $groupSummary->sum($key);
            }
        }
        $legacyRows = $this->query(false)->get();
        $locations = $legacyRows->pluck('warehouse')->unique('id')->pluck('name', 'id')->union(
            Warehouse::query()->whereIn('id', $groupSummary->pluck('warehouse_id')->unique())->pluck('name', 'id'),
        );
        $platformIds = $legacyRows->flatMap(fn ($reservation) => [$reservation->marketplace_platform_id, $reservation->orderItem?->order?->marketplace_platform_id])
            ->merge($groupSummary->pluck('marketplace_platform_id'))->filter()->unique();

        return view('livewire.workspace-reservations', [
            'salesGroups' => $salesGroups,
            'pendingSalesGroup' => $this->salesReservationId ? $this->salesReservationQuery()->findOrFail($this->salesReservationId) : null,
            'mayConvertSalesGroup' => $salesGroups !== null && app(SalesReservationService::class)->canCreate(auth()->user()),
            'mayReleaseSalesGroup' => $salesGroups !== null && app(InventoryAuthorization::class)->allows(auth()->user(), InventoryPermission::ReleaseReservation),
            'reservationCounts' => $reservationCounts,
            'convertPending' => $this->convertReservationId ? $this->query(false)->findOrFail($this->convertReservationId) : null,
            'conversion' => app(ManualReservationOrderConversion::class),
            'locations' => $locations,
            'platforms' => MarketplacePlatform::query()->whereIn('id', $platformIds)->pluck('name', 'id'),
            'rows' => $rows,
            'releaseAllowed' => $releaseAllowed,
            'pending' => $pending,
            'manualService' => app(ManualStockReservationService::class),
            'bundle' => $pending?->orderItem?->order ? app(OrderReservationReleaseService::class)->reservations($pending->orderItem->order)->where('status', InventoryReservationStatus::Active)->with('product:id,sku,name', 'warehouse:id,name')->get() : collect(),
        ]);
    }
}
