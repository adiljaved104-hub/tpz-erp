<?php

namespace App\Services\Navigation;

use App\Filament\Pages\FinanceWorkspace;
use App\Filament\Pages\Inventory\StockAdjustments;
use App\Filament\Pages\InventoryWorkspace;
use App\Filament\Pages\PurchasingWorkspace;
use App\Filament\Pages\ReturnsQcWorkspace;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ProductInventories\ProductInventoryResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Quotations\QuotationResource;
use App\Filament\Resources\StockRequests\StockRequestResource;
use App\Filament\Resources\StockTransfers\StockTransferResource;
use App\Filament\Resources\WebSalesOrders\WebSalesOrderResource;

/** Resolve only known, authorized ERP routes, retaining the original query filters. */
final class WorkspaceDestination
{
    public function forUrl(string $url, ?int $created = null): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if ($host && $host !== request()->getHost()) {
            return $url;
        }
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        // Request-local cache only: never carry an employee's authorization to
        // another HTTP request or long-running worker request.
        $cacheKey = 'b77.workspace.destinations.'.auth()->id();
        $destinations = request()->attributes->get($cacheKey);
        if (! is_array($destinations)) {
            $destinations = $this->destinations();
            request()->attributes->set($cacheKey, $destinations);
        }
        if (! isset($destinations[$path])) {
            return $url;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $filters);
        $destination = $destinations[$path];
        parse_str((string) parse_url($destination, PHP_URL_QUERY), $selection);
        $parameters = array_merge($filters, $selection, $created ? ['created' => $created] : []);

        return strtok($destination, '?').'?'.http_build_query($parameters);
    }

    private function destinations(): array
    {
        $destinations = [];
        foreach ([PurchasingWorkspace::class, ReturnsQcWorkspace::class, FinanceWorkspace::class] as $workspace) {
            if ($workspace::canAccess()) {
                $destinations = array_merge($destinations, $workspace::destinationLinks());
            }
        }
        foreach ([SalesWorkspace::class, InventoryWorkspace::class] as $workspace) {
            if ($workspace::canAccess()) {
                $destinations = array_merge($destinations, $workspace::extraDestinationLinks());
            }
        }
        foreach ([
            [OrderResource::class, SalesWorkspace::class, 'orders'],
            [WebSalesOrderResource::class, SalesWorkspace::class, 'webSales'],
            [QuotationResource::class, SalesWorkspace::class, 'quotations'],
            [StockRequestResource::class, InventoryWorkspace::class, 'requests'],
            [StockTransferResource::class, InventoryWorkspace::class, 'transfers'],
            [ProductResource::class, InventoryWorkspace::class, 'products'],
            [ProductInventoryResource::class, InventoryWorkspace::class, 'locations'],
        ] as [$resource, $workspace, $tab]) {
            if ($resource::canViewAny() && $workspace::canAccess()) {
                $destinations[rtrim((string) parse_url($resource::getUrl(), PHP_URL_PATH), '/')] = $workspace::getUrl(['tab' => $tab]);
            }
        }
        if (InventoryWorkspace::canAccess() && StockAdjustments::canAccess()) {
            $destinations[(string) parse_url(StockAdjustments::getUrl(), PHP_URL_PATH)] = InventoryWorkspace::getUrl(['tab' => 'adjustments']);
        }

        return $destinations;
    }
}
