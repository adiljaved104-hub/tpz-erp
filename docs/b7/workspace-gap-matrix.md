# B7 workspace implementation checklist

Historical audit/checkpoint below. Current module coverage and deliberate dedicated-screen exceptions are recorded in `module-completion-matrix.md`; current validation and release gates are in `staging-candidate.md`.

## Verified starting point — 2 December 2026

- GitHub/Main and read-only UAT: `8dc2f4343ac8a9667a6ee5175924fd25d3c76044`.
- GitHub/Staging and read-only Staging VPS: `e8c76b6687ec45629914b1af0208f59adb2f905c`.
- Both VPS worktrees clean, maintenance inactive, expected databases confirmed, zero pending migrations at inspection.
- Isolated branch: `codex/b7-workspace-standardization-20261202`.
- No live data, permissions, configuration or deployment changes.

This is a source-audit checklist, not a completion claim. Resource-specific forms, actions and backend policies must be reviewed before embedding them. Existing scoped queries alone do not authorize mutation.

| Area | Baseline presentation | Required B7 work | Status |
|---|---|---|---|
| Sales Orders / Web Sales | Dedicated workspace lists and B6.1 creation forms, channel-specific permissions | Saved-description product cells now wrap and open authorized Quick View in both channels; wider table controls and remaining selector integration pending | In progress |
| Reservations | Embedded `WorkspaceReservations`; conversion and shipment safeguards | Shared form dimensions and operational product display; retain atomic services | Pending |
| Quotations / Proforma / Tax Invoices | Sales tabs plus extra-module previews; invoice creation action exists | Quotation/Proforma creation reuses existing schema and service in Sales popup; document identities, snapshots and VAT retained. Edit/list refinements pending; pre-existing PDF terms variable failure documented separately | In progress |
| Purchasing | `BaseOperationalWorkspace` resource previews, purchase Quick View and Quick Purchase modal | Supplier table and service-backed Create/Edit popups implemented; immutable GRN table/Quick View embedded with financial gating and received-date ordering. Purchase-order Create/Edit/Receive popup adaptation pending | In progress |
| Products | Purchasing paginated product list and shared ProductForm | Shared operational display, approved metadata, scoped search, dry-run review and form preview implemented; broader rollout still needed | In progress |
| Warehouse / My Inventory / Locations | Embedded `WorkspaceStockTable` and scoped quantity breakdowns | Reuse stock services; integrate display without quantity or cost changes | In progress |
| Stock Requests / Transfers | Inventory workspace lists; request form and scoped approval/execution actions | Audit filters/pagination/columns and remaining edit/process links | Pending |
| Stock Adjustments | Existing grid embedded | Preserve Save All, history, validation, audited adjustment service; standardize product cell | Pending |
| Customer Returns / Marketplace Removals | Shared preview, search/status filters, first 20 records, scoped Quick View and create actions | Customer Returns embeds existing table/stage filters, scoped Quick View and shared Receive/QC/Cancel dialogs; marketplace removal/exception processing still pending | In progress |
| QC Inspections / Assignments / Dispatch | Resource preview or module links in Returns/QC; independent technician workflows | Existing QC table/filter/schema embedded read-only; assignment/inspection/dispatch processing dialogs still pending | In progress |
| Damaged / Safe-T / Marketplace Incidents | Navigation-supplied modules and resource preview where view page exists | Audit exact resources/actions; embed list and permitted claim/issue processing | Pending |
| Internal / Warranty Repairs | Curated resources in Returns/QC | Embedded queues and permitted action dialogs; no automatic historical reassignment | Pending |
| Employees / Teams | Generic resource preview when view route exists | Full scoped tables, Quick View and existing authorized employee/team forms | Pending |
| Attendance / Leave / Comp-Off / Schedules | Custom pages reached through workspace module links | Attendance and Leave tools reuse existing pages/services without second shell; permission rechecked on every request, self-only scope retained, form modals standardized. Comp-Off/Schedules pending | In progress |
| Accounting / Finance | Custom accounting page links; expense resource preview | Presentation consistency only; retain financial restrictions and disabled posting controls | Pending |
| Administration | Existing settings/page links | Keep dedicated complex settings where appropriate; no activation or security changes | Pending |

