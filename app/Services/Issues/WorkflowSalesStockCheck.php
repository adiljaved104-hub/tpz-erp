<?php

namespace App\Services\Issues;

use App\Models\ManualSourcingShipmentPosting;
use App\Models\OrderFulfillmentItem;
use App\Models\StockMovement;
use Illuminate\Support\Facades\Schema;

class WorkflowSalesStockCheck
{
    public function invalid(?OrderFulfillmentItem $row): bool
    {
        if (! $row || ! $row->product_inventory_id) {
            return false;
        }
        if ($row->quantity <= 0) {
            return true;
        }
        $line = Schema::hasTable('web_sales_manual_sourcing_lines') ? $row->orderItem?->manualSourcingLine : null;
        if ($line && ($line->metadata['direct_fulfillment'] ?? false)) {
            $postings = ManualSourcingShipmentPosting::query()->where('sourcing_line_id', $line->id)->limit(2)->get();
            $posting = $postings->first();
            $order = $row->fulfillment?->order;
            $receipt = $posting?->purchaseReceipt;
            if ($postings->count() !== 1 || ! $order || ! $receipt || $posting->custody_mode !== 'direct_to_customer'
                || $posting->order_id !== $order->id || $posting->order_item_id !== $row->order_item_id
                || $posting->purchase_id !== $line->purchase_id || $posting->purchase_receipt_id !== $line->purchase_receipt_id
                || $posting->quantity !== $row->quantity || (int) $line->quantity !== $row->quantity
                || $receipt->custody_mode !== 'direct_to_customer' || $receipt->direct_fulfillment_order_id !== $order->id
                || $receipt->purchase_id !== $posting->purchase_id || $posting->purchase?->getRawOriginal('status') !== 'fully_received') {
                return true;
            }
            $items = $receipt->items()->limit(2)->get();
            $item = $items->first();
            if ($items->count() !== 1 || $item->product_id !== $line->product_id || (int) $item->accepted_quantity !== $row->quantity
                || (int) $item->damaged_quantity !== 0 || (int) $item->rejected_quantity !== 0) {
                return true;
            }
            foreach ([['purchase_receipt', $item], ['order_fulfillment', $order]] as [$type,$source]) {
                $movements = StockMovement::query()->where('movement_group', $receipt->movement_group)->where('movement_type', $type)
                    ->where('source_type', $source->getMorphClass())->where('source_id', $source->id)->limit(2)->get();
                $movement = $movements->first();
                if ($movements->count() !== 1 || $movement->product_inventory_id !== $row->product_inventory_id || $movement->quantity !== $row->quantity
                    || $movement->available_delta !== 0 || $movement->reserved_delta !== 0 || $movement->damaged_delta !== 0) {
                    return true;
                }
            }

            return false;
        }
        $movements = StockMovement::query()->where('source_type', $row->getMorphClass())->where('source_id', $row->id)->where('movement_type', 'order_fulfillment')->get(['available_delta']);

        return $movements->count() !== 1 || (int) $movements->sum('available_delta') !== -$row->quantity;
    }
}
