<?php

namespace App\Filament\Pages;

use App\Enums\InventoryPermission;
use App\Enums\MarketplaceOperationsPermission;
use App\Models\MarketplaceAccount;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceMonitorObservation;
use App\Models\MarketplaceOperationIncident;
use App\Models\MarketplacePlatform;
use App\Models\ProductMarketplaceListing;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\MarketplaceOperationsAuthorization;
use App\Services\Inventory\InventoryReadService;
use App\Services\Marketplace\MarketplaceCredentialReferenceService;
use App\Services\Marketplace\MarketplaceIntegrationService;
use App\Services\Marketplace\MarketplaceMonitoringSettingsService;
use App\Services\Marketplace\MarketplaceOperationsSummaryService;
use App\Services\Marketplace\NoonConnectionTester;
use App\Services\Marketplace\NoonCredentialManagementService;
use App\Services\Products\OperationalProductDisplay;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\WithPagination;
use UnitEnum;

class MarketplaceOperations extends Page
{
    use WithPagination;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-signal';

    protected static string|UnitEnum|null $navigationGroup = 'Marketplace';

    protected static ?string $navigationLabel = 'Marketplace Operations';

    protected static ?string $title = 'Marketplace Operations';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.marketplace-operations';

    public array $settings = [];

    public string $listingSearch = '';

    public string $listingOffer = '';

    public string $listingPlatform = '';

    public string $listingResponsible = '';

    public function updated(string $property): void
    {
        if (in_array($property, ['listingSearch', 'listingOffer', 'listingPlatform', 'listingResponsible'], true)) {
            $this->resetPage('listings-page');
            $this->resetPage('monitor-history-page');
        }
    }

    public int $listingLimit = 25;

    public function loadMoreListings(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->listingLimit = min(200, max(25, $this->listingLimit) + 25);
    }

    public string $summaryTimes = '09:00, 14:00, 19:00';

    public array $accountForm = ['marketplace_platform_id' => null, 'name' => '', 'code' => '', 'product_condition' => null, 'enabled' => true];

    public array $connectionForm = ['marketplace_account_id' => null, 'name' => '', 'connection_type' => 'api', 'driver_option' => 'amazon_sp_api', 'driver' => '', 'priority_position' => 'primary', 'priority' => 10, 'enabled' => false, 'credential_reference' => '', 'capabilities' => []];

    public array $connectionSettings = [];

    public array $noonCredentialForm = [];

