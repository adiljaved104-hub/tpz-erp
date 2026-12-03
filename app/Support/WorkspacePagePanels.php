<?php

namespace App\Support;

use App\Filament\Pages;
use App\Livewire\Workspaces;

final class WorkspacePagePanels
{
    private const PAGES = [
        Pages\Service\RepairManagement::class => [Workspaces\EmbeddedRepairManagement::class, Pages\ReturnsQcWorkspace::class],
        Pages\MarketplaceOperations::class => [Workspaces\EmbeddedMarketplaceOperations::class, Pages\SalesWorkspace::class],
        Pages\Hr\Attendance::class => [Workspaces\EmbeddedAttendance::class, Pages\TeamHrWorkspace::class],
        Pages\Hr\LeaveManagement::class => [Workspaces\EmbeddedLeaveManagement::class, Pages\TeamHrWorkspace::class],
        Pages\Hr\CompOff::class => [Workspaces\EmbeddedCompOff::class, Pages\TeamHrWorkspace::class],
        Pages\Hr\WorkSchedules::class => [Workspaces\EmbeddedWorkSchedules::class, Pages\TeamHrWorkspace::class],
        Pages\Inventory\DamagedItems::class => [Workspaces\EmbeddedDamagedItems::class, Pages\InventoryWorkspace::class],
        Pages\Inventory\QcPending::class => [Workspaces\EmbeddedQcPending::class, Pages\InventoryWorkspace::class],
        Pages\Inventory\RenewedQcWorkQueue::class => [Workspaces\EmbeddedRenewedQcWorkQueue::class, Pages\ReturnsQcWorkspace::class],
        Pages\Qc\RecordedRenewedStockQueue::class => [Workspaces\EmbeddedRecordedRenewedStockQueue::class, Pages\ReturnsQcWorkspace::class],
        Pages\Finance\AccountingHome::class => [Workspaces\EmbeddedAccountingHome::class, Pages\FinanceWorkspace::class],
        Pages\Finance\AccountingChartOfAccounts::class => [Workspaces\EmbeddedAccountingChartOfAccounts::class, Pages\FinanceWorkspace::class],
        Pages\Finance\AccountingJournals::class => [Workspaces\EmbeddedAccountingJournals::class, Pages\FinanceWorkspace::class],
        Pages\Finance\AccountingGeneralLedger::class => [Workspaces\EmbeddedAccountingGeneralLedger::class, Pages\FinanceWorkspace::class],
        Pages\Finance\AccountingTrialBalance::class => [Workspaces\EmbeddedAccountingTrialBalance::class, Pages\FinanceWorkspace::class],
        Pages\Finance\AccountingPeriods::class => [Workspaces\EmbeddedAccountingPeriods::class, Pages\FinanceWorkspace::class],
        Pages\Finance\SupplierPayables::class => [Workspaces\EmbeddedSupplierPayables::class, Pages\FinanceWorkspace::class],
        Pages\Finance\PakistanOfficeFinanceDashboard::class => [Workspaces\EmbeddedPakistanOfficeFinanceDashboard::class, Pages\FinanceWorkspace::class],
    ];

    /** Explicit, audited adapters only; never accept a component class from the browser. */
    public static function componentFor(string $page): ?string
    {
        return self::PAGES[$page][0] ?? null;
    }

    public static function workspaceForComponent(string $component): ?string
    {
        foreach (self::PAGES as [$registered, $workspace]) {
            if ($registered === $component) {
                return $workspace;
            }
        }

        return null;
    }

    public static function pageForUrl(string $url): ?string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        foreach (self::PAGES as $page => $_) {
            if ($page::canAccess() && trim((string) parse_url($page::getUrl(), PHP_URL_PATH), '/') === $path) {
                return $page;
            }
        }

        return null;
    }
}
