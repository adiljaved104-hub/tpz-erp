<?php

namespace App\Support;

use App\Filament\Actions\CustomerReturnOperationalActions;
use App\Filament\Actions\SupplierOperationalActions;
use App\Filament\Pages\PurchasingWorkspace;
use App\Filament\Pages\ReturnsQcWorkspace;
use App\Filament\Resources\CustomerReturns\CustomerReturnResource;
use App\Filament\Resources\PurchaseReceipts\PurchaseReceiptResource;
use App\Filament\Resources\QcInspections\QcInspectionResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use Filament\Actions\Action;

/** Presentation adapter registry only. Existing Resources/policies/services authorize every operation. */
final class WorkspaceModules
{
    private const MODULES = [
        'customer-returns' => [CustomerReturnResource::class, ReturnsQcWorkspace::class],
        'qc-inspections' => [QcInspectionResource::class, ReturnsQcWorkspace::class],
        'purchase-receipts' => [PurchaseReceiptResource::class, PurchasingWorkspace::class],
        'suppliers' => [SupplierResource::class, PurchasingWorkspace::class],
    ];

    public static function resourceFor(string $module): ?string
    {
        return self::MODULES[$module][0] ?? null;
    }

    public static function workspaceFor(string $module): ?string
    {
        return self::MODULES[$module][1] ?? null;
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
