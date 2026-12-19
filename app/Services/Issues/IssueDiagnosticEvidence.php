<?php

namespace App\Services\Issues;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ProductInventories\ProductInventoryResource;
use App\Filament\Resources\WebSalesOrders\WebSalesOrderResource;
use App\Models\IssueReport;
use App\Models\OrderFulfillmentItem;
use App\Models\ProductInventory;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class IssueDiagnosticEvidence
{
    public function forReport(User $user, IssueReport $report): array
    {
        abort_unless(app(IssueManagement::class)->owner($user) && app(IssueManagement::class)->view($user, $report), 403);
        if ($report->source !== 'automatic') {
            return [];
        }
        $result = ['operation' => $report->page, 'fields' => [], 'links' => []];
        if (preg_match('/\Aworkflow\.(sales_stock|inventory)\.([1-9][0-9]*)\z/', $report->page ?? '', $match)) {
            $id = (int) $match[2];
            if ($match[1] === 'inventory') {
                $row = ProductInventory::find($id);
                if (! $row) {
                    $result['fields'] = ['Affected inventory' => '#'.$id.' is unavailable; no healthy state assumed.'];

                    return $result;
                }
                $movement = $row->movements()->latest('id')->first();
                $result['fields'] = ['Affected inventory' => '#'.$id.' · '.$row->product?->sku, 'Rule' => 'Latest ledger snapshot must match available / reserved / damaged balances. Positive balances require a ledger.',
                    'Current balances' => $row->available_quantity.' / '.$row->reserved_quantity.' / '.$row->damaged_quantity,
                    'Latest movement' => $movement ? '#'.$movement->id.' · '.$movement->getRawOriginal('movement_type') : 'No ledger observation',
                    'Ledger snapshot' => $movement ? $movement->available_after.' / '.$movement->reserved_after.' / '.$movement->damaged_after : 'Unavailable'];
                $result['links'][] = ['label' => 'Open authorized inventory record', 'url' => ProductInventoryResource::getUrl('view', ['record' => $row])];
            } else {
                $row = OrderFulfillmentItem::find($id);
                if (! $row) {
                    $result['fields'] = ['Affected fulfillment' => '#'.$id.' is unavailable; no healthy state assumed.'];

                    return $result;
                }
                $order = $row->fulfillment?->order;
                $movements = StockMovement::where('source_type', $row->getMorphClass())->where('source_id', $row->id)->where('movement_type', 'order_fulfillment')->get(['available_delta']);
                $result['fields'] = ['Affected fulfillment item' => '#'.$id, 'Order' => $order?->reference ?? 'Unavailable', 'Quantity' => $row->quantity,
                    'Rule' => 'Warehouse fulfillment requires one linked deduction. Direct-to-customer sourcing requires verified posting, receipt and paired zero-delta movements.',
                    'Warehouse-linked movements' => $movements->count(), 'Warehouse deduction' => $movements->sum('available_delta'),
                    'Current rule result' => app(WorkflowSalesStockCheck::class)->invalid($row) ? 'Finding remains; Owner investigation required.' : 'Current stock rule passes; retain historical occurrence evidence.'];
                if ($order) {
                    $resource = $order->web_sales_channel ? WebSalesOrderResource::class : OrderResource::class;
                    $result['links'][] = ['label' => 'Open authorized order record', 'url' => $resource::getUrl('view', ['record' => $order])];
                }
            }
        } elseif ($report->page === 'health.failed_jobs') {
            $rows = DB::table('failed_jobs')->orderByDesc('id')->limit(20)->get(['id', 'connection', 'queue', 'failed_at']);
            $result['fields'] = ['Scope' => 'Up to 20 retained failed-job records; historical failures do not prove a current worker outage.', 'Failed jobs' => $rows->map(fn ($r) => '#'.$r->id.' · '.$r->connection.' / '.$r->queue.' · '.$r->failed_at)->implode('; ') ?: 'No retained failures.'];
        } elseif ($report->page === 'health.backups') {
            $last = DB::table('issue_health_checks')->where('check_key', 'backups')->latest('id')->first();
            $result['fields'] = ['Latest recorded backup observation' => $last?->summary ?? 'Unavailable', 'Checked at' => $last?->checked_at ?? 'Unknown', 'Scope' => 'Latest observed backup health; verify the separate guarded release backup receipt before deployment.'];
        }

        return $result;
    }
}
