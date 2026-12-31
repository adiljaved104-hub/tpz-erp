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
            'marketplaceDispositions', 'quarantine']);
        $inspections = $item->inspections->concat($item->removalItems->flatMap(fn ($line) => $line->inspections))
            ->unique('id')->sortBy('id')->values();
        $passed = (int) $inspections->where('result', CustomerReturnInspectionResult::Sellable)->sum('quantity');
        $failed = (int) $inspections->where('result', CustomerReturnInspectionResult::Damaged)->sum('quantity');
        $restocked = (int) $item->marketplaceDispositions->where('result', MarketplaceDispositionResult::Sellable)->sum('quantity');
        $nonSellable = (int) $item->marketplaceDispositions->where('result', MarketplaceDispositionResult::NonSellable)->sum('quantity');
        $resolvedIdentity = $item->quarantine?->status === 'resolved' ? (int) $item->quarantine->expected_quantity : 0;
        $pending = max(0, (int) $item->return_quantity - $passed - $failed - $restocked - $resolvedIdentity);
        $status = match (true) {
            $item->quarantine !== null => $resolvedIdentity > 0 ? 'Identity review completed' : 'Wrong / Different Item',
            $passed + $failed > 0 && $pending > 0 => 'Partial QC',
            $passed > 0 && $failed > 0 => 'Mixed',
            $failed > 0 => 'FAIL',
            $passed > 0 => 'PASS',
            $restocked === (int) $item->return_quantity => 'Marketplace restocked - no company QC',
            default => 'Pending QC',
        };

        return ['inspections' => $inspections, 'passed' => $passed, 'failed' => $failed,
            'marketplace_sellable' => $restocked, 'marketplace_non_sellable' => $nonSellable,
            'pending' => $pending, 'status' => $status];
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
