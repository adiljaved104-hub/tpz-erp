<?php

namespace App\Services\Authorization;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\OrderPermission;
use App\Models\Order;
use App\Models\User;
use App\Services\Invoices\MarketplaceOrderInvoiceService;
use Illuminate\Auth\Access\AuthorizationException;

class MarketplaceInvoiceAuthorization
{
    public function canReadOrder(User $actor, Order $order): bool
    {
        $auth = app(OrderAuthorization::class);

        return $auth->allows($actor, OrderPermission::View, $order)
            && $auth->allows($actor, OrderPermission::ViewSellingPrice, $order);
    }

    public function allows(User $actor, Order $order, bool $download = false): bool
    {
        if (! $order->isPlatformSale()) {
            return false;
        }
        if ($download && ! app(MarketplaceOrderInvoiceService::class)->eligible($order) && ! $order->marketplaceInvoice()->exists()) {
            return false;
        }
        $auth = app(OrderAuthorization::class);

        return $this->canReadOrder($actor, $order)
            && $auth->allows($actor, $download ? OrderPermission::DownloadMarketplaceInvoice : OrderPermission::GenerateMarketplaceInvoice, $order);
    }

    public function authorize(User $actor, Order $order, bool $download = false): void
    {
        // Do not reuse a grant cached before waiting for an issuance lock.
        $actor->load('employee');
        if ($actor->employee) {
            app(EmployeePermissionOverrideResolver::class)->forgetEmployee($actor->employee->id);
        }
        throw_unless($this->allows($actor, $order, $download), AuthorizationException::class);
    }
}
