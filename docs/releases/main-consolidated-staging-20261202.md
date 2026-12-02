# Consolidated Main release preparation — 2 December 2026

## Pinned release inputs

- Main and read-only verified Main/UAT: `99d8c6cc4fdf8fa90f1ac39d49449b1ca77f5fa3`.
- Approved, deployed Staging: `cb7ff2bdac0ea631db58df5f2ce61cb5d7aaed7d`.
- Common ancestor: `bed7de3ef855288013c80f4e291c9efda8d2b2ed`.
- Branch: `codex/main-consolidated-staging-20261202`.

This is a history-preserving reconciliation, not a reset of Main to Staging.
Both pinned histories must be ancestors of the candidate. No Main merge or VPS
deployment is authorized by this preparation PR.

## Outstanding release scope

The principal newly promoted functionality is Staging PRs #242–#247:
employee Reports/financial visibility, Web and Platform channel-specific renewed
QC overrides, atomic creation-time override, channel authorization isolation,
historical QC display, current invoice typography/stamp placement, B5 dynamic
controls, removal of creation-time Draft, scoped search and filters, newest-first
listings, and Inventory permission guidance. Historical drafts remain supported
internally; no records are deleted.

Earlier Staging history is reconciled without applying transactions twice:

| Main promotion | Previously promoted functionality |
| --- | --- |
| #207 | November consolidated integration and Main-specific authorization fixes |
| #220 | Stock workspace/product pictures |
| #226 | Responsibility presentation |
| #228 | Responsibility B1 and stock-neutral drafts |
| #230 | Responsibility B2 |
| #236 | Reservation platform/conversion and atomic shipment |
| #237 | Gold bilingual Tax Invoice, Quotation and Proforma corrections |
| #239 | Manual-sourcing condition normalization |
| #241 | Web Sales cancellation |

The merge retains Main's independently grantable AI Settings authorization,
Purchasing product-image mapping, shell colors, existing release workflows,
navigation tests, and recorded supply-date regression. It retains Staging's
approved invoice presentation, not the obsolete redundant header VAT row.

## Conflict review

Eighteen files required individual hunk reconciliation: six overlapping release
workflows; SalesWorkspace, CreateOrder, OrderForm, WorkspaceReservations,
OrderResponsibilityScopeService and OrderService; Sales and invoice Blade views;
Workspace209Test, TaxInvoiceDocumentParityTest, OrderFilamentTest and
ResponsibilityOperationalAccessB1Test. No blanket application-file ours/theirs
replacement was used. Main-only files remain present.

## Database, dependencies and operating settings

The complete Main-to-candidate schema/lockfile comparison is empty: **0 migration
changes and 0 dependency changes**, including historical migrations. Config and
routes also remain unchanged. Existing accounting posting controls, HR settings,
employee grants, allocations, stock and historical transactions are not modified
by integration preparation.

The read-only Main/UAT preflight confirmed `srv1952424`, `/var/www/tpz-erp-uat`,
branch `main`, database `tpz_erp_uat`, 188 applied and zero pending migrations,
clean Git, maintenance inactive and login HTTP 200. These observations are not a
substitute for a fresh predeployment check and backup after Owner approval.

## Focused validation and release gates

Reuse the approved B5 Staging evidence (192 tests / 1,729 assertions), rather than
repeat its complete suite. The dedicated non-deploying integration workflow checks
both pinned ancestors, unchanged schema/dependencies/config/routes, PHP/Pint,
Blade, locked frontend build, MySQL 8.4 document generation, Main-only AI Settings
permissions, and B4/B5 atomic shipment/channel/Mobile compatibility. Its actual
run and result must be recorded in the PR; this document does not assert a pass.

Frontend rebuild is required. Install locked Composer dependencies in the exact
release checkout **before** Vite; verify autoload and Filament theme CSS; then
`npm ci --no-audit --no-fund`, and use existing `Deploy-TpzRelease.ps1` with
`-Environment uat -BuildAssets`, the actual approved final GitHub Main SHA, the
freshly verified deployed baseline, and an empty expected migration list.

The Owner-run release must first verify a fresh full database/storage backup,
retain existing backups, validate its manifest/checksums/archives, and preserve
all existing helper identity, maintenance, permission and HTTP safeguards.
Intentionally empty build entrypoints must not be rejected solely for size when
they match the approved build. Final verification must not depend on temporary
evidence files. A verification-only failure is not permission to redeploy,
restore a database, or automatically roll back.

Required before Main promotion: final candidate/CI review and explicit Owner
approval. Native Mobile B5 UI parity remains separate and is not a web-release
blocker. No incomplete feature is activated by this release preparation.
