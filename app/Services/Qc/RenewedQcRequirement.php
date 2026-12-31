<?php

namespace App\Services\Qc;

use App\Enums\InventoryLocationType;
use App\Enums\ProductCondition;
use App\Enums\QcInspectionStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\QcDevice;
use App\Models\QcInspection;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The single policy for deciding which order lines require unit-level QC. */
class RenewedQcRequirement
{
    public function requires(OrderItem $item): bool
    {
        $product = $item->relationLoaded('product') ? $item->getRelation('product') : $item->product;

        if (! $this->conditionRequires($product?->condition)) {
            return false;
        }
        $order = $item->order;

        return $order === null || ! $this->isMarketplaceHeldOrder($order);
    }

    /** The source location, never the platform's name, determines prior FBA custody. */
    public function isMarketplaceHeldStock(?Warehouse $warehouse, ?int $platformId, bool $webSale = false): bool
    {
        return ! $webSale && $platformId !== null && $warehouse !== null
            && $warehouse->status
            && $warehouse->location_type === InventoryLocationType::MarketplaceFulfilment
            && $warehouse->marketplace_platform_id === $platformId;
    }

    public function isMarketplaceHeldOrder(Order $order): bool
    {
        $warehouse = $order->warehouse;
        if ($warehouse !== null && array_diff(['location_type', 'status', 'marketplace_platform_id'], array_keys($warehouse->getAttributes())) !== []) {
            $warehouse = Warehouse::query()->find($order->warehouse_id);
            $order->setRelation('warehouse', $warehouse);
        }

        return $this->isMarketplaceHeldStock($warehouse, $order->marketplace_platform_id, $order->web_sales_channel !== null);
    }

    /** Called after Product locks, inside the existing stock-posting transaction. */
    public function assertMarketplaceSourceSafe(Warehouse $warehouse, iterable $products): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Marketplace QC safety requires the stock transaction.');
        }
        $ids = collect($products)->filter(fn ($product): bool => $this->conditionRequires($product->condition))->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        // Match transfer QC lock order: Product, Device, current Inspection.
        $devices = QcDevice::query()->whereIn('product_id', $ids)->orderBy('id')->lockForUpdate()->get();
        $latest = QcInspection::query()->whereIn('device_id', $devices->modelKeys())
            ->orderBy('device_id')->orderByDesc('version')->lockForUpdate()->get()->unique('device_id');
        if ($latest->contains(fn (QcInspection $inspection): bool => $inspection->warehouse_id === $warehouse->id
            && $inspection->status !== QcInspectionStatus::Completed)) {
            throw ValidationException::withMessages(['items' => 'Resolve current pending, failed or rework QC for this marketplace source SKU before shipping.']);
        }
    }

    public function conditionRequires(mixed $condition): bool
    {
        return $condition === ProductCondition::Renewed || $condition === ProductCondition::Renewed->value;
    }

    public function requiredQuantity(OrderItem $item): int
    {
        if (! $this->requires($item)) {
            return 0;
        }

        $exceptionQuantity = app(RenewedQcExceptionSalesService::class)->reservedQuantity($item);

        return max(0, (int) $item->ordered_quantity - $exceptionQuantity);
    }

    public function orderHasRequiredLine(Order $order): bool
    {
        return $order->items()->with('product')->get()->contains(fn (OrderItem $item): bool => $this->requires($item->setRelation('order', $order)));
    }
}
