<?php

namespace App\Services\Reports;

use App\Models\CustomerReturn;
use App\Models\Order;
use App\Models\SafetClaim;
use App\Models\User;
use App\Services\Authorization\ReportAuthorization;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Composes existing responsibility predicates; never matches dimensions independently. */
class ReportResponsibilityScope
{
    public function __construct(
        private readonly ReportAuthorization $authorization,
        private readonly OrderResponsibilityScopeService $orders,
        private readonly ResponsibilityProductScopeService $products,
    ) {}

    public function normalize(User $user, string $key, array $filters): array
    {
        if (ReportAuthorization::family($key) === null) {
            return $filters;
        }
        $scopes = $this->authorization->scopes($user, $key);
        $scope = $filters['responsibility_scope'] ?? (isset($scopes['all']) ? 'all' : 'own');
        abort_unless(is_string($scope) && isset($scopes[$scope]), 403);
        $filters['responsibility_scope'] = $scope;

        return $filters;
    }

    public function members(User $user, array $filters): Collection
    {
        if (($filters['responsibility_scope'] ?? 'own') !== 'team') {
            return collect([$user]);
        }

        // Forced responsibility predicates below prevent any team member's
        // Owner/Admin role from importing their company-wide operational bypass.
        return User::with('employee')->whereHas('employee', fn (Builder $query) => $query
            ->where('status', true)->where('team_id', $user->employee->team_id))->get();
    }

    public function physical(array $filters): bool
    {
        return ($filters['responsibility_scope'] ?? null) === 'all';
    }

    public function orders(User $user, array $filters): Builder
    {
        return $this->documents(Order::query(), $user, $filters, fn (User $member): Builder => $this->orders->applyOrders(Order::query(), $member, forceResponsibility: true))
            ->when($filters['platform_id'] ?? null, fn (Builder $q, $id) => $q->where('orders.marketplace_platform_id', $id))
            ->when($filters['warehouse_id'] ?? null, fn (Builder $q, $id) => $q->where('orders.warehouse_id', $id))
            ->when($filters['status'] ?? null, fn (Builder $q, $value) => $q->where('orders.status', $value))
            ->when($filters['channel'] ?? null, fn (Builder $q, $value) => $q->where('orders.web_sales_channel', $value))
            ->when($filters['employee_id'] ?? null, fn (Builder $q, $id) => $q->where('orders.handled_by_employee_id', $id))
            ->when($filters['team_id'] ?? null, fn (Builder $q, $id) => $q->whereHas('handledBy', fn (Builder $employee) => $employee->where('team_id', $id)))
            ->when($filters['product_id'] ?? null, fn (Builder $q, $id) => $q->whereHas('items', fn (Builder $item) => $item->where('product_id', $id)));
    }

    public function returns(User $user, array $filters): Builder
    {
        return $this->documents(CustomerReturn::query(), $user, $filters, fn (User $member): Builder => $this->orders->applyCustomerReturnReports(CustomerReturn::query(), $member->employee->id));
    }

    public function claims(User $user, array $filters): Builder
    {
        return $this->documents(SafetClaim::query(), $user, $filters, fn (User $member): Builder => $this->orders->applySafetClaims(SafetClaim::query(), $member, forceResponsibility: true));
    }

    private function documents(Builder $query, User $user, array $filters, callable $scope): Builder
    {
        if ($this->physical($filters)) {
            return $query;
        }
        $table = $query->getModel()->getTable();

        return $query->where(function (Builder $allowed) use ($table, $user, $filters, $scope): void {
            $allowed->whereRaw('1 = 0');
            foreach ($this->members($user, $filters) as $member) {
                // Complete-document coverage is required from an individual scope.
                $allowed->orWhereIn($table.'.id', $scope($member)->select($table.'.id'));
            }
        });
    }

    public function inventories(User $user, array $filters): QueryBuilder
    {
        $query = DB::table('product_inventories');
        if ($this->physical($filters)) {
            return $query;
        }

        return $this->products->applyInventoriesForEmployees($query, 'product_inventories', $this->members($user, $filters)->pluck('employee.id')->all());
    }

    public function products(User $user, array $filters): QueryBuilder
    {
        $query = DB::table('products');
        if ($this->physical($filters)) {
            return $query;
        }

        return $query->where(function (QueryBuilder $allowed) use ($user, $filters): void {
            $allowed->whereRaw('1 = 0');
            foreach ($this->members($user, $filters) as $member) {
                $allowed->orWhereIn('products.id', $this->products->apply(DB::table('products'), 'products.id', $member, forceResponsibility: true)->select('products.id'));
            }
        });
    }
}
