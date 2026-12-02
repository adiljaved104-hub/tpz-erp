# Sales workflow B5

Baseline: `df779503ab196ecd8b71536ff2c17a4c35a3a004` (approved Staging).

Inventory action/financial follow-up: see [the exact Access Control mapping and enforcement audit](b5-inventory-permission-mapping.md). Existing grants are reused; no role defaults or employee permissions change.

## Implementation

- Standard creation popup/full page expose shipment, not draft/reserve creation. Internal draft services, existing draft management and reservation workflows are retained. Direct invocation of the removed popup draft mode is denied; full-page submit uses shipment validation.
- Renewed eligibility uses `RenewedQcRequirement`, the existing channel-specific permission resolver, active platform and current product responsibility/warehouse context. Product/platform/warehouse changes clear stale override reason/confirmation when eligibility ends. Normal renewed work links to Stock Reservations and QC Pending Dispatch.
- Shared Sales query helper applies tokenized search across references, external IDs, item title/SKU/brand snapshots, current product/model/condition, platform and handler. Filters and filter options originate from authorized standard-order queries. Web Sales remains independently scoped. No global model scopes or responsibility changes.
- QC presentation combines existing readiness with verified fulfillment-linked override audit history. Completed shipments without evidence show QC Not Recorded, not Pending QC. Actual device counts and audit-detail permissions remain intact. The presentation result never authorizes shipment.

## Ordering review

Explicit date/timestamp descending defaults cover Sales/Web Sales, reservations, requests, purchases/receipts, returns, transfers, QC inspections, repairs, warranties and invoice listings. Filament appends the qualified primary key descending as its deterministic tie-breaker; user-selected sorting remains available. Quotations and Proforma share `QuotationResource` (document type is distinct), whose existing created-at descending default already has that tie-breaker. Invoice changes are listing-only; approved PR245 PDF templates, settings and document services are untouched.

Workspace lists and inventory recent movement panels add ID descending. Damaged history uses event timestamp descending, ID descending and row kind to break union ties. Marketplace incident breakdown uses opened-at descending and incident ID descending. Mobile return/request/warranty/repair histories now add timestamp before ID; other reviewed mobile operational histories already use date/ID descending.

Intentionally unchanged: FIFO QC dispatch/return queues; accounting/ledger/report-specific chronological or business-priority order; alphabetical product/reference selectors; editable stock-adjustment grid product ordering (its adjustment history already uses performed-at/ID descending). No global scope changes.

## Mobile boundary

Existing API modes, authorization, draft integrations and existing-draft management are retained for backward compatibility. Server-driven shipment action labels and order-detail QC presentation use the shared policy. This repository does not contain a native mobile creation-screen implementation; a separately released native client must hide draft/reserve creation buttons, react to selected condition/platform and display the additive detail `qc` payload. No physical-device UI verification is claimed.

## Validation and release boundaries

Focused MySQL 8.4 CI retains B1 Reports/permissions, B2 Web/normal QR/sourcing, B3 Platform and B4 atomic creation/channel/authorization coverage, adding B5 actual Filament/Livewire state, search/filter, sort and historical-QC tests. Nontransactional shipment suites enforce the production reference guard. Disposable schemas only.

QC filtering evaluates the shared verified policy before pagination in chunks, without an arbitrary candidate limit. This favors correctness over a separate denormalized QC index; broad QC filters can issue additional per-order readiness/audit queries and should be profiled if dataset size grows. No persistent authorization cache is introduced.

Expected migrations: **0**. Dependency changes: **0**. No live data changes, merge or deployment. Candidate must remain draft until focused CI and Owner review.
