# B7 Staging candidate

B7 now provides shared embedded workspace tables, canonical Create/Edit/Process page adapters, compact dialogs and structured operational product displays. This is a draft review candidate, not deployment approval. Main/UAT and live business records remain unchanged.

## Marketplace Removal review revision

The previously reviewed `5f42e699993379915f43afbdc65a1a973938e14c` did not include checkpoint `8602341eaec678fb0cda90008643fd6495d6da08`. Its five-file patch has now been integrated selectively, preserving newer allocation dispatch safeguards and all completed B7 adapters. The detail projection also retains the linked return-item ID required for accurate QC display. Classic and embedded pages share the correction. See [QC review and diagnostic instructions](marketplace-removal-qc-review.md).

The final consolidated GitHub B7 Workspace Standardization QA passed. The disposable MySQL 8.4 workflow completed its schema/migration and Blade/assets build, all existing B7 regression groups, and the complete MarketplaceReturnWorkflowTest class without the former focused filter; the full in-memory SQLite migration compatibility check also passed. This includes the UUID overflow/retry/legacy-key/rollback regressions. Local PHP syntax, Pint, both PowerShell parsers, SQL embedding parity and diff checks passed. Owner subsequently authorized the separate disposition posting_key correction: deterministic per-result UUIDv5 keys fit the unchanged unique CHAR(36) column, recognize legacy suffixed keys and recheck idempotency under existing locks. No truncation, extra migration, dependency change or historical key rewrite is involved. Owner-reviewed Main/UAT evidence confirms current processing and QC quantities with no pending QC; it does not establish a historical requested quantity of 6. No historical quantities, stock balances or allocations were changed, and diagnostic output is excluded. Partial dispatch, partial receiving, cancellation and their quantity-event/idempotency/allocation-reconciliation work remain B7.1.

Owner reports completed production evidence of **four requested/dispatched/received/QC-completed units** for MRV-2026-000002 / TPZ-000216. No repeat diagnostic, historical quantity change or allocation adjustment is performed. Partial dispatch, partial receiving and outstanding quantity cancellation remain outside B7.

## Baselines and scope

GitHub heads verified on December 3, 2026:

- Main: `8dc2f4343ac8a9667a6ee5175924fd25d3c76044`.
- Staging: `e8c76b6687ec45629914b1af0208f59adb2f905c`.
- Accepted B7 foundation: `a37572dbd84f47147ab12b3354afa3d87dc40558`.
- Separate minimal Quotation/Proforma fix: `3844dbcb691b74dc5ad89e2f66c76ff96c648646`.
- Development branch: `codex/b7-workspace-standardization-20261202`.

The [module completion matrix](module-completion-matrix.md) records implemented adapters and intentional dedicated-screen exceptions. Existing services, Resource queries, permissions and responsibility scopes remain authoritative. No order, reservation, receiving, return, QC, accounting or invoice engine is duplicated.

## Interface changes

Sales retains its B6.1 workflows with compact filters, column controls and immutable saved-description cells. Inventory retains its consolidated scoped stock and allocation views, with four-line product cells and 60vw custom form dialogs. Purchasing adds canonical Create/Edit/Receive pages inside its workspace. Returns and QC use embedded Resource tables, canonical queue shortcuts and original process pages, including authorized checklist and certification actions. HR, repair, claims, marketplace and accounting panels reuse the existing original pages without a second application shell.

Routine create/edit/process forms use the opt-in 60vw desktop and 90dvh shared layout; mobile width is viewport minus margins. Small confirmations, read-only detail drawers, large reports, hardware configuration tools and sensitive system administration retain appropriate dedicated layouts. Native Filament focus/scroll behavior and custom dialog focus traps remain in source. See the UAT gate below for interactive verification still required.

## Product specifications and historical protection

The formatter reuses existing verified model, processor, generation, RAM, storage, graphics, screen, touch and color values. It preserves compound SSD/HDD, GPU/VRAM and screen/resolution strings for NVIDIA, AMD, Intel and Apple without guessing missing attributes. SKU and condition stay separate; original full names remain accessible.

Product selection searches original names, scoped identifiers and the new optional metadata. Operational label matches do not become product identity matches. Search enrichment bulk-loads nonfinancial presentation attributes rather than querying per cell. Existing order/return/QC snapshots use saved descriptions, never the current catalog configuration. Official invoice descriptions and ProductTitleService are unchanged.

Bulk display review is a responsibility-scoped dry run (up to 50 filtered records) with missing/ambiguous candidates. There is no automatic backfill or bulk write. Authorized Product Edit is the explicit review/apply path; existing audit logging remains in use.

## Quotation and Proforma correction

The common bilingual terms partial expects `$englishTermsHeavy`; the existing Quotation/Proforma view did not define it. The failure was reproduced against pinned pre-B7 Staging. The minimal correction defines it as false, preserving the approved equal-width English/Arabic layout. The separate regression checks long terms and unchanged issuance snapshots. No terms, payment disclosures, numbering, VAT, stamp or invoice service changes were made.

Generated one-page A4 samples are available locally under `output/pdf/B7-Quotation-gold-a4.pdf` and `output/pdf/B7-Proforma-gold-a4.pdf`. Their rendered PNG pages were inspected. The synthetic fixture has no company logo/stamp upload; no branding or certification was fabricated.

