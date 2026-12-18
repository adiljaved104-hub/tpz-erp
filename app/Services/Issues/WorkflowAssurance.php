<?php

namespace App\Services\Issues;

use App\Enums\CustomerReturnStatus;
use App\Enums\WarrantyRepairStatus;
use App\Models\AccountingJournal;
use App\Models\AccountingObligation;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnInspection;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryReservation;
use App\Models\IssueHealthCheck;
use App\Models\IssueReport;
use App\Models\MarketplaceOrderInvoice;
use App\Models\OrderFulfillmentItem;
use App\Models\OrderLineFulfillment;
use App\Models\ProductInventory;
use App\Models\PurchaseItem;
use App\Models\PurchaseReceiptCorrection;
use App\Models\QcInspection;
use App\Models\StockTransferItem;
use App\Models\TaxInvoicePaymentEvent;
use App\Models\User;
use App\Models\WarrantyRepair;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Read-only business queries. Only monitoring evidence and cursors may be written. */
class WorkflowAssurance
{
    public function run(): int
    {
        $settings = app(IssueMonitoringSettings::class)->current();
        if (! $settings['enabled'] || ! $settings['workflow_enabled']) {
            return 0;
        }
        $lock = Cache::lock('issues:workflow-assurance', 300);
        if (! $lock->get()) {
            return 0;
        }
        $count = 0;
        try {
            foreach ($this->checks() as $key => [$model, $check]) {
                try {
                    $cursor = DB::table('issue_workflow_cursors')->where('check_key', $key)->first();
                    if ($cursor?->checked_at && now()->parse($cursor->checked_at)->greaterThan(now()->subMinutes($settings['interval_minutes']))) {
                        continue;
                    }
                    // Primary-key pages cycle through old and new records, catching later edits.
                    $rows = $model::query()->where('id', '>', $cursor?->last_id ?? 0)->orderBy('id')->limit($settings['batch_size'])->get();
                    $findings = [];
                    foreach ($rows as $row) {
                        // A consistent read prevents mismatches between the ledger and its balance.
                        $invalid = DB::transaction(function () use ($row, $check) {
                            $fresh = $row->fresh();
                            if (! $fresh) {
                                throw new \RuntimeException('Record changed during batch.');
                            }

                            return $check($fresh);
                        });
                        if ($invalid) {
                            $findings[] = $row->id;
                        }
                    }
                    foreach ($findings as $id) {
                        app(AutomaticIssueDetector::class)->capture('business_failure', 'workflow.'.$key.'.'.$id);
                    }
                    DB::table('issue_workflow_cursors')->updateOrInsert(['check_key' => $key], ['last_id' => $rows->isEmpty() ? 0 : $rows->last()->id, 'checked_at' => now()]);
                    $complete = (int) ($cursor?->last_id ?? 0) === 0 && $rows->isNotEmpty() && ! $model::query()->where('id', '>', $rows->last()->id)->exists();
                    $open = IssueReport::query()->where('source', 'automatic')->where('page', 'like', 'workflow.'.$key.'.%')->whereIn('status', ['open', 'investigating', 'reopened'])->exists();
                    $previous = IssueHealthCheck::query()->where('check_key', 'workflow.'.$key)->whereIn('status', ['warning', 'healthy'])->latest('id')->value('status') === 'warning';
                    $retained = $open || (! $complete && $previous);
                    $status = $findings || $retained ? 'warning' : ($complete ? 'healthy' : 'unknown');
                    $summary = count($findings).' finding(s) in '.$rows->count().' checked records. '.($retained ? 'Outstanding findings retained; review linked issues. ' : '').($complete ? 'Complete bounded scan.' : 'Partial/empty batch; no global clearance.');
                    IssueHealthCheck::query()->create(['check_key' => 'workflow.'.$key, 'status' => $status, 'summary' => $summary, 'checked_at' => now()]);
                    $count += $rows->count();
                } catch (Throwable $exception) {
                    $retained = IssueHealthCheck::query()->where('check_key', 'workflow.'.$key)->whereIn('status', ['warning', 'healthy'])->latest('id')->value('status') === 'warning';
                    IssueHealthCheck::query()->create(['check_key' => 'workflow.'.$key, 'status' => $retained ? 'warning' : 'unknown', 'summary' => 'Check incomplete ('.class_basename($exception).'). '.($retained ? 'Previous finding retained. ' : '').'No operational records modified.', 'checked_at' => now()]);
                }
            }

            return $count;
        } finally {
            $lock->release();
        }
    }