## Shared architecture findings

- `BaseOperationalWorkspace::selectedModuleData()` caps previews at 8, or 20 for returns/removals; it is not a full paginated table. Resources without a `view` page render no rows. Additional navigation tabs may lack a resource class.
- It correctly starts from each resource's `getEloquentQuery()`, `canViewAny()` and per-record `canView()`. Preserve these checks on every render and action, including stale modal IDs.
- `selectModule()` currently resets shared filters. Introduce per-module state deliberately rather than silently losing employee context after processing.
- B6.1 `theme.css` already applies 60vw/90dvh, sticky header/footer and responsive sizing to Filament forms containing `.fi-sc`. Custom non-schema dialogs remain outside that selector. Keep Filament/Alpine focus and scroll locking rather than reimplementing them.
- Keep confirmations small and avoid changing document previews, reports or intentional full-screen tools globally.
- Shared product cells must receive already-authorized products. The formatter is presentation only and must not issue database queries or become an authorization system.

## Implemented foundation changes (not the final B7 release)

- Remaining generic resource previews now paginate 15 records instead of silently stopping at 8/20. Resource scope and per-record view authorization retained.
- `OperationalResourceTable` explicitly allowlists Customer Returns and QC Inspections. It reuses their existing table definitions and scoped queries, strips inherited mutation/bulk actions, supplies scoped Quick View, and preserves separate user/module search/filter/column preferences.
- The audited registry now also includes Suppliers and immutable GRNs. Supplier mutations invoke existing DTO/actions; GRNs have no edit/posting actions. Existing per-module default sort is retained. Filters appear above the table and existing hidden column defaults are preserved.
- Attendance and Leave adapters inherit the existing operational pages and their services. Adapter authorization runs before every Livewire request; distinct URL aliases avoid Attendance/Leave filter collisions.
- Infolist Quick Views do not populate raw model attributes into action form state. Ordinary Return Receive/QC/Cancel controls now share `CustomerReturnOperationalActions` with the full record page. Existing posting services and QC item/receipt ceilings remain unchanged. Complex dispositions, quarantine and exception review remain on their existing record screens.
- Custom Reserve Stock and reservation-conversion forms use an opt-in 60vw/90dvh shell with responsive sizing. Existing Alpine focus/scroll locking retained; release confirmation gains it too. No reservation or fulfillment service changed.
- Owner approved one additive three-column product metadata migration and locked dependency preparation in B7 only.

## Release gates

- Complete resource-by-resource list/detail/action audit and update checklist.
- The approved product metadata migration still requires final release rehearsal/Owner Staging deployment approval; no live migration has run.
- Locked B7 dependencies installed. Continue focused tests, Pint, Blade, frontend build and synthetic visual QA as modules are implemented.
- Verify no changed invoice title generation, document snapshots, inventory posting, permissions, accounting activation or Mobile API contract.
- Consolidated draft Staging PR and guarded script only after validation. No Main/UAT merge or deployment.

## Additional audit findings requiring deliberate adapters

- Internal Repairs uses editable table columns (`TextInputColumn` and `SelectColumn`) as well as guided lifecycle actions. A generic read-only table host must not inherit those columns accidentally. Review both inline mutation callbacks and record actions before allowlisting it; no adapter has been enabled yet.
- QC editing includes checklist group handlers, evidence upload/scanning, completion, certificate and reinspection flows. Simply mounting the Resource form in a generic EditAction would omit those handlers. The scoped QC list is embedded, but complex processing retains the existing structured screen until a compatible adapter is tested.
- Product selectors share the advisory matcher with duplicate-product detection. Internal display metadata must not silently change duplicate identity scoring. Selector integration remains separate from the completed scoped list search.
- Historical Sales items retain their saved descriptions rather than reading current Product configuration. Existing snapshot structures often lack a verified model; the snapshot formatter falls back to the full saved title without inventing a shortened identity.