## Focused validation

Results below are separate focused runs; overlapping reruns are not added into a misleading total.

| Check | Local result |
|---|---|
| Consolidated workspaces, adapters, HR, product metadata, selectors, matching, title/import and formatter | PASS: 57 tests, 481 assertions |
| Existing scoped inventory/financial permissions, returns and independent QC technician access | PASS: 9 tests, 110 assertions |
| Reservation confirmation/rollback/renewed QC plus selected Quotation/Proforma regressions | PASS: 5 tests, 67 assertions |
| Full normal SQLite migration chain and metadata | PASS: 3 tests, 14 assertions |
| Final popup rendering and regenerated visual fixtures | PASS: 2 tests, 36 assertions |
| Final original Complaint assignment control retention | PASS: 1 test, 30 assertions |
| PHP syntax, Pint, Blade compilation, locked frontend build | PASS |
| PowerShell parser and extracted read-only Git helper | PASS; deployment script not executed |

MySQL runs use only local disposable MySQL 8.4 schemas; the final regression bootstrap requires `tpz_b7_workspace_qa2_test`. Tests roll back synthetic fixtures. No destructive schema reset or operational database access is used. The new CI workflow repeats the focused groups and full SQLite chain, pins the one approved migration, and guards dependency/domain-service boundaries. GitHub CI status belongs to the final PR checks; local passes are not reported as remote CI passes.

The build's existing optional fontaine warning is nonfatal. No package was added. Intentionally empty `app-BvRk9kiK.js` is valid and is not rejected solely for being empty.

## Security review

Adapters use explicit server-side class registries and locked context, Resource-scoped fresh records and per-request workspace/action authorization. They never trust a client-supplied model class. Financially restricted Resource projections/columns remain gated; a read-only expense grant cannot load amounts or create expenses. Canonical service-backed claim/repair/complaint inline callbacks are retained, not replaced with generic Eloquent updates. Completed create/save retries are blocked. Receiving posts through the original service once. Incomplete QC cannot produce certificates, and revoked workspace access denies subsequent actions.

No permission keys or grants, responsibility assignments, stock ownership, ledger balances, accounting activation, mobile endpoints or official snapshots are changed. Column preferences only affect already server-authorized columns. This is a source and focused-test security review, not an independent penetration assessment.

## Screenshots and remaining UAT gate

[Screenshot gallery](screenshots/README.md) contains actual browser captures of rendered Livewire components at 100% desktop zoom and a mobile-width custom popup. All records are synthetic. Exports are explicitly labeled read-only and do not contain application/authentication scripts. They demonstrate layout, not authenticated end-to-end submission or client widget hydration.

Before release approval, verify authenticated tab/filter/page/column retention, nested popup opening/closing, focus return, background locking, uploads, QC scanning, dark mode and tablet behavior. Existing service-backed submissions are covered by focused Livewire tests, but these browser interactions remain unverified. Native mobile visual parity is B8; existing API source is unchanged.

## Migration and dependencies

Exactly one additive migration: `2026_12_02_230000_add_operational_display_metadata_to_products`.

It adds nullable `internal_display_title` (255), `manufacturer_part_number` (255), and `upc` (64) to products. It does not backfill or rewrite existing products/documents. It is identical to the Owner-accepted checkpoint. Dependency and lockfile changes: zero. Historical migrations are unchanged.

## Guarded Staging preparation

`scripts/deployment/Prepare-TpzB7Staging.ps1` defaults to read-only preflight. Do not pass `-Deploy` before Owner approves the final candidate and its Staging integration. The actual approved Staging merge SHA must be supplied; an unmerged development SHA is rejected.

The script rejects superseded candidates 5f42e699 and 52d744b6, requires the final reviewed PR #252 SHA to descend from 52d744b6 and verifies both QC and UUIDv5 posting-key helpers are present. It checks GitHub/repository, Staging host/path/database, deployed baseline, maintenance/worktree and pending migrations. On explicit approved deployment it creates an isolated checkout, installs locked Composer before npm, verifies autoload/Filament CSS, creates/verifies a fresh full ERP backup and invokes the existing Deploy-TpzRelease helper with the exact one migration and BuildAssets. The helper retains established archive, permission, cache, maintenance and HTTP safeguards. Final read-only asset/health verification does not depend on temporary evidence files. No automatic retry, restore or rollback occurs after a verification failure.

Expected Staging server baseline remains `e8c76b6687ec45629914b1af0208f59adb2f905c`; any drift stops the script. Backup/restore and server deployment gates have not been executed for B7. Main/UAT is not a target.

After approval and Staging merge, replace both placeholders with reviewed 40-character SHAs:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\Prepare-TpzB7Staging.ps1 -ApprovedStagingCommit <actual-approved-staging-merge-sha> -ReviewedCandidate <approved-b7-candidate-sha>
# Add -Deploy only after release approval and successful preflight.
```

The execution-policy override applies only to that PowerShell process. Existing locked dependencies are installed only in the new isolated release checkout. The repository's established helper and recovery runbook remain the deployment architecture.
