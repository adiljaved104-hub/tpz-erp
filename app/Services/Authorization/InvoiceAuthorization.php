<?php

namespace App\Services\Authorization;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\EmployeeRole;
use App\Enums\InvoicePermission;
use App\Enums\OrderPermission;
use App\Models\Order;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Services\Orders\OrderResponsibilityScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

class InvoiceAuthorization
{
    public function __construct(private readonly EmployeePermissionOverrideResolver $overrides) {}

    public function roleDefault(User $user, InvoicePermission $permission): bool
    {
        // Price corrections are sensitive: only the Owner receives this by default.
        // All other roles, including Admin, require an explicit employee grant.
        if (in_array($permission, [InvoicePermission::EditPrices, InvoicePermission::ReviewPriceAdjustments, InvoicePermission::IssuePriceAdjustments], true)) {
            return $user->employee?->role === EmployeeRole::Owner;
        }

        return match ($user->employee?->role) {
            EmployeeRole::Owner, EmployeeRole::Admin => true,
            EmployeeRole::Staff => in_array($permission, [InvoicePermission::View, InvoicePermission::Create, InvoicePermission::DownloadPdf], true),
            EmployeeRole::Manager => in_array($permission, [InvoicePermission::View, InvoicePermission::Create, InvoicePermission::DownloadPdf], true),
            default => false,
        };
    }

    public function allows(User $user, InvoicePermission $permission, ?TaxInvoice $invoice = null): bool
    {
        if ($user->employee?->status !== true) {
            return false;
        }
        if ($invoice !== null && $this->marketplaceScoped($invoice)
            && ! app(MarketplaceInvoiceAuthorization::class)->canReadOrder($user, $invoice->sourceOrder)) {
            return false;
        }
        $default = $this->roleDefault($user, $permission);
        $allowed = $user->employee->role === EmployeeRole::Owner ? $default : ($this->overrides->decision($user, $permission->value) ?? $default);
        if (in_array($permission, [InvoicePermission::ReviewPriceAdjustments, InvoicePermission::IssuePriceAdjustments], true)) {
            return $allowed;
        }
        if (! $allowed || $invoice === null || $permission === InvoicePermission::Create || in_array($permission, [InvoicePermission::SettingsView, InvoicePermission::SettingsManage], true)) {
            return $allowed;
        }

        return $this->allows($user, InvoicePermission::ViewAll) || $invoice->created_by_user_id === $user->id;
    }

    public function scope(Builder $query, User $user): Builder
    {
        if (! $this->allows($user, InvoicePermission::View)) {
            return $query->whereRaw('1 = 0');
        }

        $query = $this->allows($user, InvoicePermission::ViewAll) ? $query : $query->where('created_by_user_id', $user->id);
        $marketplace = static fn ($orders) => $orders->standardSales()->where(fn ($q) => $q
            ->whereHas('platform', fn ($platforms) => $platforms->where('automatic_tax_invoice_enabled', true))
            ->orWhereHas('marketplaceInvoice'));
        $allowed = Order::query()->select('orders.id');
        $auth = app(OrderAuthorization::class);
        if (! $auth->allows($user, OrderPermission::View) || ! $auth->allows($user, OrderPermission::ViewSellingPrice)) {
            $allowed->whereRaw('1 = 0');
        } else {
            app(OrderResponsibilityScopeService::class)->applyOrders($allowed, $user);
        }

        return $query->where(fn ($invoices) => $invoices->whereDoesntHave('sourceOrder', $marketplace)
            ->orWhereHas('sourceOrder', fn ($orders) => $orders->whereIn('orders.id', $allowed)));
    }

    public function authorize(User $user, InvoicePermission $permission, ?TaxInvoice $invoice = null): void
    {
        throw_unless($this->allows($user, $permission, $invoice), AuthorizationException::class);
    }

    public function authorizePdf(User $user, TaxInvoice $invoice): void
    {
        $order = $invoice->sourceOrder;
        if ($this->marketplaceScoped($invoice)) {
            app(MarketplaceInvoiceAuthorization::class)->authorize($user, $order, true);

            return;
        }
        $this->authorize($user, InvoicePermission::DownloadPdf, $invoice);
    }

    private function marketplaceScoped(TaxInvoice $invoice): bool
    {
        $order = $invoice->sourceOrder;

        return $order?->isPlatformSale() && ($order->marketplaceInvoice !== null
            || $order->platform?->automatic_tax_invoice_enabled === true);
    }
}
