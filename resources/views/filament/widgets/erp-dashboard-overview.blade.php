@php
    $icons = [
        'orders' => 'heroicon-o-shopping-bag', 'revenue' => 'heroicon-o-banknotes', 'quick_purchase' => 'heroicon-o-plus-circle', 'record_return' => 'heroicon-o-arrow-uturn-left',
        'inventory_units' => 'heroicon-o-cube', 'inventory_value' => 'heroicon-o-chart-bar-square',
        'sellable_inventory' => 'heroicon-o-archive-box', 'low_stock' => 'heroicon-o-exclamation-triangle', 'out_of_stock' => 'heroicon-o-x-circle',
        'damaged' => 'heroicon-o-exclamation-triangle', 'qc_pending' => 'heroicon-o-magnifying-glass-circle', 'marketplace_inventory' => 'heroicon-o-building-storefront',
        'returns' => 'heroicon-o-arrow-uturn-left', 'claims' => 'heroicon-o-shield-check',
        'warranty' => 'heroicon-o-wrench-screwdriver', 'internal_repairs' => 'heroicon-o-cog-6-tooth',
        'complaints' => 'heroicon-o-megaphone', 'tasks' => 'heroicon-o-clipboard-document-check',
        'chat_unread' => 'heroicon-o-chat-bubble-left-right', 'notifications' => 'heroicon-o-bell',
        'attendance_present' => 'heroicon-o-user-group', 'attendance_late' => 'heroicon-o-clock',
        'attendance_absent' => 'heroicon-o-user-minus', 'pending_leave' => 'heroicon-o-calendar-days',
        'warning_acknowledgments' => 'heroicon-o-exclamation-circle', 'notice_acknowledgments' => 'heroicon-o-document-check',
    ];
    $cardsByKey = $cards->keyBy('key');
@endphp

