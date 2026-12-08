# B7.7 consolidated workspace review

Target: **staging only**. Branch: `feature/b77-workspaces-20261207`.
Development baseline: `5e06d43a46b9ac40dee34459e3c76818d1ceea55`.
Main verified independently at `d87e33c4061559d1cd948c11974265807efa1ea4`; Main is not modified.

## Implementation

- Dashboard existing popup adapters navigate only when the original successful save reaches its redirect hook. Confirmation, cancellation, validation and failed transactions remain in the original forms/services. Finished embedded forms reject subsequent submission. Web Sales and normal invoice saves navigate after service success; invoice Save, Download & New keeps PDF streaming and blank-form reopening. Existing domain idempotency keys and Filament loading controls remain.
- Authorized Dashboard destinations resolve to native workspace tabs. Original query filters are retained. Stock status and warehouse filters use the canonical scoped inventory Resource table inside the Inventory workspace, preserving the original stock definitions. Created records receive scoped first-row ranking and a temporary accessible highlight where supported.
- Each primary KPI now uses one bounded aggregate for current count, preceding equal range and up to 12 real points, replacing three count queries per KPI. Original authorized read scopes and count definitions remain. Date-only order history cannot supply intraday data: Today is a single observation, explicitly labeled. Actual zero is flat; no previous activity is labeled New, not an invented percentage.
- Inventory cards remain current snapshots. No reliable historical snapshots were established for inventory/valuation, so inventory curves and comparison percentages are deliberately unavailable.
- Returns overview has scoped record trends and Today/Week/Month/Custom controls. Existing Returns, removal lifecycle, Safe-T, QC, repairs and complaint tables/actions are reused, with overview QC/Complaint create popups. The mockup's approved/rejected return statuses are not fabricated: ERP statuses remain Draft, QC Pending, Completed and Cancelled.
- Finance modules are grouped into Accounting, Payables, Expenses, Pakistan Office Finance, Purchase Reports, Reports and Data Import. Explicit authorized adapters embed existing pages directly. Unknown additional authorized modules remain accessible. Embedded accounting sidebar/tab chrome is hidden only in the new Finance workspace; book selection and existing actions remain. Existing custom report tables gain local search, pagination and column controls over their already-loaded rows; source date/scope filters remain authoritative.
- Shared blue/pastel workspace styling, light/dark/responsive rules and the approved thin green active-sidebar accent. No Team/HR or Administration redesign.

## Financial and stock safeguards

No application service for stock mutation, reservation, allocation, accounting posting, invoice documents, marketplace lifecycle or financial calculations was changed. No schema, dependency, production data, attendance or biometric changes. Accounting posting remains disabled by its existing controls; locks, immutable journals and idempotency are covered by existing focused tests.

Accounting Home explicitly lacks verified balance integrations. Finance summary balances are labeled Unavailable; operational record counts are not represented as money. AED books and PKR office finance stay in their original separately authorized pages.

QC Inspection Records counts `QcInspectionResource` records. Dashboard QC pending is an inventory position/operational queue measure, not an inspection-record count. Returns/removal pending inspection quantities are projected by `QcPendingQueueService`. These datasets legitimately differ. No historical QC record was altered and live counts were not queried for this batch.

## Validation and limitations

Local evidence is under ignored `storage/logs/b77-*` files. Initial Dashboard regression: 18 tests / 180 assertions passed. Initial B7.7 entry-point/query/navigation regression: 5 tests / 117 assertions passed. Expanded local run: 59 tests / 509 assertions, 57 passed. All 49 B7.7/native workspace/adapter tests passed. The two AccountingFoundation SQLite failures (decimal formatting and journal replay content hash) reproduced with verified untouched Staging classes; accounting code/tests remain unchanged. Hosted strict MySQL exposed inherited projection columns in the new aggregate; the aggregate now explicitly replaces that projection while retaining the scoped query and regression coverage. Hosted results must still be checked on the submitted head.

Browser visual acceptance is **outstanding**: supported Chrome connection returned `Debugger unattached` after a timeout. No completed Dashboard/Returns/Finance screenshots or desktop/narrow/dark browser comparison can be claimed. The loopback-only synthetic demo is separate from Main/Staging. Native report table controls still require interactive browser acceptance, especially after Livewire filtering.

Inventory history and unsupported financial balance/trend integrations are deliberately not implemented. Report search/pagination on non-Filament custom reports is presentation over loaded rows, not a new backend report query engine. Existing source report limits remain. Newly-created-first/highlight is implemented for native Sales, request/transfer and embedded Resource tables; existing source page/custom report ordering is otherwise retained. No claim is made of visual pixel parity before browser acceptance.

## Guarded Staging preparation (not executed)