    public array $noonConnectionTestStatuses = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(MarketplaceOperationsAuthorization::class)->allows($user, MarketplaceOperationsPermission::View);
    }

    public function mount(MarketplaceMonitoringSettingsService $settings): void
    {
        abort_unless(static::canAccess(), 403);
        $this->settings = $settings->effective();
        $this->summaryTimes = implode(', ', $this->settings['summary_times']);
        $this->loadConnectionSettings();
    }

    public function saveSettings(MarketplaceMonitoringSettingsService $service): void
    {
        $this->settings['summary_times'] = preg_split('/\s*,\s*/', trim($this->summaryTimes)) ?: [];
        $service->save($this->settings, $this->actor());
        $this->settings = $service->effective();
        $this->summaryTimes = implode(', ', $this->settings['summary_times']);
        Notification::make()->success()->title('Marketplace monitoring settings saved')->send();
    }

    public function createAccount(MarketplaceIntegrationService $service): void
    {
        $service->saveAccount($this->accountForm, $this->actor());
        $this->accountForm = ['marketplace_platform_id' => null, 'name' => '', 'code' => '', 'product_condition' => null, 'enabled' => true];
        Notification::make()->success()->title('Marketplace account created')->send();
    }

    public function createConnection(MarketplaceIntegrationService $service): void
    {
        $data = $this->connectionForm;
        $data['driver'] = $data['driver_option'] === 'custom' ? trim((string) $data['driver']) : $data['driver_option'];
        if (in_array($data['driver'], ['sharafdg_browser', 'microless_browser'], true)) {
            $data['connection_type'] = 'browser';
        }
        $data['priority'] = $this->priorityFromPosition((string) $data['priority_position'], (int) $data['priority']);
        unset($data['driver_option'], $data['priority_position']);
        $service->saveConnection($data, $this->actor());
        $this->connectionForm = ['marketplace_account_id' => null, 'name' => '', 'connection_type' => 'api', 'driver_option' => 'amazon_sp_api', 'driver' => '', 'priority_position' => 'primary', 'priority' => 10, 'enabled' => false, 'credential_reference' => '', 'capabilities' => []];
        $this->loadConnectionSettings();
        Notification::make()->success()->title('Marketplace connection created')->send();
    }

    public function saveConnectionConfiguration(int $connectionId, MarketplaceIntegrationService $service): void
    {
        $connection = MarketplaceConnection::query()->with('capabilities')->findOrFail($connectionId);
        $edit = $this->connectionSettings[$connectionId] ?? [];
        $service->saveConnection([
            'marketplace_account_id' => $connection->marketplace_account_id,
            'name' => $connection->name,
            'connection_type' => $connection->connection_type->value,
            'driver' => $connection->driver,
            'priority' => $this->priorityFromPosition((string) ($edit['priority_position'] ?? 'custom'), (int) ($edit['priority'] ?? $connection->priority)),
            'enabled' => $connection->enabled,
            'credential_reference' => null,
            'capabilities' => $edit['capabilities'] ?? [],
        ], $this->actor(), $connection);
        $this->loadConnectionSettings();
        Notification::make()->success()->title('Connection priority and capabilities saved')->send();
    }

    public function saveNoonCredentials(int $connectionId, NoonCredentialManagementService $service): void
    {
        $actor = $this->actor();
        app(MarketplaceOperationsAuthorization::class)->authorize($actor, MarketplaceOperationsPermission::Manage);
        $connection = MarketplaceConnection::query()->findOrFail($connectionId);

        try {
            $service->save($connection, $this->noonCredentialForm[$connectionId] ?? [], $actor);
            unset($this->noonConnectionTestStatuses[$connectionId]);
            Notification::make()->success()->title('Noon credentials saved')->send();
        } finally {
            $this->noonCredentialForm = [];
        }
    }

    public function testNoonConnection(int $connectionId, NoonConnectionTester $tester): void
    {
        $actor = $this->actor();
        app(MarketplaceOperationsAuthorization::class)->authorize($actor, MarketplaceOperationsPermission::Manage);
        $connection = MarketplaceConnection::query()->findOrFail($connectionId);
        $this->noonConnectionTestStatuses[$connectionId] = $tester->test($connection, $actor);
    }

    public function toggleAccount(int $accountId, MarketplaceIntegrationService $service): void
    {
        $service->toggleAccount(MarketplaceAccount::query()->findOrFail($accountId), $this->actor());
        Notification::make()->success()->title('Marketplace account status updated')->send();
    }

    public function toggleConnection(int $connectionId, MarketplaceIntegrationService $service): void
    {
        $service->toggleConnection(MarketplaceConnection::query()->findOrFail($connectionId), $this->actor());
        Notification::make()->success()->title('Marketplace connection status updated')->send();
    }

    public function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $search = mb_substr(trim($this->listingSearch), 0, 200);
        $listings = ProductMarketplaceListing::query()->where('monitor_enabled', true)
            ->with([...OperationalProductDisplay::eagerLoads(), 'platform:id,name', 'account:id,name'])
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('listing_sku', 'like', '%'.addcslashes($search, '%_').'%')
                ->orWhereHas('product', fn ($product) => $product->where('sku', 'like', '%'.addcslashes($search, '%_').'%')->orWhere('name', 'like', '%'.addcslashes($search, '%_').'%'))))
            ->when(ctype_digit($this->listingPlatform), fn ($query) => $query->where('marketplace_platform_id', (int) $this->listingPlatform))
            ->when(ctype_digit($this->listingResponsible), fn ($query) => $query->whereHas('incidents', fn ($incidents) => $incidents->whereNull('resolved_at')->where('responsible_employee_id', (int) $this->listingResponsible)))
            ->when(in_array($this->listingOffer, ['yes', 'no'], true), fn ($query) => $query->where('featured_offer_state', $this->listingOffer))
            ->when($this->listingOffer === 'unknown', fn ($query) => $query->where(fn ($query) => $query->whereNull('featured_offer_state')->orWhereNotIn('featured_offer_state', ['yes', 'no'])));
        $limit = min(200, max(25, $this->listingLimit));
        $page = (clone $listings)->orderByDesc('last_checked_at')->orderByDesc('id')->paginate($limit, ['*'], 'listings-page');
        $visibleStockProducts = app(InventoryAuthorization::class)->allows($this->actor(), InventoryPermission::View)
            ? app(InventoryReadService::class)->inventories($this->actor())->whereIn('product_id', $page->pluck('product_id'))->pluck('product_id') : collect();
        $listingIncidents = MarketplaceOperationIncident::query()->whereIn('listing_id', $page->pluck('id'))->whereNull('resolved_at')
            ->with('responsibleEmployee:id,name')->latest('id')->get(['id', 'listing_id', 'product_id', 'usable_quantity', 'responsible_employee_id'])->unique('listing_id');
        $listingPresentation = $listingIncidents->mapWithKeys(fn ($incident) => [$incident->listing_id => [
            'quantity' => $visibleStockProducts->contains($incident->product_id) ? $incident->usable_quantity : null,
            'responsible' => $incident->responsibleEmployee?->name,
        ]]);

        return app(MarketplaceOperationsSummaryService::class)->summary() + [
            'listingCount' => (clone $listings)->count(),
            'monitoredListings' => $page,
            'listingPresentation' => $listingPresentation,
            'responsibleOptions' => MarketplaceOperationIncident::query()->whereNull('resolved_at')->whereNotNull('responsible_employee_id')
                ->join('employees', 'employees.id', '=', 'marketplace_operation_incidents.responsible_employee_id')->select('employees.id', 'employees.name')->distinct()->orderBy('employees.name')->limit(200)->pluck('name', 'id'),
            // Match the same View permission and current listing filters. Do not
            // expose credentials, response payloads, or historical raw errors.
            'monitoringHistory' => MarketplaceMonitorObservation::query()
                ->whereIn('listing_id', (clone $listings)->reorder()->select('id'))
                ->with(['listing.product:id,name,sku', 'listing.platform:id,name'])
                ->orderByDesc('observed_at')->orderByDesc('id')
                ->paginate(25, ['id', 'listing_id', 'source', 'listing_active_state', 'featured_offer_state', 'source_status', 'observed_at'], 'monitor-history-page'),
            'listingLimitEffective' => $limit,
            'canManage' => app(MarketplaceOperationsAuthorization::class)->allows($this->actor(), MarketplaceOperationsPermission::Manage),
            'platforms' => MarketplacePlatform::query()->active()->orderBy('name')->get(),
            'accounts' => MarketplaceAccount::query()->with(['platform', 'connections.capabilities'])->orderBy('marketplace_platform_id')->orderBy('name')->get(),
        ];
    }

    public function credentialsConfigured(MarketplaceConnection $connection): bool
    {
        if (in_array($connection->driver, ['sharafdg_browser', 'microless_browser'], true)) {
            return (bool) config('marketplace_monitoring.browser_worker.enabled') && filled(config('marketplace_monitoring.browser_worker.url'));
        }
        $credentials = app(MarketplaceCredentialReferenceService::class)->credentials($connection);
        $required = match ($connection->driver) {
            'amazon_sp_api' => ['endpoint', 'marketplace_id', 'seller_id', 'lwa_client_id', 'lwa_client_secret', 'refresh_token'],
            'noon_api' => ['key_id', 'project_code', 'private_key'],
            'carrefour_maf_api' => [],
            default => null,
        };

        return $required === null
            ? filled($connection->getRawOriginal('credential_reference'))
            : (bool) ($credentials['enabled'] ?? false) && collect($required)->every(fn (string $key): bool => filled($credentials[$key] ?? null));
    }

    private function actor(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function loadConnectionSettings(): void
    {
        $this->connectionSettings = MarketplaceConnection::query()->with('capabilities')->get()->mapWithKeys(fn (MarketplaceConnection $connection): array => [
            $connection->id => ['priority_position' => $this->positionFromPriority($connection->priority), 'priority' => $connection->priority, 'capabilities' => $connection->capabilities->pluck('capability.value')->all()],
        ])->all();
    }

    private function priorityFromPosition(string $position, int $custom): int
    {
        return match ($position) {
            'primary' => 10,
            'fallback_1' => 20,
            'fallback_2' => 30,
            default => max(1, min(65535, $custom)),
        };
    }

    private function positionFromPriority(int $priority): string
    {
        return match ($priority) {
            10 => 'primary',
            20 => 'fallback_1',
            30 => 'fallback_2',
            default => 'custom',
        };
    }
}
