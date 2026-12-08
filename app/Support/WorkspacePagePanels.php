<?php

namespace App\Support;

use App\Filament\Pages;
use App\Filament\Pages\Finance\AccountingChartOfAccounts;
use App\Filament\Pages\Finance\AccountingGeneralLedger;
use App\Filament\Pages\Finance\AccountingHome;
use App\Filament\Pages\Finance\AccountingImportCenter;
use App\Filament\Pages\Finance\AccountingJournals;
use App\Filament\Pages\Finance\AccountingPeriods;
use App\Filament\Pages\Finance\AccountingTrialBalance;
use App\Filament\Pages\Finance\PakistanOfficeAccounts;
use App\Filament\Pages\Finance\PakistanOfficeCashbook;
use App\Filament\Pages\Finance\PakistanOfficeExpenses;
use App\Filament\Pages\Finance\PakistanOfficeFinanceDashboard;
use App\Filament\Pages\Finance\PakistanOfficeFunding;
use App\Filament\Pages\Finance\PakistanOfficeLoans;
use App\Filament\Pages\Finance\SupplierPayables;
use App\Filament\Pages\Purchasing\DamagedOnReceiptReport;
use App\Filament\Pages\Purchasing\ExpectedDeliveriesReport;
use App\Filament\Pages\Purchasing\OpenPurchasesReport;
use App\Filament\Pages\Purchasing\OutstandingQuantitiesReport;
use App\Filament\Pages\Purchasing\PartiallyReceivedPurchasesReport;
use App\Filament\Pages\Purchasing\ProductPurchaseCostHistoryReport;
use App\Filament\Pages\Purchasing\ReceivingHistoryReport;
use App\Filament\Pages\Purchasing\SupplierInvoiceRegister;
use App\Filament\Pages\Reports;
use App\Livewire\Workspaces;
use App\Livewire\Workspaces\EmbeddedAccountingChartOfAccounts;
use App\Livewire\Workspaces\EmbeddedAccountingGeneralLedger;
use App\Livewire\Workspaces\EmbeddedAccountingHome;
use App\Livewire\Workspaces\EmbeddedAccountingImportCenter;
use App\Livewire\Workspaces\EmbeddedAccountingJournals;
use App\Livewire\Workspaces\EmbeddedAccountingPeriods;
use App\Livewire\Workspaces\EmbeddedAccountingTrialBalance;
use App\Livewire\Workspaces\EmbeddedDamagedOnReceiptReport;
use App\Livewire\Workspaces\EmbeddedExpectedDeliveriesReport;
use App\Livewire\Workspaces\EmbeddedOpenPurchasesReport;
use App\Livewire\Workspaces\EmbeddedOutstandingQuantitiesReport;
use App\Livewire\Workspaces\EmbeddedPakistanOfficeAccounts;
use App\Livewire\Workspaces\EmbeddedPakistanOfficeCashbook;
use App\Livewire\Workspaces\EmbeddedPakistanOfficeExpenses;
use App\Livewire\Workspaces\EmbeddedPakistanOfficeFinanceDashboard;
use App\Livewire\Workspaces\EmbeddedPakistanOfficeFunding;
use App\Livewire\Workspaces\EmbeddedPakistanOfficeLoans;
use App\Livewire\Workspaces\EmbeddedPartiallyReceivedPurchasesReport;
use App\Livewire\Workspaces\EmbeddedProductPurchaseCostHistoryReport;
use App\Livewire\Workspaces\EmbeddedReceivingHistoryReport;
use App\Livewire\Workspaces\EmbeddedReports;
use App\Livewire\Workspaces\EmbeddedSupplierInvoiceRegister;
use App\Livewire\Workspaces\EmbeddedSupplierPayables;

final class WorkspacePagePanels
{
    private const PAGES = [
        AccountingHome::class => [EmbeddedAccountingHome::class, Pages\FinanceWorkspace::class],
        AccountingChartOfAccounts::class => [EmbeddedAccountingChartOfAccounts::class, Pages\FinanceWorkspace::class],
        AccountingJournals::class => [EmbeddedAccountingJournals::class, Pages\FinanceWorkspace::class],
        AccountingGeneralLedger::class => [EmbeddedAccountingGeneralLedger::class, Pages\FinanceWorkspace::class],
        AccountingTrialBalance::class => [EmbeddedAccountingTrialBalance::class, Pages\FinanceWorkspace::class],
        AccountingPeriods::class => [EmbeddedAccountingPeriods::class, Pages\FinanceWorkspace::class],
        SupplierPayables::class => [EmbeddedSupplierPayables::class, Pages\FinanceWorkspace::class],
        SupplierInvoiceRegister::class => [EmbeddedSupplierInvoiceRegister::class, Pages\FinanceWorkspace::class],
        PakistanOfficeFinanceDashboard::class => [EmbeddedPakistanOfficeFinanceDashboard::class, Pages\FinanceWorkspace::class],
        PakistanOfficeCashbook::class => [EmbeddedPakistanOfficeCashbook::class, Pages\FinanceWorkspace::class],
        PakistanOfficeExpenses::class => [EmbeddedPakistanOfficeExpenses::class, Pages\FinanceWorkspace::class],
        PakistanOfficeFunding::class => [EmbeddedPakistanOfficeFunding::class, Pages\FinanceWorkspace::class],
        PakistanOfficeLoans::class => [EmbeddedPakistanOfficeLoans::class, Pages\FinanceWorkspace::class],
        PakistanOfficeAccounts::class => [EmbeddedPakistanOfficeAccounts::class, Pages\FinanceWorkspace::class],
        ExpectedDeliveriesReport::class => [EmbeddedExpectedDeliveriesReport::class, Pages\FinanceWorkspace::class],
        OpenPurchasesReport::class => [EmbeddedOpenPurchasesReport::class, Pages\FinanceWorkspace::class],
        OutstandingQuantitiesReport::class => [EmbeddedOutstandingQuantitiesReport::class, Pages\FinanceWorkspace::class],
        PartiallyReceivedPurchasesReport::class => [EmbeddedPartiallyReceivedPurchasesReport::class, Pages\FinanceWorkspace::class],
        ReceivingHistoryReport::class => [EmbeddedReceivingHistoryReport::class, Pages\FinanceWorkspace::class],
        DamagedOnReceiptReport::class => [EmbeddedDamagedOnReceiptReport::class, Pages\FinanceWorkspace::class],
        ProductPurchaseCostHistoryReport::class => [EmbeddedProductPurchaseCostHistoryReport::class, Pages\FinanceWorkspace::class],
        Reports::class => [EmbeddedReports::class, Pages\FinanceWorkspace::class],
        AccountingImportCenter::class => [EmbeddedAccountingImportCenter::class, Pages\FinanceWorkspace::class],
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
