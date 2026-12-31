<?php

namespace App\Filament\Resources\StockTransfers\Schemas;

use App\Enums\InventoryLocationType;
use App\Enums\QcPermission;
use App\Enums\StockTransferPermission;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\Authorization\QcAuthorization;
use App\Services\Authorization\StockTransferAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Qc\QcStockTransferReadinessService;
use App\Services\UserTimezoneResolver;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class StockTransferInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $record = $schema->getRecord();
        $user = auth()->user();
        $cost = $user instanceof User && app(StockTransferAuthorization::class)->allows($user, StockTransferPermission::ViewCost, $record instanceof StockTransfer ? $record : null);
        $qcVisible = $user instanceof User && $record instanceof StockTransfer
            && app(QcAuthorization::class)->allows($user, QcPermission::ViewOrderAssignments)
            && app(QcStockTransferReadinessService::class)->isRequired($record);
        $exceptionVisible = $user instanceof User && $record instanceof StockTransfer
            && app(StockTransferAuthorization::class)->allows($user, StockTransferPermission::View, $record)
            && app(QcAuthorization::class)->allows($user, QcPermission::View);
        $relation = $cost ? 'costedDisplayItems' : 'displayItems';
        $closed = $record instanceof StockTransfer ? $record->closedUnshippedQuantities() : [];
        $entries = [TextEntry::make('sku')->label('SKU'), TextEntry::make('product_name')->label('Product'), TextEntry::make('quantity')->label('Requested'), TextEntry::make('dispatched_quantity')->label('Shipped'), TextEntry::make('received_quantity')->label('Previously Received'), TextEntry::make('inTransitQuantity')->label('Remaining')->state(fn ($record): int => max(0, (int) $record->inTransitQuantity())), TextEntry::make('shortage_quantity')->label('Shortage')->state(fn ($record): int => max(0, (int) $record->quantity - (int) $record->received_quantity - (int) $record->returned_quantity - (int) $record->lost_quantity - ($closed[$record->id] ?? 0)))];
        $columns = collect(['SKU', 'Product', 'Requested', 'Shipped', 'Previously Received', 'Remaining', 'Shortage'])->map(fn (string $label) => TableColumn::make($label))->all();
        $entries[] = TextEntry::make('unshipped_quantity')->label('Not Shipped')->state(fn ($record): int => max(0, (int) $record->quantity - (int) $record->dispatched_quantity));
        $entries[] = TextEntry::make('returned_quantity')->label('Returned');
        $entries[] = TextEntry::make('lost_quantity')->label('Confirmed Lost');
        $columns[] = TableColumn::make('Not Shipped');
        $columns[] = TableColumn::make('Returned');
        $columns[] = TableColumn::make('Confirmed Lost');
        $entries[] = TextEntry::make('closed_at_source')->label('Closed at Source')->state(fn ($record): int => $closed[$record->id] ?? 0);
        $columns[] = TableColumn::make('Closed at Source');
        if ($cost) {
            $entries[] = TextEntry::make('dispatch_unit_cost')->label('Dispatch Cost')->money('AED', decimalPlaces: 2);
            $columns[] = TableColumn::make('Dispatch Cost');
        }

        $components = [
            Section::make('Stock Transfer')->columns(2)->schema([
                TextEntry::make('reference'), TextEntry::make('status')->badge(), TextEntry::make('sourceWarehouse.name')->label('From'), TextEntry::make('destinationWarehouse.name')->label('To'),
                TextEntry::make('transfer_date')->date('d M Y'), TextEntry::make('handledBy.name')->label('Handled By')->placeholder('—'), TextEntry::make('dispatched_at')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A'))->placeholder('—'), TextEntry::make('received_at')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A'))->placeholder('—'), TextEntry::make('notes')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make('Products')->schema([RepeatableEntry::make($relation)->hiddenLabel()->schema($entries)->table($columns)->columnSpanFull()]),
            Section::make('Stock Source Reservations')
                ->visible(fn (): bool => $user instanceof User && $record instanceof StockTransfer && $record->destinationWarehouse->location_type === InventoryLocationType::MarketplaceFulfilment && app(InventoryAllocationService::class)->canSelectOrderSources($user))
                ->description('Reservation history records the original allocation holder. It does not change stock ownership or approve QC.')
                ->schema([
                    TextEntry::make('stock_source_reservations')->hiddenLabel()->listWithLineBreaks()
                        ->state(fn (StockTransfer $record): array => $record->reservations()
                            ->with(['item', 'reservation.allocationLines.account'])->orderBy('id')->get()
                            ->flatMap(fn ($link) => $link->reservation?->allocationLines->map(fn ($line): string => "{$link->item->sku} · {$line->account->name} · {$line->quantity} units · {$link->status}") ?? collect())
                            ->all())
                        ->placeholder('No stock sources reserved. Employee-owned stock must be selected using Reserve Stock Sources before shipping.'),
                ]),
            Section::make('Timeline')->collapsed()->schema([RepeatableEntry::make('statusEvents')->hiddenLabel()->schema([TextEntry::make('to_status')->label('Status')->badge(), TextEntry::make('actor.name')->label('By'), TextEntry::make('created_at')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A')), TextEntry::make('reason')->placeholder('—')])->table([TableColumn::make('Status'), TableColumn::make('By'), TableColumn::make('When'), TableColumn::make('Reason')])]),
        ];

        if ($qcVisible) {
            $readiness = app(QcStockTransferReadinessService::class)->forTransfer($record);
            $components[] = Section::make('QC Readiness')->schema([
                TextEntry::make('qc_status')->label('QC Status')->state(str($readiness['status'])->replace('_', ' ')->title()->toString())->badge(),
                TextEntry::make('qc_units')->label('Physically inspected and passed')->state("{$readiness['valid']} units"),
                TextEntry::make('qc_exempt_units')->label('QC-exempt — not inspected')->state("{$readiness['exempt']} units"),
                TextEntry::make('qc_remaining')->label('QC Needed')->state((string) $readiness['remaining']),
                TextEntry::make('qc_dispatch_gate')->label('Dispatch gate')->state($readiness['status'] === 'ready'
                    ? 'Ready for dispatch.'
                    : 'Only quantities covered by valid physical QC or an approved exception may ship. Resolve any QC attention warning first.')
                    ->color($readiness['status'] === 'ready' ? 'success' : 'danger')->columnSpanFull(),
                RepeatableEntry::make('qcAssignments')->hiddenLabel()->schema([
                    TextEntry::make('device.reference')->label('QC ID'),
                    TextEntry::make('device.serial')->label('Serial'),
                    TextEntry::make('certificate.snapshot.grade')->label('Grade'),
                    TextEntry::make('certificate_version')->label('Certificate Version'),
                    TextEntry::make('assigned_at')->label('Assigned')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A')),
                    TextEntry::make('released_at')->label('Assignment State')->formatStateUsing(fn ($state): string => $state === null ? 'Active' : 'Released')->badge(),
                    TextEntry::make('transfer.dispatched_at')->label('Dispatched')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A'))->placeholder('—'),
                    TextEntry::make('transfer.received_at')->label('Received')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A'))->placeholder('—'),
                ])->table([
                    TableColumn::make('QC ID'), TableColumn::make('Serial'), TableColumn::make('Grade'), TableColumn::make('Certificate Version'),
                    TableColumn::make('Assigned'), TableColumn::make('Assignment State'), TableColumn::make('Dispatched'), TableColumn::make('Received'),
                ])->columnSpanFull(),
            ]);
        }

        if ($exceptionVisible && ($record->qcExceptions()->exists() || app(QcStockTransferReadinessService::class)->isRequired($record))) {
            $readiness = app(QcStockTransferReadinessService::class)->forTransfer($record);
            $components[] = Section::make('QC Exceptions — not physical QC passes')
                ->description('Shares Purchasing QC exception activation and permissions. Approval does not create an inspection or certificate, reserve stock, or move inventory. Revoked and cancelled approvals remain in history.')
                ->schema([
                    RepeatableEntry::make('qc_exception_coverage')->state($readiness['lines'])->hiddenLabel()->schema([
                        TextEntry::make('sku')->label('SKU'), TextEntry::make('required')->label('QC required'),
                        TextEntry::make('valid')->label('Physically inspected'), TextEntry::make('exempt')->label('QC-exempt'),
                        TextEntry::make('remaining')->label('Still needs QC'),
                        TextEntry::make('exception_safety')->label('Source SKU QC'),
                    ])->table(array_map(fn (string $label) => TableColumn::make($label), ['SKU', 'QC required', 'Physically inspected', 'QC-exempt', 'Still needs QC', 'Source SKU QC'])),
                    RepeatableEntry::make('qcExceptions')->label('Approval history')->schema([
                        TextEntry::make('id')->label('Approval #'), TextEntry::make('transferItem.sku')->label('SKU'),
                        TextEntry::make('quantity')->label('QC-exempt units'), TextEntry::make('approvedBy.name')->label('Approved by'),
                        TextEntry::make('approved_at')->label('Approved')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A')),
                        TextEntry::make('reason')->label('Reason')->wrap(),
                        TextEntry::make('revoked_at')->label('Revoked')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A'))->placeholder('—'),
                        TextEntry::make('revokedBy.name')->label('Revoked by')->placeholder('—'), TextEntry::make('revocation_reason')->label('Revocation reason')->placeholder('—')->wrap(),
                    ])->table(array_map(fn (string $label) => TableColumn::make($label), ['Approval #', 'SKU', 'QC-exempt units', 'Approved by', 'Approved', 'Reason', 'Revoked', 'Revoked by', 'Revocation reason']))->columnSpanFull(),
                ]);
        }

        return $schema->components($components);
    }
}
