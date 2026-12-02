<?php

namespace App\Services\Authorization;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Contracts\OrderPermissionResolver;
use App\Enums\OrderPermission;
use App\Enums\WebSalesPermission;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderResponsibilityScopeService;
use Illuminate\Auth\Access\AuthorizationException;

class OrderAuthorization
{
    public function __construct(
        private readonly OrderPermissionResolver $resolver,
        private readonly OrderResponsibilityScopeService $responsibilities,
    ) {}

    public function allows(User $user, OrderPermission $permission, ?Order $order = null): bool
    {
        if ($user->employee?->status !== true || ! $this->resolver->allows($user, $permission, $order)) {
            return false;
        }
        if ($permission === OrderPermission::RenewedDirectShip
            && (($order !== null && ! $order->isPlatformSale())
                || ! $this->allows($user, OrderPermission::View, $order)
                || ! $this->allows($user, OrderPermission::Fulfill, $order))) {
            return false;
        }

        return $order === null || $this->responsibilities->canAccessOrder($user, $order);
    }

    public function authorize(User $user, OrderPermission $permission, ?Order $order = null): void
    {
        if (! $this->allows($user, $permission, $order)) {
            throw new AuthorizationException;
        }
        if ($order !== null && in_array($permission, [OrderPermission::UpdateDraft, OrderPermission::Reserve, OrderPermission::Fulfill, OrderPermission::Amend], true)) {
            $this->authorizeWebMutation($user, $order);
        }
    }

    /** Standard module grants never substitute for the Web Sales action grant. */
    public function allowsWebMutation(User $user, Order $order, WebSalesPermission $permission = WebSalesPermission::Update): bool
    {
        if ($order->web_sales_channel === null) {
            return true;
        }
        $web = app(WebSalesAuthorization::class);

        return $web->allows($user, WebSalesPermission::View, $order) && $web->allows($user, $permission, $order);
    }

    public function authorizeWebMutation(User $user, Order $order, WebSalesPermission $permission = WebSalesPermission::Update): void
    {
        if ($order->web_sales_channel === null) {
            return;
        }
        $user->load('employee');
        if ($user->employee !== null) {
            app(EmployeePermissionOverrideResolver::class)->forgetEmployee($user->employee->id);
        }
        if (! $this->allowsWebMutation($user, $order, $permission)) {
            throw new AuthorizationException;
        }
    }

    public function allowsCreateRenewedDirectShip(User $user): bool
    {
        return collect([OrderPermission::Create, OrderPermission::View, OrderPermission::Fulfill, OrderPermission::Reserve, OrderPermission::EditSellingPrice, OrderPermission::RenewedDirectShip])
            ->every(fn (OrderPermission $permission): bool => $this->allows($user, $permission));
    }

    /** Select one channel capability; neither grant is a substitute for the other. */
    public function authorizeRenewedDirectShip(User $user, Order $order): void
    {
        // This capability is checked again under the Order lock. Do not reuse
        // a grant or employee status cached before waiting for that lock.
        $user->load('employee');
        if ($user->employee !== null) {
            app(EmployeePermissionOverrideResolver::class)->forgetEmployee($user->employee->id);
        }
        if ($order->web_sales_channel !== null) {
            app(WebSalesAuthorization::class)->authorize($user, WebSalesPermission::RenewedDirectShip, $order);
        } else {
            $this->authorize($user, OrderPermission::RenewedDirectShip, $order);
        }
    }
}
