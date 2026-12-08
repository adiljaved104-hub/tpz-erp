<?php

namespace App\Filament\Pages;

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
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\InventoryReservations\InventoryReservationResource;
use App\Filament\Resources\StockMovements\StockMovementResource;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

class FinanceWorkspace extends BaseOperationalWorkspace
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|\UnitEnum|null $navigationGroup = 'Finance';

    protected static ?string $navigationLabel = 'Finance and Accounting';

    protected static ?string $slug = 'finance-workspace';

    protected static function authorizedModuleTabs(): Collection
    {
        $groups = collect(static::workspaceDefinition()['sections'])->flatMap(fn (array $section) => collect($section['links'])->map(fn (array $link) => ['label' => $link['label'], 'group' => $section['title']]));

        return parent::authorizedModuleTabs()->map(fn (array $tab) => $tab + [
            'group' => $groups->firstWhere('label', $tab['label'])['group'] ?? 'Reports',
        ]);
    }

    protected function overviewMetrics(): Collection
    {
        if ($this->activeModule !== 'overview' || ! AccountingHome::canAccess()) {
            return parent::overviewMetrics();
        }

        // AccountingHome has no verified balance integration. Never infer a
        // balance from operational invoices, expenses, or illustrative mockups.
        return collect([
            ['label' => 'Total Assets', 'icon' => 'heroicon-o-circle-stack'],
            ['label' => 'Total Liabilities', 'icon' => 'heroicon-o-rectangle-stack'],
            ['label' => 'Total Equity', 'icon' => 'heroicon-o-building-library'],
            ['label' => 'Net Profit', 'icon' => 'heroicon-o-arrows-right-left'],
        ])->map(fn (array $item): array => $item + [
            'value' => null,
            'note' => 'Verified balance integration unavailable',
            'url' => static::moduleUrlFor(AccountingHome::getUrl()),
        ]);
    }

    protected static function metricResources(): array
    {
        return [
            ['label' => 'Business Expenses', 'class' => ExpenseResource::class, 'icon' => 'heroicon-o-banknotes'],
        ];
    }

    protected static function workspaceDefinition(): array
    {
        return [
            'title' => 'Finance & Accounting Workspace',
            'eyebrow' => 'Financial operations',
            'description' => 'Accounting, journals, expenses and financial reports within existing financial Access Control.',
            'icon' => 'heroicon-o-squares-2x2',
            'sections' => [
                ['title' => 'Accounting', 'description' => 'Existing authorized workflows', 'links' => [
                    ['label' => 'Accounting Home', 'class' => AccountingHome::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'Chart of Accounts', 'class' => AccountingChartOfAccounts::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'General Journal', 'class' => AccountingJournals::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'General Ledger', 'class' => AccountingGeneralLedger::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'Trial Balance', 'class' => AccountingTrialBalance::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'Accounting Periods', 'class' => AccountingPeriods::class, 'icon' => 'heroicon-o-rectangle-stack'],
                ]],
                ['title' => 'Payables', 'description' => 'Existing authorized workflows', 'links' => [
                    ['label' => 'Supplier Payables', 'class' => SupplierPayables::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'Supplier Invoice Register', 'class' => SupplierInvoiceRegister::class, 'icon' => 'heroicon-o-rectangle-stack'],
                ]],
                ['title' => 'Expenses', 'description' => 'Existing authorized workflows', 'links' => [
                    ['label' => 'Business Expenses', 'class' => ExpenseResource::class, 'icon' => 'heroicon-o-rectangle-stack'],
                ]],
                ['title' => 'Pakistan Office Finance', 'description' => 'Existing authorized workflows', 'links' => [
                    ['label' => 'Overview', 'class' => PakistanOfficeFinanceDashboard::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'Cashbook', 'class' => PakistanOfficeCashbook::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'Office Expenses', 'class' => PakistanOfficeExpenses::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'Funding Received', 'class' => PakistanOfficeFunding::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'Employee Loans', 'class' => PakistanOfficeLoans::class, 'icon' => 'heroicon-o-rectangle-stack'],
                    ['label' => 'Office Accounts', 'class' => PakistanOfficeAccounts::class, 'icon' => 'heroicon-o-rectangle-stack'],
                ]],
                ['title' => 'Purchase Reports', 'description' => 'Existing authorized workflows', 'links' => [
                    ['label' => 'Expected Deliveries', 'class' => ExpectedDeliveriesReport::class, 'icon' => 'heroicon-o-document-chart-bar'],
                    ['label' => 'Open Purchases', 'class' => OpenPurchasesReport::class, 'icon' => 'heroicon-o-document-chart-bar'],
                    ['label' => 'Outstanding by Product', 'class' => OutstandingQuantitiesReport::class, 'icon' => 'heroicon-o-document-chart-bar'],
                    ['label' => 'Partially Received', 'class' => PartiallyReceivedPurchasesReport::class, 'icon' => 'heroicon-o-document-chart-bar'],
                    ['label' => 'Receiving History', 'class' => ReceivingHistoryReport::class, 'icon' => 'heroicon-o-document-chart-bar'],
                    ['label' => 'Damaged / Rejected Receipts', 'class' => DamagedOnReceiptReport::class, 'icon' => 'heroicon-o-document-chart-bar'],
                    ['label' => 'Product Purchase Cost History', 'class' => ProductPurchaseCostHistoryReport::class, 'icon' => 'heroicon-o-document-chart-bar'],
                ]],
                ['title' => 'Reports', 'description' => 'Existing authorized workflows', 'links' => [
                    ['label' => 'Financial Reports', 'class' => Reports::class, 'icon' => 'heroicon-o-document-chart-bar'],
                    ['label' => 'Stock Movements', 'class' => StockMovementResource::class, 'icon' => 'heroicon-o-document-chart-bar'],
                    ['label' => 'Reservations', 'class' => InventoryReservationResource::class, 'icon' => 'heroicon-o-document-chart-bar'],
                ]],
                ['title' => 'Data Import', 'description' => 'Existing authorized workflows', 'links' => [
                    ['label' => 'QuickBooks Import Center', 'class' => AccountingImportCenter::class, 'icon' => 'heroicon-o-rectangle-stack'],
                ]],
            ],
        ];
    }
}