1. Keep PR draft until CI, focused tests and browser/design review are accepted. Recheck actual GitHub staging and live Staging identities and complete live-to-candidate delta separately; do not assume the development baseline is deployed.
2. After explicit release authorization and protected merge, use a clean isolated checkout at the exact approved merge SHA and the existing `scripts/deployment/Deploy-TpzRelease.ps1` with `-Environment staging -Commit <approved SHA> -ExpectedBaseline <verified live SHA> -BuildAssets`.
3. Expected migrations: **0**. Dependencies changed: **0**. No data-change flag. Follow the existing release README's UI-only backup policy; do not claim a fresh backup was made during development. Verify rollback baseline, host/database guards, maintenance, locked dependencies, asset manifest, permission checks, login/health and deployed SHA. Stop on unexpected drift.
4. Perform synthetic/demo visual and operational acceptance on Staging before any separately approved Main promotion. No release command, SSH/server action, merge or deployment was performed in this task.

## Changed files

- `.github/workflows/b77-workspaces-qa.yml`
- `app/Filament/Concerns/CreatesWorkspaceSalesDocuments.php`
- `app/Filament/Concerns/OpensWorkspaceRecordDialog.php`
- `app/Filament/Pages/BaseOperationalWorkspace.php`
- `app/Filament/Pages/FinanceWorkspace.php`
- `app/Filament/Pages/InventoryWorkspace.php`
- `app/Filament/Pages/ReturnsQcWorkspace.php`
- `app/Filament/Pages/SalesWorkspace.php`
- `app/Filament/Widgets/ErpDashboardOverview.php`
- `app/Livewire/DashboardStockAdjustments.php`
- `app/Livewire/OperationalResourceTable.php`
- `app/Livewire/Workspaces/Concerns/AuthorizesWorkspaceRecordPage.php`
- `app/Livewire/Workspaces/EmbeddedAccountingImportCenter.php`
- `app/Livewire/Workspaces/EmbeddedDamagedOnReceiptReport.php`
- `app/Livewire/Workspaces/EmbeddedExpectedDeliveriesReport.php`
- `app/Livewire/Workspaces/EmbeddedOpenPurchasesReport.php`
- `app/Livewire/Workspaces/EmbeddedOutstandingQuantitiesReport.php`
- `app/Livewire/Workspaces/EmbeddedPakistanOfficeAccounts.php`
- `app/Livewire/Workspaces/EmbeddedPakistanOfficeCashbook.php`
- `app/Livewire/Workspaces/EmbeddedPakistanOfficeExpenses.php`
- `app/Livewire/Workspaces/EmbeddedPakistanOfficeFunding.php`
- `app/Livewire/Workspaces/EmbeddedPakistanOfficeLoans.php`
- `app/Livewire/Workspaces/EmbeddedPartiallyReceivedPurchasesReport.php`
- `app/Livewire/Workspaces/EmbeddedProductPurchaseCostHistoryReport.php`
- `app/Livewire/Workspaces/EmbeddedReceivingHistoryReport.php`
- `app/Livewire/Workspaces/EmbeddedReports.php`
- `app/Livewire/Workspaces/EmbeddedSupplierInvoiceRegister.php`
- `app/Services/Dashboard/DashboardTrendSeries.php`
- `app/Services/Navigation/WorkspaceDestination.php`
- `app/Support/WorkspaceModules.php`
- `app/Support/WorkspacePagePanels.php`
- `resources/css/filament/admin/b77-workspaces.css`
- `resources/css/filament/admin/theme.css`
- `resources/views/components/accounting/workspace.blade.php`
- `resources/views/components/dashboard/sparkline.blade.php`
- `resources/views/components/workspaces/table-tools.blade.php`
- `resources/views/filament/pages/inventory-workspace.blade.php`
- `resources/views/filament/pages/operational-workspace.blade.php`
- `resources/views/filament/pages/partials/b77-workspace-navigation.blade.php`
- `resources/views/filament/pages/partials/workspace-extra-preview.blade.php`
- `resources/views/filament/pages/sales-workspace.blade.php`
- `resources/views/filament/widgets/dashboard/attention.blade.php`
- `resources/views/filament/widgets/dashboard/inventory-intelligence.blade.php`
- `resources/views/filament/widgets/dashboard/native-metric.blade.php`
- `resources/views/filament/widgets/dashboard/native-operational-sections.blade.php`
- `resources/views/filament/widgets/dashboard/warehouse-overview.blade.php`
- `resources/views/filament/widgets/erp-dashboard-overview.blade.php`
- `tests/Feature/Dashboard/DashboardB77Test.php`

- `tests/Feature/Dashboard/ErpDashboardTest.php` (warehouse links retain exact warehouse filters and now assert workspace destinations).
