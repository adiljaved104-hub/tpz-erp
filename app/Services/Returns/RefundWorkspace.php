<?php

namespace App\Services\Returns;

use App\Enums\CustomerReturnPermission;
use App\Enums\MarketplaceReturnHandlingMode;
use App\Models\User;
use App\Services\Authorization\CustomerReturnAuthorization;
use Illuminate\Support\Facades\DB;

final class RefundWorkspace
{
    public function read(User $actor, string $search, string $filter, int $age, int $page): array
    {
        $auth = app(CustomerReturnAuthorization::class);
        $auth->authorize($actor, CustomerReturnPermission::View);
        $auth->authorize($actor, CustomerReturnPermission::ViewRefundAmount);
        $scope = app(CustomerReturnReadService::class)->query($actor)->select('customer_returns.id');
        $cancelled = DB::table('marketplace_return_removal_quantity_events')->where('event_type', 'cancel')->groupBy('marketplace_return_removal_item_id')->selectRaw('marketplace_return_removal_item_id, sum(quantity) as cancelled');
        $payments = DB::table('return_refund_entries')->whereIn('kind', ['payment', 'external'])->whereNotIn('id', DB::table('return_refund_entries')->select('reverses')->whereNotNull('reverses'))->groupBy('customer_return_id')->selectRaw('customer_return_id, min(effective_date) as first_paid');
        $removals = DB::table('marketplace_return_removal_items as mi')->leftJoinSub($cancelled, 'cx', 'cx.marketplace_return_removal_item_id', '=', 'mi.id')->join('marketplace_return_removals as m', 'm.id', '=', 'mi.marketplace_return_removal_id')->join('customer_return_items as i', 'i.id', '=', 'mi.customer_return_item_id')->whereIn('m.status', ['requested', 'dispatched', 'received'])->groupBy('i.customer_return_id')->selectRaw('i.customer_return_id, sum(mi.quantity-mi.received_quantity-coalesce(cx.cancelled,0)) as due, sum(mi.received_quantity) as arrived, sum(mi.dispatched_quantity-mi.received_quantity) as transit, min(case when mi.quantity>mi.received_quantity+coalesce(cx.cancelled,0) then m.requested_at end) as requested');
        $dispositions = DB::table('customer_return_marketplace_dispositions as d')->join('customer_return_items as i', 'i.id', '=', 'd.customer_return_item_id')->groupBy('i.customer_return_id')->selectRaw("i.customer_return_id, sum(case when d.result='non_sellable' then d.quantity else 0 end) as bad, max(d.disposed_at) as disposition, min(case when d.result='non_sellable' then d.disposed_at end) as first_bad");
        $reports = DB::table('return_refund_entries as e')->where('e.kind', 'report')->whereNotIn('e.id', DB::table('return_refund_entries')->select('resolves')->whereNotNull('resolves'))->select('e.customer_return_id')->distinct();
        $base = DB::table('customer_returns as r')->whereIn('r.id', $scope)->join('orders as o', 'o.id', '=', 'r.order_id')->leftJoin('employees as emp', 'emp.id', '=', 'o.handled_by_employee_id')->leftJoin('marketplace_platforms as p', 'p.id', '=', 'r.marketplace_platform_id')->leftJoin('warehouses as w', 'w.id', '=', 'r.fulfillment_warehouse_id')->leftJoin('customer_return_refunds as f', 'f.customer_return_id', '=', 'r.id')->leftJoin('return_refund_assessments as a', 'a.customer_return_id', '=', 'r.id')
            ->leftJoinSub($payments, 'pay', 'pay.customer_return_id', '=', 'r.id')
            ->leftJoinSub($removals, 'rm', 'rm.customer_return_id', '=', 'r.id')->leftJoinSub($dispositions, 'ds', 'ds.customer_return_id', '=', 'r.id')->leftJoinSub($reports, 'rp', 'rp.customer_return_id', '=', 'r.id')
            ->select('r.id', 'r.reference', 'r.status', 'r.reported_at', 'r.received_at', 'o.reference as sale', 'o.customer_name', 'p.name as platform', 'emp.name as employee', 'w.name as source', 'f.refund_date', 'f.external_refund_reference', 'ds.disposition', 'ds.first_bad', 'rm.requested', 'rm.transit', 'a.ceiling')
            ->selectRaw('coalesce(pay.first_paid,f.refund_date) as aging_date,case when a.id is null or f.warranty_repair_id is not null then 1 else 0 end as historical,case when rp.customer_return_id is null then 0 else 1 end as review,coalesce(f.refund_amount,0) as paid,case when r.cancelled_at is null and a.ceiling>coalesce(f.refund_amount,0) then a.ceiling-coalesce(f.refund_amount,0) else 0 end as balance,
case when r.cancelled_at is not null or f.warranty_repair_id is not null then 0
when rm.due>0 then 1
when p.return_handling_mode=? and ds.bad>coalesce(rm.arrived,0) then 1
when ds.disposition is null and r.receiving_warehouse_id is not null and r.received_at is null then 1 else 0 end as owed', [MarketplaceReturnHandlingMode::AutoReturnNonSellableToCompany->value])
            ->when(trim($search) !== '', fn ($q) => $q->where(function ($q) use ($search) {
                foreach (['r.reference', 'o.reference', 'o.customer_name', 'p.name', 'emp.name', 'f.external_refund_reference'] as $column) {
                    $q->orWhere($column, 'like', '%'.trim($search).'%');
                }
            }));
        $query = DB::query()->fromSub($base, 'ledger');
        $conditions = ['Pending' => 'balance>0 and paid=0', 'Refunded' => 'paid>0 and balance=0', 'Partial' => 'paid>0 and balance>0', 'Awaiting receipt' => 'paid>0 and owed=1', 'Received with balance' => 'received_at is not null and balance>0', 'Review' => 'review=1 or (historical=0 and ceiling is null)', 'Outstanding' => 'balance>0'];
        if ($age > 0) {
            $cutoff = today()->subDays(min($age, 3650))->toDateString();
            $query->whereRaw($conditions['Awaiting receipt'])->where('aging_date', '<=', $cutoff)->whereRaw('date(coalesce(requested,first_bad,reported_at)) <= ?', [$cutoff]);
        }
        $totals = (clone $query)->selectRaw('coalesce(sum(balance),0) as outstanding');
        foreach (array_values($conditions) as $i => $where) {
            $totals->selectRaw("count(case when $where then 1 end) as n$i");
        }
        $stats = $totals->first();
        $rows = $query->when(isset($conditions[$filter]), fn ($q) => $q->whereRaw($conditions[$filter]))->orderByDesc('id')->simplePaginate(20, ['*'], 'refundPage', max(1, min(1000000, $page)));
        $history = DB::table('return_refund_entries as e')->join('users as u', 'u.id', '=', 'e.actor_id')->whereIn('customer_return_id', $rows->pluck('id'))->orderByDesc('e.id')->get(['e.*', 'u.name'])->groupBy('customer_return_id');

        return ['rows' => $rows, 'stats' => $stats, 'labels' => array_keys($conditions), 'history' => $history, 'canPost' => $auth->allows($actor, CustomerReturnPermission::RecordRefund)];
    }
}