<x-filament-widgets::widget x-data="{}" x-on:tpz-tax-invoice-reopen.window="setTimeout(() => $wire.mountAction('createWorkspaceTaxInvoice'), 250)">


    <div class="erp-dashboard-stack" data-dashboard-role="{{ $role_label }}" data-dashboard-customizing="{{ $customize_mode ? 'true' : 'false' }}">
            <div class="tpz-responsive-dashboard tpz-b74-dashboard">

                @php
                    // Use the user's display timezone, falling back to the company timezone.
                    // Time-of-day greeting changes when this Livewire dashboard refreshes.
                    $localNow = \Carbon\CarbonImmutable::now(app(\App\Services\UserTimezoneResolver::class)->resolve(auth()->user()));
                    $greeting = match (true) {
                        $localNow->hour < 12 => 'Good morning',
                        $localNow->hour < 17 => 'Good afternoon',
                        default => 'Good evening',
                    };
                @endphp
                <div class="tpz-home-welcome tpz-home-welcome--greeting">
                    <div>
                        <h1>{{ $greeting }}, {{ auth()->user()->name }} <span aria-hidden="true">👋</span></h1>
                        <p>Here's what's happening in TPZ ONE today.</p>
                    </div>
                    <div class="tpz-dashboard-date-filters">
                        <time datetime="{{ $localNow->toDateString() }}">{{ $localNow->format('D, d M Y') }}</time>
                        <div class="tpz-native-period" aria-label="Dashboard date range">
                            @foreach (['today' => 'Today', 'week' => 'Week', 'month' => 'Month', 'custom' => 'Custom'] as $key => $label)
                                <x-filament::button type="button" size="xs" :color="$period === $key ? 'primary' : 'gray'" :outlined="$period !== $key" wire:click="setPeriod('{{ $key }}')" :aria-pressed="$period === $key ? 'true' : 'false'">{{ $label }}</x-filament::button>
                            @endforeach
                        </div>
                        @if ($period === 'custom')
                            <div class="tpz-dashboard-custom-period">
                                <label>From <x-filament::input.wrapper><x-filament::input type="date" wire:model="customFrom" /></x-filament::input.wrapper></label>
                                <label>To <x-filament::input.wrapper><x-filament::input type="date" wire:model="customTo" /></x-filament::input.wrapper></label>
                                <x-filament::button type="button" size="xs" wire:click="applyCustomRange">Apply</x-filament::button>
                                @error('customFrom') <span class="tpz-dashboard-period-error">{{ $message }}</span> @enderror
                                @error('customTo') <span class="tpz-dashboard-period-error">{{ $message }}</span> @enderror
                            </div>
                        @endif
                    </div>
                </div>

                <div wire:loading.delay wire:target="setPeriod,applyCustomRange,inventoryScope,inventoryTeamId,inventoryEmployeeId" class="tpz-dashboard-updating" role="status" aria-live="polite">Updating your authorized dashboard…</div>

                @if($dashboard_sales['executive'] !== [])
                    <section class="tpz-dashboard-executive" aria-label="Executive Overview">
                        @foreach($dashboard_sales['executive'] as $metric)<x-dashboard.metric :metric="$metric" />@endforeach
                    </section>
                @endif

                <div class="tpz-dashboard-operations">
                    @php
                        $salesOperations = collect($reference_kpis)->whereIn('label', ['Sales Orders', 'Web Sales', 'Stock Requests', 'Transfers (In/Out)']);
                        $returnOperations = collect($reference_kpis)->whereIn('label', ['Total Returns', 'Pending Returns', 'Received Returns', 'QC Pending', 'QC Completed', 'Sellable Returns', 'Damaged Returns', 'Completed Returns']);
                    @endphp
                    @if($salesOperations->isNotEmpty())
                        <section class="tpz-dashboard-panel" aria-label="Sales Operations">
                            <header class="tpz-dashboard-panel-header"><h2><x-filament::icon icon="heroicon-o-building-storefront" class="size-5" />Sales Operations</h2></header>
                            <div class="tpz-dashboard-compact-grid">
                                @foreach($salesOperations as $metric)
                                    @php
                                        $metric['icon'] = match($metric['label']) {'Sales Orders' => 'heroicon-o-shopping-bag', 'Web Sales' => 'heroicon-o-globe-alt', 'Stock Requests' => 'heroicon-o-clipboard-document-list', default => 'heroicon-o-arrows-right-left'};
                                    @endphp
                                    <x-dashboard.metric :metric="$metric" compact />
                                @endforeach
                            </div>
                        </section>
                    @endif
                    @if($returnOperations->isNotEmpty())
                        <section class="tpz-dashboard-panel is-returns" aria-label="Returns and QC">
                            <header class="tpz-dashboard-panel-header"><h2><x-filament::icon icon="heroicon-o-arrow-uturn-left" class="size-5" />Returns &amp; QC</h2></header>
                            <div class="tpz-dashboard-compact-grid">
                                @foreach($returnOperations as $metric)
                                    @php
                                        $metric['icon'] = match($metric['label']) {'QC Pending', 'QC Completed' => 'heroicon-o-magnifying-glass', 'Sellable Returns' => 'heroicon-o-archive-box', 'Damaged Returns' => 'heroicon-o-exclamation-triangle', default => 'heroicon-o-arrow-uturn-left'};
                                        $metric['tone'] = match($metric['label']) {'Pending Returns' => 'amber', 'QC Pending' => 'violet', 'QC Completed', 'Sellable Returns', 'Completed Returns' => 'green', 'Received Returns' => 'blue', default => 'rose'};
                                        $metric['unitsLabel'] = 'units';
                                        $metric['description'] = 'Distinct return records and applicable actual quantities in the selected created-date cohort. Partial and mixed cards overlap; cancelled returns add no units.';
                                    @endphp
                                    <x-dashboard.metric :metric="$metric" compact />
                                @endforeach
                            </div>
                            <p class="tpz-dashboard-section-note">Partial and mixed outcomes overlap across cards. Cancelled records add no units.</p>
                        </section>
                    @endif
                </div>

                @if($dashboard_sales['enabled'])<x-dashboard.sales-analytics :chart="$dashboard_sales['chart']" />@endif

                <div class="tpz-dashboard-workspace-grid">

                    <x-filament::section compact heading="My Workspace">
                        <div class="tpz-home-list">
                            @forelse ($cards->whereIn('key', ['tasks', 'chat_unread', 'notifications']) as $item)
                                <a href="{{ app(\App\Services\Navigation\WorkspaceDestination::class)->forUrl($item['url']) }}" title="{{ $item['description'] }}">
                                    <x-filament::icon :icon="$icons[$item['key']]" class="tpz-home-row-icon" />
                                    <span class="tpz-home-row-label">{{ $item['label'] }}</span>
                                    <b>{{ number_format($item['value']) }}</b>
                                </a>
                            @empty
                                <div class="tpz-empty">No authorized workspace items.</div>
                            @endforelse
                        </div>
                    </x-filament::section>

                    <x-filament::section compact heading="Recent Activity">
                        @if($recent_activity['enabled'])
                            <x-slot name="afterHeader">
                                <a href="{{ \App\Filament\Resources\StockMovements\StockMovementResource::getUrl() }}" class="tpz-native-view-all">View all</a>
                            </x-slot>
                        @endif
                        <div class="tpz-home-list tpz-home-activity">
                            @if ($recent_activity['enabled'])
                                @forelse ($recent_activity['movements']->take(5) as $movement)
                                    @php
                                        $movementType = strtolower((string) ($movement->movement_type?->value ?? $movement->movement_type?->label() ?? 'movement'));
                                        $activityIcon = match (true) {
                                            str_contains($movementType, 'transfer') => 'heroicon-o-arrows-right-left',
                                            str_contains($movementType, 'request') => 'heroicon-o-clipboard-document-check',
                                            str_contains($movementType, 'adjust') => 'heroicon-o-adjustments-horizontal',
                                            default => 'heroicon-o-cube',
                                        };
                                        $activityTime = $movement->occurred_at
                                            ? app(\App\Services\UserTimezoneResolver::class)->date($movement->occurred_at, auth()->user())
                                            : null;
                                    @endphp
                                    <div class="tpz-list-row">
                                        <span class="tpz-home-activity-icon"><x-filament::icon :icon="$activityIcon" class="size-4" /></span>
                                        <span class="tpz-home-row-label">
                                            <strong>{{ $movement->product?->sku ?? $movement->reference }}</strong>
                                            <small>{{ $movement->movement_type?->label() ?? 'Inventory movement' }}</small>
                                        </span>
                                        <time datetime="{{ $activityTime?->toIso8601String() }}" title="{{ $activityTime?->format('d M Y H:i T') }}">{{ $activityTime?->diffForHumans() ?? '—' }}</time>
                                    </div>
                                @empty
                                    <div class="tpz-empty">No recent inventory activity.</div>
                                @endforelse
                            @else
                                <div class="tpz-empty">No authorized activity available.</div>
                            @endif
                        </div>
                    </x-filament::section>

                    <x-filament::section compact heading="Quick Actions">
                        <div class="tpz-home-actions">
                            @forelse ($quick_actions as $action)
                                @if($action['module'] === 'stockInventory')
                                    <a href="{{ app(\App\Services\Navigation\WorkspaceDestination::class)->forUrl($action['url']) }}">
                                        <x-filament::icon :icon="$action['icon']" class="tpz-native-action-icon size-4" />
                                        <span>{{ $action['label'] }}</span>
                                    </a>
                                @elseif(in_array($action['module'], ['createWorkspaceWebSale', 'createWorkspaceTaxInvoice'], true))
                                    <button type="button" wire:click="mountAction('{{ $action['module'] }}')" wire:loading.attr="disabled">
                                        <x-filament::icon :icon="$action['icon']" class="tpz-native-action-icon size-4" />
                                        <span>{{ $action['label'] }}</span>
                                    </button>
                                @else
                                <button type="button" wire:click="openWorkspaceRecordDialog('{{ $action['module'] }}', 'create')" wire:loading.attr="disabled">
                                    <x-filament::icon :icon="$action['icon']" class="tpz-native-action-icon size-4" />
                                    <span>{{ $action['label'] }}</span>
                                </button>
                                @endif
                            @empty
                                <div class="tpz-empty">No authorized actions available.</div>
                            @endforelse
                            @if(app(\App\Services\Authorization\InventoryAuthorization::class)->allows(auth()->user(), \App\Enums\InventoryPermission::AdjustStock))
                                <button type="button" wire:click="mountAction('stockAdjustment')"><x-filament::icon icon="heroicon-o-adjustments-horizontal" class="size-4" /><span>Stock Adjustment</span></button>
                            @endif
                        </div>
                    </x-filament::section>

                </div>
                @if (! empty($warehouse_breakdown))
                    <x-filament::section compact heading="Inventory & Warehouse" description="Authorized inventory balances. Dated historical balances are labelled; other figures show current stock.">
                        <div class="tpz-native-detail-card-grid tpz-dashboard-inventory-unified" aria-label="Inventory metrics and warehouses">
                            @foreach (['inventory_units', 'sellable_inventory', 'inventory_value', 'low_stock', 'out_of_stock', 'damaged', 'qc_pending', 'marketplace_inventory'] as $inventoryKey)
                                @if ($card = $cardsByKey->get($inventoryKey))
                                    @include('filament.widgets.dashboard.native-metric', ['card' => $card, 'icons' => $icons])
                                @endif
                            @endforeach
                            @include('filament.widgets.dashboard.warehouse-overview')
                        </div>
                    </x-filament::section>
                @endif

                @include('filament.widgets.dashboard.employee-holdings-section')
                @include('filament.widgets.dashboard.native-operational-sections')
                @if(in_array('inventory_intelligence', $visible_widget_keys, true) && $inventory_intelligence !== null)
                    <div class="tpz-native-intelligence" aria-label="Inventory Intelligence">
                        @include('filament.widgets.dashboard.inventory-intelligence')
                    </div>
                @endif
            </div>
    </div>
    <x-filament-actions::modals />
</x-filament-widgets::widget>
