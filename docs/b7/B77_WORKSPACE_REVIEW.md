# B7.7 consolidated workspace review

## H3.1 consolidated correction — 10 December 2026

Staging baseline: `79a391ff8a84e26212272c0091d8682114b2477d`. Continue existing PR #291, based on PRs #289/#290; do not reset Staging or modify Main/UAT. This is an implementation checkpoint, **not visual acceptance or deployment approval**.

### Confirmed runtime cause

Read-only Staging Laravel logs show `Action::getModalCancelAction(): Return value must be of type ?Filament\\Actions\\Action, true returned`, including 10 December at 05:54:33 UTC. The installed Filament implementation accepts `false` or an Action-returning customization, not `true`. Correct both the shared workspace dialog and the additional literal-boolean path in `OperationalResourceTable`. Process panels now retain the native Back to Workspace cancel action as an Action object.

### Section completion matrix

| Section | Implemented in this correction | Acceptance still required |
| --- | --- | --- |
| Sales Overview | Scoped period trends and real bounded sparklines; clickable value/navigation cards; activity thumbnails and Handled By; no invented alerts or historical inventory curves | Actual desktop/narrow/dark visual comparison and density verification |
| Sales Orders | Direct View opens one native details panel, not Quick View then Details; saved-item thumbnails/descriptions; Details, QC, Timeline, authorized Documents and Activity Log tabs; filtered KPI row | Browser Close/Back/Edit and table-state verification; inline Edit presentation must remain the canonical controlled amendment rather than an unrestricted order editor |
| Web Sales | Same single native panel; canonical customer/edit/fulfillment actions; separate Shipped/Delivered projections; native linked Invoice navigation and protected document downloads | Browser action interaction and approved drawer dimensions |
| Quotations / Proforma | Native authorized View/Edit transition replaces rather than stacks panels; customer/information/summary sections; email/sourcing tabs; effective lifecycle KPI counts; search includes saved descriptions/SKU | Browser form layout, save/close, PDF/email/conversion interaction; legitimate draft lifecycle remains unchanged |
| Reservations | Scoped clickable lifecycle cards; native View/linked-order navigation; order-linked product display uses saved item snapshot; existing conversion/shipment/release services retained; shared custom picker focus/scroll lock | Browser conversion/release dialogs and table-state verification; no unrestricted fulfilled-reservation editing |
| Tax Invoices | Filtered/search-scoped counts; payment counts use latest immutable payment events, not an invented column/balance; issued-only value; customer/totals/items sections; original payment/amendment/PDF/print controls | Browser financial action presentation and immutable issued-description comparison |
| Marketplace Operations | Eight pastel operational cards; Unknown remains separate from Lost; Overview embeds monitored listings/accounts; platform/offer/search/pagination/columns; immutable observation history; protected connection-management drawer | Browser tabs, drawer focus/scroll/close and responsive rendering; no pricing activation or unsupported connection tests |
| Shared architecture | Typed cancel callbacks; replace existing record panel on native transitions; original registry, server authorization, responsibility queries, transaction services and permission gates retained | Browser confirmation that no overlays overlap |

### Explicit differences from illustrative references

- Use actual scoped data, not the mockup's numbers, customers, percentages or credentials. A short attention list reflects the actual authorized queues.
- Web Sales uses its existing **Delivered** terminology; it is not silently renamed Fulfilled. Shipped remains distinct.
- Do not expose stock/cost editing, unrestricted shipment/status changes or employee financial information simply because a reference depicts a field/button. Native Edit uses the existing permitted amendment/customer workflow.
- No fabricated Expiring Soon reservation metric: an approved expiry policy/schema is not introduced by this UI correction.
- Invoice value excludes void invoices; Unverified payment is not treated as Unpaid. Payment remains a disclosure event, not accounting posting.
- Historical item descriptions/configurations remain snapshots. Current product images may be shown alongside them, but current catalog specifications do not replace saved descriptions.
- Marketplace credentials remain protected and are never revealed/copied. Only existing supported configuration/test operations are offered. No automatic pricing or new integration driver is enabled.
- Documents are bounded to 25 linked invoices and audit previews to 50 events; audit visibility additionally requires the existing Activity Log resource grant.

### Validation and release status

Actual Livewire mount/render tests now cover standard orders, Web Sales, reservations, quotation View/Edit, invoice processing, panel replacement, retained search/tab state, scoped rejection, saved-title immutability, payment-event counts and read-only Marketplace filters/history. They explicitly exercise Filament's cancel-action return contract; registration-only coverage is insufficient. The new test file is included in the existing B7.7 MySQL CI job.

Completed local runs during development: existing native-workspace/Marketplace regression 54 tests / 405 assertions; dialog plus credential-vault regression 13 / 144; dialog plus B7.7 dashboard regression 11 / 229. Runs overlap and must not be added together. Final submitted-head CI is authoritative; do not reuse #290's successful checks for this changed candidate.

Locked Vite build passed, including the intentionally empty application JS asset. No dependency upgrade/install, migration, backfill or operational database write was performed. Mandatory locked Pint and the staged hook gate apply before commit. The PowerShell hook installer's pre-existing unescaped apostrophe was corrected so the required hook can actually be enabled; the gate is not bypassed.

Browser acceptance remains blocked: Staging accessibility inspection succeeded, but screenshot capture timed out; refreshed browser binding then returned `Debugger unattached`. Native window fallback also failed to capture state. No after screenshots, pixel parity or end-to-end browser acceptance are claimed. Reconnect the browser before final visual sign-off; do not merge/deploy this checkpoint merely because CI passes.

`scripts/deployment/Prepare-TpzH31Staging.ps1` is Staging-only and read-only by default, pinned to the baseline above. After Owner review and successful candidate CI, its manual `-Deploy` path requires the exact GitHub Staging SHA/tree to match the reviewed candidate, zero migration/dependency changes, isolated locked Composer/npm setup, autoload/theme checks, a verified fresh full backup, the established guarded helper, and final asset/HTTP checks. It has not been executed to deploy. Main/UAT is outside its target. No deployment command authorizes skipping visual acceptance.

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