    private function checks(): array
    {
        return [
            'supplier_delivery' => [OrderLineFulfillment::class, function ($row): bool {
                if (! $row || $row->source_type !== 'supplier_direct') {
                    return false;
                }
                $delivered = (int) $row->events()->where('event_type', 'delivered')->sum('quantity');

                return (int) $row->fulfilled_quantity !== $delivered || $delivered > $row->requested_quantity
                    || ($delivered > 0 && ! AccountingObligation::query()->where('source_type', 'order_line_fulfillment')->where('source_id', $row->id)->exists());
            }],
            'return_completion' => [CustomerReturn::class, function ($row): bool {
                if (! $row || $row->getRawOriginal('status') !== 'completed') {
                    return false;
                }
                $items = $row->items()->limit(251)->get();
                if ($items->count() > 250) {
                    throw new \RuntimeException('Return exceeds the bounded monitoring limit.');
                }
                foreach ($items as $item) {
                    $marketplace = (int) $item->marketplaceDispositions()->where('result', 'sellable')->sum('quantity');
                    $inspected = (int) CustomerReturnInspection::query()->where('customer_return_item_id', $item->id)
                        ->orWhereIn('marketplace_return_removal_item_id', $item->removalItems()->select('id'))->sum('quantity');
                    $resolved = (int) $item->quarantine()->where('status', 'resolved')->sum('expected_quantity');
                    if ($marketplace + $inspected + $resolved !== $item->return_quantity) {
                        return true;
                    }
                }

                return false;
            }],
            'invoice_payments' => [TaxInvoicePaymentEvent::class, function ($row): bool {
                if (! $row || $row->source !== 'manual_status' || $row->invoice?->status !== 'issued') {
                    return false;
                }

                // Manual status records are full paid/unpaid snapshots, never installments.
                return match ($row->status) {
                    'paid' => bccomp((string) $row->payment_received_aed, (string) $row->invoice->grand_total, 2) !== 0 || bccomp((string) $row->balance_due_aed, '0', 2) !== 0,
                    'unpaid' => bccomp((string) $row->payment_received_aed, '0', 2) !== 0 || bccomp((string) $row->balance_due_aed, (string) $row->invoice->grand_total, 2) !== 0,
                    default => true,
                };
            }],
            'sales_stock' => [OrderFulfillmentItem::class, fn ($row) => app(WorkflowSalesStockCheck::class)->invalid($row)],
            'qc' => [QcInspection::class, fn ($row) => $row && ($row->getRawOriginal('status') === 'completed' && ! $row->certificate()->exists())],
            // Same balance rule as InventoryReconciliationService, applied to a bounded page.
            'inventory' => [ProductInventory::class, function ($row): bool {
                if (! $row) {
                    return false;
                }
                foreach (['available_quantity', 'reserved_quantity', 'damaged_quantity', 'qc_pending_quantity', 'marketplace_non_sellable_quantity'] as $field) {
                    if ($row->$field < 0) {
                        return true;
                    }
                }
                $last = $row->movements()->latest('id')->first();

                return $last === null ? $row->totalOnHand() !== 0 : ($last->available_after !== $row->available_quantity || $last->reserved_after !== $row->reserved_quantity || $last->damaged_after !== $row->damaged_quantity);
            }],
            'allocations' => [InventoryAllocationBalance::class, fn ($row) => $row && ($row->reserved_quantity < 0 || $row->allocated_quantity < $row->reserved_quantity)],
            'allocation_totals' => [ProductInventory::class, fn ($row) => $row && $row->allocationBalances()->sum('allocated_quantity') > $row->available_quantity],
            'reservations' => [InventoryReservation::class, fn ($row) => $row && $row->quantity <= 0],
            'handover' => [StockTransferItem::class, fn ($row) => $row && ($row->quantity <= 0 || min($row->received_quantity, $row->returned_quantity, $row->lost_quantity, $row->dispatched_quantity) < 0 || $row->received_quantity + $row->returned_quantity + $row->lost_quantity > $row->dispatched_quantity)],
            // Mirror PurchaseReconciliationService including GRN correction accounting.
            'purchasing' => [PurchaseItem::class, function ($row): bool {
                if (! $row) {
                    return false;
                }
                $received = (int) $row->receiptItems()->selectRaw('COALESCE(SUM(accepted_quantity + damaged_quantity), 0) AS aggregate')->value('aggregate');
                $received -= (int) PurchaseReceiptCorrection::query()->where('purchase_item_id', $row->id)->selectRaw('COALESCE(SUM(-adjustment_quantity), 0) AS aggregate')->value('aggregate');

                return $received !== $row->received_quantity || (int) $row->receiptItems()->sum('rejected_quantity') !== $row->rejected_quantity;
            }],
            // Failed attempt records are reliable signals; no inferred invoice eligibility.
            'invoices' => [MarketplaceOrderInvoice::class, fn ($row) => $row && in_array($row->status, ['failed', 'generated'], true) && $row->tax_invoice_id === null],
            'returns' => [CustomerReturn::class, fn ($row) => $row && CustomerReturnStatus::tryFrom((string) $row->getRawOriginal('status')) === null],
            'repairs' => [WarrantyRepair::class, fn ($row) => $row && (WarrantyRepairStatus::tryFrom((string) $row->getRawOriginal('status')) === null || $row->moved_to_damaged_quantity < 0 || $row->moved_to_damaged_quantity > $row->quantity)],
            // Posted journals must balance to a positive amount; drafts are excluded.
            'finance' => [AccountingJournal::class, function ($row): bool {
                if (! $row || $row->getRawOriginal('status') !== 'posted') {
                    return false;
                }
                $debit = (string) $row->lines()->sum('debit');
                $credit = (string) $row->lines()->sum('credit');

                return bccomp($debit, $credit, 2) !== 0 || bccomp($debit, '0', 2) <= 0;
            }],
            // Retained Sanctum rows alone do not prove access: inactive-account
            // middleware already denies them. Verify the actual reporting gate.
            'inactive_access' => [User::class, fn ($row) => $row && $row->employee?->status === false && app(IssueManagement::class)->canReport($row)],
        ];
    }
}
