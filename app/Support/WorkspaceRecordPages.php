<?php

namespace App\Support;

use App\Livewire\Workspaces\Records;

/** Explicit page allowlist; component classes are never accepted from browser input. */
final class WorkspaceRecordPages
{
    private const PAGES = [
        Records\EmbeddedCreateCustomerReturn::class => ['customer-returns', 'create'],
        Records\EmbeddedCreateStockRequest::class => ['stock-requests', 'create'],
        Records\EmbeddedCreateOrder::class => ['orders', 'create'],
        Records\EmbeddedViewOrder::class => ['orders', 'process'],
        Records\EmbeddedViewWebSalesOrder::class => ['web-sales-orders', 'process'],
        Records\EmbeddedCreateComponent::class => ['components', 'create'],
        Records\EmbeddedEditComponent::class => ['components', 'edit'],
        Records\EmbeddedCreateExpense::class => ['expenses', 'create'],
        Records\EmbeddedEditExpense::class => ['expenses', 'edit'],
        Records\EmbeddedCreateComplaint::class => ['complaints', 'create'],
        Records\EmbeddedViewComplaint::class => ['complaints', 'process'],
        Records\EmbeddedViewStockRequest::class => ['stock-requests', 'process'],
        Records\EmbeddedCreateStockTransfer::class => ['stock-transfers', 'create'],
        Records\EmbeddedViewStockTransfer::class => ['stock-transfers', 'process'],
        Records\EmbeddedCreatePurchase::class => ['purchases', 'create'],
        Records\EmbeddedEditPurchase::class => ['purchases', 'edit'],
        Records\EmbeddedViewPurchase::class => ['purchases', 'process'],
        Records\EmbeddedReceivePurchase::class => ['purchases', 'receive'],
        Records\EmbeddedEditProduct::class => ['products', 'edit'],
        Records\EmbeddedCreateProduct::class => ['products', 'create'],
        Records\EmbeddedViewProduct::class => ['products', 'process'],
        Records\EmbeddedCreateQcInspection::class => ['qc-inspections', 'create'],
        Records\EmbeddedEditQcInspection::class => ['qc-inspections', 'edit'],
        Records\EmbeddedViewQcInspection::class => ['qc-inspections', 'process'],
        Records\EmbeddedViewCustomerReturn::class => ['customer-returns', 'process'],
        Records\EmbeddedCreateMarketplaceReturnRemoval::class => ['marketplace-removals', 'create'],
        Records\EmbeddedViewMarketplaceReturnRemoval::class => ['marketplace-removals', 'process'],
        Records\EmbeddedViewSafetClaim::class => ['safet-claims', 'process'],
        Records\EmbeddedCreateWarrantyRepair::class => ['warranty-repairs', 'create'],
        Records\EmbeddedEditWarrantyRepair::class => ['warranty-repairs', 'edit'],
        Records\EmbeddedViewWarrantyRepair::class => ['warranty-repairs', 'process'],
        Records\EmbeddedEditInternalRepair::class => ['internal-repairs', 'edit'],
        Records\EmbeddedViewInternalRepair::class => ['internal-repairs', 'process'],
        Records\EmbeddedCreateEmployee::class => ['employees', 'create'],
        Records\EmbeddedEditEmployee::class => ['employees', 'edit'],
        Records\EmbeddedCreateTeam::class => ['teams', 'create'],
        Records\EmbeddedEditTeam::class => ['teams', 'edit'],
        Records\EmbeddedEditQuotation::class => ['quotations', 'edit'],
        Records\EmbeddedViewQuotation::class => ['quotations', 'process'],
        Records\EmbeddedViewSalesReservation::class => ['sales-reservations', 'process'],
        Records\EmbeddedViewInventoryReservation::class => ['inventory-reservations', 'process'],
        Records\EmbeddedViewTaxInvoice::class => ['tax-invoices', 'process'],
    ];

    public static function contextFor(string $component): ?array
    {
        return self::PAGES[$component] ?? null;
    }

    public static function componentFor(string $module, string $operation): ?string
    {
        foreach (self::PAGES as $component => [$registeredModule, $registeredOperation]) {
            if ($module === $registeredModule && $operation === $registeredOperation) {
                return $component;
            }
        }

        return null;
    }
}
