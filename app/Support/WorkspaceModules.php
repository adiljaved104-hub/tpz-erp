<?php

namespace App\Support;

use App\Enums\InventoryPermission;
use App\Enums\OrderPermission;
use App\Filament\Actions\CustomerReturnOperationalActions;
use App\Filament\Actions\SupplierOperationalActions;
use App\Filament\Pages\FinanceWorkspace;
use App\Filament\Pages\InventoryWorkspace;
use App\Filament\Pages\PurchasingWorkspace;
use App\Filament\Pages\ReturnsQcWorkspace;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Pages\TeamHrWorkspace;
use App\Filament\Resources\Complaints\ComplaintResource;
use App\Filament\Resources\Components\ComponentResource;
use App\Filament\Resources\CustomerReturns\CustomerReturnResource;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\InternalRepairs\InternalRepairResource;
use App\Filament\Resources\InventoryReservations\InventoryReservationResource;
use App\Filament\Resources\MarketplaceReturnRemovals\MarketplaceReturnRemovalResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ProductInventories\ProductInventoryResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\PurchaseReceipts\PurchaseReceiptResource;
use App\Filament\Resources\Purchases\PurchaseResource;
use App\Filament\Resources\QcInspections\QcInspectionResource;
use App\Filament\Resources\Quotations\QuotationResource;
use App\Filament\Resources\SafetClaims\SafetClaimResource;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Resources\StockRequests\StockRequestResource;
use App\Filament\Resources\StockTransfers\StockTransferResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Filament\Resources\TaxInvoices\TaxInvoiceResource;
use App\Filament\Resources\Teams\TeamResource;
use App\Filament\Resources\WarrantyRepairs\WarrantyRepairResource;
use App\Filament\Resources\WebSalesOrders\WebSalesOrderResource;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Inventory\InventoryReadService;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Builder;

/** Presentation adapter registry only. Existing Resources/policies/services authorize every operation. */
final class WorkspaceModules
{
    private const MODULES = [
        'product-inventories' => [ProductInventoryResource::class, InventoryWorkspace::class],
        'inventory-reservations' => [InventoryReservationResource::class, FinanceWorkspace::class],
        'sales-reservations' => [InventoryReservationResource::class, SalesWorkspace::class],
        'orders' => [OrderResource::class, SalesWorkspace::class],
        'web-sales-orders' => [WebSalesOrderResource::class, SalesWorkspace::class],
        'customer-returns' => [CustomerReturnResource::class, ReturnsQcWorkspace::class],
        'qc-inspections' => [QcInspectionResource::class, ReturnsQcWorkspace::class],
        'purchase-receipts' => [PurchaseReceiptResource::class, PurchasingWorkspace::class],
        'suppliers' => [SupplierResource::class, PurchasingWorkspace::class],
        'purchases' => [PurchaseResource::class, PurchasingWorkspace::class],
        'products' => [ProductResource::class, PurchasingWorkspace::class],
        'marketplace-removals' => [MarketplaceReturnRemovalResource::class, ReturnsQcWorkspace::class],
        'safet-claims' => [SafetClaimResource::class, ReturnsQcWorkspace::class],
        'warranty-repairs' => [WarrantyRepairResource::class, ReturnsQcWorkspace::class],
        'internal-repairs' => [InternalRepairResource::class, ReturnsQcWorkspace::class],
        'employees' => [EmployeeResource::class, TeamHrWorkspace::class],
        'teams' => [TeamResource::class, TeamHrWorkspace::class],
        'quotations' => [QuotationResource::class, SalesWorkspace::class],
        'stock-requests' => [StockRequestResource::class, InventoryWorkspace::class],
        'stock-transfers' => [StockTransferResource::class, InventoryWorkspace::class],
        'complaints' => [ComplaintResource::class, ReturnsQcWorkspace::class],
        'expenses' => [ExpenseResource::class, FinanceWorkspace::class],
        'tax-invoices' => [TaxInvoiceResource::class, SalesWorkspace::class],
        'components' => [ComponentResource::class, InventoryWorkspace::class],
        'stock-movements' => [StockMovementResource::class, FinanceWorkspace::class],
    ];

    public static function resourceFor(string $module): ?string
    {
        return self::MODULES[$module][0] ?? null;
    }

    public static function workspaceFor(string $module): ?string
    {
        return self::MODULES[$module][1] ?? null;
    }

    public static function recordQuery(string $module): Builder
    {
        $resource = self::resourceFor($module);
        abort_unless($resource && $resource::canViewAny(), 403);
        if ($module === 'sales-reservations') {
            $user = auth()->user();
            abort_unless($user instanceof User, 403);
            app(OrderAuthorization::class)->authorize($user, OrderPermission::View);
            app(InventoryAuthorization::class)->authorize($user, InventoryPermission::View);

            return app(InventoryReadService::class)->salesReservations($user);
        }

        return $resource::getEloquentQuery();
    }

    public static function moduleForResource(string $resource): ?string
    {
        foreach (self::MODULES as $module => [$class]) {
            if ($class === $resource) {
                return $module;
            }
        }

        return null;
    }

    /** @return list<Action> */
    public static function recordActions(string $module): array
    {
        return match ($module) {
            'customer-returns' => CustomerReturnOperationalActions::make(fn (Action $action) => $action->getRecord()),
            'suppliers' => SupplierOperationalActions::records(),
            default => [],
        };
    }

    /** @return list<Action> */
    public static function headerActions(string $module): array
    {
        return $module === 'suppliers' ? SupplierOperationalActions::headers() : [];
    }
}
