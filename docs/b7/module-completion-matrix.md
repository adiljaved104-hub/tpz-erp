# B7 module implementation matrix

Source implementation coverage for the consolidated Staging candidate. “Implemented” is not Owner acceptance or permission to deploy. Interactive browser UAT remains a release gate; read-only component screenshots are labeled accordingly.

| Module | Embedded records / operational controls | Create / Edit / Process | Status / deliberate boundary |
|---|---|---|---|
| Sales Orders / Web Sales | Existing scoped channel-specific lists, smart filters, pagination, column preferences and Quick View; saved-description product cells | Existing B6.1 forms and shipment/correction actions retained | Implemented; no order, payment, invoice or fulfillment service changes |
| Reservations | Existing scoped list, metadata/external-ID search, atomic conversion/release controls; shared product cell | Reserve/conversion custom forms use 60vw shell; focus/scroll lock retained | Implemented; original reservation/fulfillment services remain authoritative |
| Quotations / Proforma | Existing Sales list and authorized Quick View/process page | Existing creation schema/service in popup; original Edit/Process page adapters | Implemented; distinct document identities and historical snapshots retained |
| Tax Invoices | Full scoped Resource table, filters, pagination, Quick View, existing PDF/payment/customer/void actions and ZIP permission checks | Existing workspace Create Tax Invoice; issued-document operations reuse canonical actions | Implemented; no financial calculation/posting or document design changes |
| Purchasing | Full scoped purchase table; existing Quick Purchase | Original Create/Edit/View/Receive pages inside shared popup; immutable GRNs remain read-only | Implemented; approved stock-responsibility prerequisites and receipt idempotency enforced |
| Suppliers | Full Resource table, search, filters and Quick View | Shared Supplier schema + existing Create/Update DTO actions | Implemented; no additional purchase permissions granted |
| Products | Purchasing/Inventory lists, Product Resource, structured display, scoped search, image support and dry-run review | Existing ProductForm/Create/Update services; edit/preview in workspace popup | Implemented; bulk application/backfill intentionally absent |
| Inventory / My Inventory / Locations / Allocations | Existing consolidated stock table and scoped breakdowns; structured product cells | Existing authorized reserve/release, stock holder and responsibility operations | Implemented; physical stock and allocation ownership logic unchanged |
| Stock Requests | Existing scoped list, readable saved product summaries, source decisions and execution | Existing Create form; original View/Process adapter; source/Owner dialogs standardized | Implemented; partial visibility cannot authorize whole-document execution |
| Stock Transfers | Existing scoped list and current status | Original Create/View/Process pages in popup | Implemented; source-holder protections and holds retained |
| Stock Adjustments | Existing embedded grid, filters, column controls, history and Save All | Original grid validation/confirmation and audited adjustment service | Implemented; product cell presentation only |
| Stock Movements | Full immutable scoped Resource table and Quick View | Read-only; independent movement permission required | Implemented; no ledger mutation controls introduced |
| Customer Returns | Full scoped table, canonical stage filters, queue shortcuts, claims/refund states and Quick View | Shared Create/Receive/QC/Cancel actions; original complete record page for dispositions/exceptions in popup | Implemented; actual Draft/QC Pending/Completed/Cancelled definitions retained |
| Marketplace Removals | Full scoped Resource table and Quick View; per-line Requested/Cancelled/Net Requested/Dispatched/Received/Pending Dispatch/In Transit/QC Completed/Pending QC summaries and chronological quantity-event history | B7.1 candidate adds partial dispatch, partial receiving, partial QC, authorized outstanding cancellation and scoped popup controls. Server-side checks, transaction locks, idempotency keys and existing inventory/allocation services remain authoritative | B7 QC eligibility and disposition fixes retained. One additive append-only quantity-event migration; no historical events are fabricated and no Main/UAT data changes are included. Focused MySQL/SQLite CI passes; authenticated Owner UAT remains pending |
| QC Inspections | Full scoped table, existing queue/date/location/technician filters, shortcuts and authorized certified-label printing | Original Create/Edit/View pages, checklist handlers, evidence and completion actions | Implemented; Completed is not relabeled as Passed; no fabricated certification |
| QC Pending / Renewed Dispatch / Recorded Intake | Original authorized operational panels embedded | Existing inspection/QR/dispatch controls retained | Implemented; normal technician-only application remains available, not widened into general ERP |
| Damaged Inventory | Existing scoped queues, filters, history and read-only product enrichment in one bulk query | Existing service-backed Send to Repair forms; successful creation stays in embedded queue | Implemented; no automatic classification or stock transfer |
| Safe-T Claims | Full scoped table, financial gating, source details, search and assignment callbacks | Original record lifecycle/financial actions inside Process popup | Implemented; existing audited callbacks retained, no duplicate claim engine |
| Warranty / Internal Repairs | Full scoped tables and original repair management panel | Original Create/Edit/Process workflows; audited inline assignee/provider callbacks retained | Implemented; stock classification and QC safeguards unchanged |
| Marketplace Operations / Incidents | Existing operations/incident panel embedded | Only existing authorized monitoring/acknowledgement/configuration operations | Implemented; no new incident or marketplace automation invented/activated |
| Complaints | Full scoped table and Quick View | Original Create/Process page; explicit existing action authorization also enforced by adapter | Implemented |
| Employees / Teams | Existing authorized Resource tables and Quick View | Original Create/Edit pages in popup | Implemented; employee/financial/private information remains policy-controlled |
| Attendance / Leave / Comp-Off / Schedules | Original operational panels embedded, including existing queue/filter/pagination logic | Original service-backed dialogs use shared styling | Implemented; self-only scopes and independent permissions retained |
| Finance / Accounting | Existing Home/COA/Journal/Ledger/Trial Balance/Periods/Supplier Payables/Office Finance panels; scoped Expenses table | Original Expense Create/Edit; original accounting operational dialogs | Implemented presentation adapters only; no posting/activation/financial logic changes |
| Reports / exports / document previews | Existing full specialist reports and authorized document routes | Dedicated layouts retained | Deliberate exception: large reports, PDF/print/email previews and exports are not small routine forms |
| Hardware profiles / recipes / sales configurations | Existing specialist configuration tools remain accessible | Dedicated complex editors retained | Deliberate exception: multi-stage hardware/recipe design is not converted into a generic mutation form |
| Access Control / responsibility administration / company/invoice/security/backup settings | Existing authorized administration links and screens retained | Existing specialist settings forms | Deliberate exception: security, sensitive HR disciplinary/template administration and system configuration stay dedicated; no activation or grant changes |

