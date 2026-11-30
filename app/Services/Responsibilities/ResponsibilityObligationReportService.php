<?php

namespace App\Services\Responsibilities;

use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryReservation;
use App\Models\ResponsibilityAssignment;
use App\Models\StockRequest;
use App\Models\StockTransfer;
use App\Models\StockTransferReservation;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Inventory\InventoryReadService;
use App\Services\Inventory\StockRequestService;
use App\Services\StockTransfers\StockTransferResponsibilityScopeService;
use Illuminate\Database\Eloquent\Builder;

/** Read-only candidates for a reviewed handoff, never an allocation repair plan. */
class ResponsibilityObligationReportService
{
    public function forOwner(User $actor, ?int $employeeId = null): array
    {
        abort_unless($actor->employee?->status === true && $actor->employee->role === EmployeeRole::Owner, 403);
        app(InventoryAuthorization::class)->authorize($actor, InventoryPermission::ManageAllocations);

        $employees = Employee::query()->with('user.employee')->when($employeeId !== null, fn (Builder $q) => $q->whereKey($employeeId))
            ->whereIn('id', ResponsibilityAssignment::query()->select('employee_id')
                ->where(fn (Builder $q) => $q->where('status', '!=', 'active')->orWhereNotNull('ended_at')))
            ->orderBy('id')->limit(201)->get();

        return [
            'read_only' => true,
            'generated_at' => now()->toIso8601String(),
            'warning' => 'Candidate obligations, not proven assignment provenance or transferable quantities. Review reservations, holds, stock condition, location and original holders through the existing authorized handoff workflow. No balances or permissions were changed.',
            'employees_truncated' => $employees->count() > 200,
            'employees' => $employees->take(200)->map(function (Employee $employee): array {
                $user = $employee->user;
                $scope = app(ResponsibilityProductScopeService::class);
                $balances = InventoryAllocationBalance::query()->with('inventory.product:id,sku')
                    ->whereHas('account', fn (Builder $q) => $q->where('employee_id', $employee->id))
                    ->where(fn (Builder $q) => $q->where('allocated_quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))
                    ->orderBy('id')->limit(201)->get();
                $reservations = InventoryReservation::query()->where('status', 'active')
                    ->where(fn (Builder $q) => $q->where(fn (Builder $creator) => $employee->user_id === null ? $creator->whereRaw('1 = 0') : $creator->where('reserved_by_user_id', $employee->user_id))
                        ->orWhereHas('allocationLines.account', fn (Builder $a) => $a->where('employee_id', $employee->id)))
                    ->orderBy('id')->limit(201)->get();
                // Legacy requests may have a stale Rejected parent with other
                // source lines still pending. Include them unless explicitly closed.
                $requests = StockRequest::query()->where('status', '!=', 'completed')
                    ->where(fn (Builder $q) => $q->where('status', '!=', 'rejected')->orWhereHas('sourceLines', fn (Builder $s) => $s->where('status', 'pending')->whereColumn('proposed_quantity', '>', 'transferred_quantity')))
                    ->whereNotIn('id', ActivityLog::query()->select('subject_id')->where('subject_type', (new StockRequest)->getMorphClass())->where('event', 'stock_request.outstanding_closed'))
                    ->where(fn (Builder $q) => $q->where('requested_by_employee_id', $employee->id)
                        ->orWhereHas('sourceLines.account', fn (Builder $a) => $a->where('employee_id', $employee->id)))
                    ->orderBy('id')->limit(201)->get();
                $transfers = StockTransfer::query()->whereIn('status', ['draft', 'dispatched'])
                    ->where(fn (Builder $q) => $q->where('handled_by_employee_id', $employee->id)
                        ->when($employee->user_id !== null, fn (Builder $creator) => $creator->orWhere('created_by_user_id', $employee->user_id))
                        ->orWhereHas('reservations.reservation.allocationLines.account', fn (Builder $a) => $a->where('employee_id', $employee->id)))
                    ->orderBy('id')->limit(201)->get();
                $validUser = $user instanceof User && $user->employee?->status === true;

                return [
                    'employee_id' => $employee->id,
                    'ended_assignment_ids' => $employee->responsibilityAssignments()->where(fn (Builder $q) => $q->where('status', '!=', 'active')->orWhereNotNull('ended_at'))->pluck('id')->all(),
                    'rows_truncated' => max($balances->count(), $reservations->count(), $requests->count(), $transfers->count()) > 200,
                    'allocations' => $balances->take(200)->map(fn ($b) => [
                        'balance_id' => $b->id, 'account_id' => $b->account_id, 'inventory_id' => $b->product_inventory_id,
                        'sku' => $b->inventory?->product?->sku, 'warehouse_id' => $b->inventory?->warehouse_id,
                        'allocated' => $b->allocated_quantity, 'reserved' => $b->reserved_quantity, 'available' => $b->availableQuantity(),
                        'current_responsibility' => $validUser && $scope->canAccessInventory($user, $b->product_inventory_id),
                    ])->all(),
                    'reservations' => $reservations->take(200)->map(fn ($r) => [
                        'id' => $r->id, 'inventory_id' => $r->product_inventory_id, 'quantity' => $r->quantity,
                        'kind' => $r->reservation_kind?->value,
                        'context' => StockTransferReservation::query()->where('inventory_reservation_id', $r->id)->exists() ? 'transfer_hold'
                            : (($r->order_item_id !== null || $r->order_item_upgrade_selection_id !== null) ? 'order' : 'manual_or_unclassified'),
                        'currently_readable' => $validUser && app(InventoryAuthorization::class)->allows($user, InventoryPermission::View)
                            && app(InventoryReadService::class)->reservations($user)->whereKey($r->id)->exists(),
                    ])->all(),
                    'requests' => $requests->take(200)->map(fn ($r) => [
                        'id' => $r->id, 'status' => $r->status->value,
                        'requester_still_eligible' => app(StockRequestService::class)->requesterStillEligibleForExecution($r),
                        'pending_approval_line_ids' => $r->sourceLines()->whereColumn('proposed_quantity', '>', 'transferred_quantity')->where('status', 'pending')->pluck('id')->all(),
                    ])->all(),
                    'transfers' => $transfers->take(200)->map(fn ($t) => [
                        'id' => $t->id, 'status' => $t->status->value,
                        'current_responsibility' => $validUser && app(StockTransferResponsibilityScopeService::class)->canAccessTransfer($user, $t),
                        'active_hold_ids' => $t->reservations()->where('status', 'active')->whereNull('released_at')->whereNull('fulfilled_at')->pluck('id')->all(),
                    ])->all(),
                ];
            })->all(),
        ];
    }
}
