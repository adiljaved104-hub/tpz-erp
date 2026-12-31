<?php

namespace App\Services\Returns;

use App\Enums\CustomerReturnInspectionResult;
use App\Enums\InventoryLocationType;
use App\Enums\MarketplaceDispositionResult;
use App\Enums\MarketplaceReturnHandlingMode;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Orders\OrderResponsibilityScopeService;
use Illuminate\Database\Eloquent\Builder;

class CustomerReturnReadService
{
    public function usesMarketplaceDisposition(Warehouse $warehouse): bool
    {
        return $warehouse->location_type === InventoryLocationType::MarketplaceFulfilment
            && $warehouse->marketplacePlatform?->return_handling_mode !== MarketplaceReturnHandlingMode::ReturnDirectlyToCompany;
    }

    /** Read-only, deduplicated physical QC plus separately recorded marketplace disposition. */
    public function itemQcSummary(CustomerReturnItem $item): array
    {
        $item->loadMissing(['inspections.inspectedBy', 'inspections.damagedStockEvent',
            'removalItems.inspections.inspectedBy', 'removalItems.inspections.damagedStockEvent',
            'marketplaceDispositions', 'quarantine', 'customerReturn.items.marketplaceDispositions',
            'customerReturn.items.removalItems', 'removalItems.quantityEvents']);
        $inspections = $item->inspections->concat($item->removalItems->flatMap(fn ($line) => $line->inspections))
            ->unique('id')->sortBy('id')->values();
        $passed = (int) $inspections->where('result', CustomerReturnInspectionResult::Sellable)->sum('quantity');
        $failed = (int) $inspections->where('result', CustomerReturnInspectionResult::Damaged)->sum('quantity');
        $restocked = (int) $item->marketplaceDispositions->where('result', MarketplaceDispositionResult::Sellable)->sum('quantity');
        $nonSellable = (int) $item->marketplaceDispositions->where('result', MarketplaceDispositionResult::NonSellable)->sum('quantity');
        $resolvedIdentity = $item->quarantine?->status === 'resolved' ? (int) $item->quarantine->expected_quantity : 0;
        $pending = max(0, (int) $item->return_quantity - $passed - $failed - $restocked - $resolvedIdentity);
        $return = $item->customerReturn;
        // A partial removal receipt also sets the return's company destination.
        // Recorded disposition/removal provenance still owns its quantity stages.
        $marketplace = $return->items->contains(fn (CustomerReturnItem $sibling): bool => $sibling->marketplaceDispositions->isNotEmpty() || $sibling->removalItems->isNotEmpty())
            || $return->receiving_warehouse_id === null;
        $dispatched = (int) $item->removalItems->sum('dispatched_quantity');
        $received = $marketplace ? (int) $item->removalItems->sum('received_quantity')
            : ($return->received_at === null ? 0 : (int) $item->return_quantity);
        $pendingDispatch = (int) $item->removalItems->sum(fn ($line): int => max(0,
            $line->quantity - $line->dispatched_quantity - (int) $line->quantityEvents->where('event_type', 'cancel')->sum('quantity')));
        $held = $marketplace ? max(0, $nonSellable - $dispatched) : 0;
        $inTransit = max(0, $dispatched - $received);
        $pendingQc = $item->quarantine === null ? min($pending, max(0, $received - $passed - $failed)) : 0;
        $pendingReceipt = ! $marketplace && $return->received_at === null && $item->quarantine === null ? $pending : 0;
        $unclassified = $marketplace ? max(0, (int) $item->return_quantity - $restocked - $nonSellable - (int) ($item->quarantine?->expected_quantity ?? 0)) : 0;
        $status = match (true) {
            $item->quarantine !== null => $resolvedIdentity > 0 ? 'Identity review completed' : 'Wrong / Different Item',
            $pendingQc > 0 => $passed + $failed > 0 ? 'Partial QC' : 'Pending QC',
            $inTransit > 0 => 'Removal in transit',
            $pendingDispatch > 0 => 'Removal pending dispatch',
            $held > 0 => 'Marketplace-held non-sellable',
            $unclassified > 0 => 'Pending marketplace receipt / disposition',
            $pendingReceipt > 0 => 'Pending company receipt',
            $passed + $failed > 0 && $pending > 0 => 'Partial QC',
            $passed > 0 && $failed > 0 => 'Mixed',
            $failed > 0 => 'FAIL',
            $passed > 0 => 'PASS',
            $restocked === (int) $item->return_quantity => 'Marketplace restocked - no company QC',
            default => 'Pending QC',
        };

        return ['inspections' => $inspections, 'passed' => $passed, 'failed' => $failed,
            'marketplace_sellable' => $restocked, 'marketplace_non_sellable' => $nonSellable,
            'pending' => $pending, 'status' => $status,
            'marketplace_held' => $held, 'removal_pending_dispatch' => $pendingDispatch,
            'in_transit' => $inTransit, 'pending_qc' => $pendingQc,
            'pending_receipt' => $pendingReceipt, 'pending_disposition' => $unclassified];
    }

    public function returnHandlingGuidance(Warehouse $warehouse): string
    {
        if ($warehouse->location_type !== InventoryLocationType::MarketplaceFulfilment) {
            return 'Company-fulfilled order: confirm the actual receiving warehouse and physical receipt before recording QC.';
        }

        return match ($warehouse->marketplacePlatform?->return_handling_mode) {
            MarketplaceReturnHandlingMode::HoldNonSellableAtMarketplace => 'Saved handling: Hold Non-Sellable at Marketplace. Sellable units remain at the platform; non-sellable units stay there until removal is arranged. Company stock changes only after actual receipt and QC.',
            MarketplaceReturnHandlingMode::AutoReturnNonSellableToCompany => 'Saved handling: Auto Return Non-Sellable to Company. Sellable units remain at the platform. Track the non-sellable return through dispatch, physical company receipt and QC; the default company destination does not confirm arrival.',
            MarketplaceReturnHandlingMode::ReturnDirectlyToCompany => 'Saved handling: Return Directly to Company. Select the actual company receiving warehouse, confirm physical arrival, and classify sellable and damaged units through QC.',
            default => 'No marketplace return handling is configured. Ask Owner/Admin to configure it before processing marketplace disposition or company receipt.',
        };
    }

    public function query(User $user): Builder
    {
        return app(OrderResponsibilityScopeService::class)->applyCustomerReturns(CustomerReturn::query(), $user);
    }
}