## Shared components and security

- `WorkspaceModules`, `WorkspaceRecordPages`, `WorkspacePagePanels`: explicit allowlists, never a browser-supplied PHP class/model.
- `AuthorizesWorkspaceRecordPage`: fresh Resource-scoped record resolution and view/edit/receive authorization before every request; original page remains the sole mutation implementation. Successful save closes/refreshes; validation retains entered state; completed create/save retries are blocked.
- `AuthorizesWorkspacePanel` / HR adapter: rechecks both workspace and original page permissions every request. Classic routes remain available.
- `OperationalResourceTable`: original scoped queries/filter/column definitions, independent financial projections, permission-aware Quick View, per-user/module search/filter/column state. No generic delete/bulk mutation engine.
- `OpensWorkspaceRecordDialog`: workspace-to-canonical-page popup bridge. Native modal focus/scroll locking retained. Custom stock forms opt into the same 60vw/90dvh standard; small confirmations and intentional detail drawers remain compact/dedicated.
- `OperationalProductDisplay` + operational display/snapshot/order/return cells: read-only formatting, bulk eager loading of non-financial fields, original-title hover/fallback, no per-cell queries. Saved descriptions never become current catalog configurations.
- Plain custom table column preferences can only hide/show already server-authorized columns; they cannot load restricted financial data.
- No new permission keys/grants, ledger writes, marketplace stock pools, serial tracking or mobile endpoints.

## Verified specification mapping

Reuse existing Brand/Category/model, processor/class/model/generation, RAM, storage, graphics, screen size, nullable touch and color. Compound verified SSD+HDD, GPU/VRAM and screen/resolution/panel strings remain intact. Apple, AMD, Intel and NVIDIA strings are supported without manufacturer-specific assumptions. Year, panel, refresh rate, connectivity and form factor appear only when already recorded in relevant model/specification text; they are not inferred.

Four-line example from an explicitly synthetic fixture:

1. **ASUS ROG Strix G16 G614**
2. Core i9 14th Gen | 32GB RAM | 1TB SSD
3. RTX 4070 8GB | 16″ QHD | Non-Touch | Gray
4. P/N: B7-DEMO-PN-NOT-FOR-SALE | UPC: 000000000001

SKU and condition remain separate. The original complete title remains unchanged. Historical snapshots lacking a verified model intentionally show the complete saved description rather than fabricated four-line specifications.

## Remaining verification, not hidden completion claims

Full authenticated browser traversal, dynamic filter/column persistence, focus return, nested popup closing, file uploads/scanning, dark mode and real tablet interaction still require Owner/local authenticated UAT. Synthetic Livewire submissions and read-only browser component captures are complementary, not substitutes for those checks. Native mobile visual parity remains B8.
