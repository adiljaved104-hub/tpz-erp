# B9.1 outstanding findings — focused Staging disposition

Reconciled 21 December 2026 against Staging `7cf3b2ce67a936c442c13be88c2ff6aa03988ea1`. Source assessment: [accepted B9.1 report and published evidence](https://github.com/adiljaved104-hub/tpz-erp/blob/1b377a59e3757f66ab737b866a18350e1a3c0406/docs/b9/B91_DATABASE_ARCHITECTURE_REPORT.md), audit branch `audit/b91-database-architecture-20261210`. That report's physical-schema measurements remain tied to its 10 December observation; they are not a current Main/Staging schema certification. No new remote audit or business-record inspection was performed.

## Consolidated accepted-scope update

Owner accepted PR362 Staging at `cf0bf272` and authorized the consolidated B9 workstream. PR366 subsequently passed focused live Staging selector acceptance at `1d3a8e0c`. Earlier draft/deferral statements below are historical; see [the current reconciliation](CONSOLIDATED_WORKSTREAM.md) and [Main promotion/recovery boundary](../releases/b9-consolidated-main.md). This review branch does not authorize Main merge/deployment. Existing audit limitations remain explicit.

## Prior release closure

B7.8 is closed following the Owner-run Main deployment and Owner attestation that all browser acceptance passed at `d737b58b18fb6b3b41eacfac41ce774ec51121f4`. Canonical deployment receipt SHA-256: `819eba613b7235bf3a2856c4835012649a83d46f93132b64037a7508497864d8`. The receipt reports fresh paired backup verified, zero migrations, scheduler/workers restored, maintenance inactive, clean worktree, Weather/Health preserved and Staging unchanged. This records Owner evidence, not new agent browser testing. Original stopped-window and recovery receipts remain retained in the release package.

## Prioritized reconciliation

| Finding | Current evidence / disposition | Action in this batch / remaining gate |
|---|---|---|
| R01 — immutable temporal facts (P1) | `StockMovement::booted()` still rejects updates/deletes; issued snapshot contracts remain preservation requirements. | No historical rewrite. The proposed field-level temporal contract remains open for an individually scoped follow-up; no blanket certification. |
| R02 — inventory domains (P1) | Current inventory/allocation/reservation services and their regression suites remain separate. The old bounded samples are reused only as historical evidence. | No stock/valuation writer change. Full zero-difference/concurrency evidence is required before any future domain cutover. |
| R09 — measured reads / history cap (P1) | `InventoryHistoryService::MAX_ROWS` remains 10,000 and its readers fail closed above the cap. Existing mandatory B77 CI covers the history tests. B9.4A's documented holder batching already addressed that separate confirmed path. | Preserve the cap and reuse accepted evidence. No new indexes, telemetry, broad benchmark or graph workaround. |
| R12 — governed slices (P1) | Existing release validator, immutable-migration rule, scoped services and protected Staging review remain applicable. | This batch implements one local read-path correction; no DDL/backfill/cutover. Wider contract roadmap remains open. |
| R10 — repeated recipe validation (P2) | Current matcher validates the selected recipe during selection and again for its summary. Real-validator instrumentation reproduces duplicate invocation. This establishes redundant validation, not a measured SQL N+1. | Reuse the successful validation result only inside the current candidate evaluation. Preserve ordered first-valid selection and validate afresh on subsequent searches. Relationship-path/query profiling remains conditional; no live latency or query-reduction claim. |
| R03 — catalog compatibility (P2) | `Product::displayBrandName()` and `displayCategoryName()` still prefer relations and retain text fallback. | Preserve both forms; canonical-reader cutover remains gated on domain/unknown-value contracts. No title/ID rewrite. |
| R04 — 29 unconstrained identifiers (P2) | Accepted classification distinguishes polymorphic/logical and opaque/external identifiers; session and notification linkage lifecycles still require decisions. | No guessed FKs or cascade. Complete individual writer/target/lifecycle decisions before proposing a constraint. |
| R05 — eight overlap candidates (P2) | Accepted report explicitly did not establish unused indexes. | No index removal/addition. Specific workload/plan and FK-support evidence remains required. |
| R06 — mutable JSON candidates (P2) | Existing recipe/slot/component/source-line domains remain in use; historical snapshots are not relationalization defects. | No new parallel domain or inferred backfill. Identity/lifecycle/ownership gates remain open. |
| R07 — precision contracts (P2) | Accepted SQL inventory found DECIMAL monetary shapes, not floating SQL money. This is not a certification of all current PHP arithmetic or later schema additions. | Preserve scales/rounding/AED and PKR separation. Targeted amount/rate/quantity boundary contracts remain open. |
| R08 — keys and consistency (P2) | Assessment found no missing PKs/type mismatch/migration-name drift at its observed baseline; eight bounded samples were clean. | No forced uniqueness/deduplication or exhaustive current orphan-free claim. Any new invariant requires its own bounded evidence and migration review. |
| R11 — usage/retention (P3) | No table has been demonstrated redundant by the accepted assessment. | No table/column deletion. Usage and retention proof remains a prerequisite. |

The report's numbering includes future-phase proposals; this PR does **not** start B9.2/B9.3 or adopt their unapproved work. Outstanding design/workload/data-certification gates are explicitly unresolved, not silently counted as fixed. Further B9.1 disposition should select a justified individual finding, not restart metadata collection or assume missing evidence proves corruption.

## Smallest implementation and validation

Only `ProductMatchService` changes behavior: the real validation result used to choose the first active valid recipe supplies its summary without a second validation call. No new service, persistence, cross-request cache, permissions, stock writer or workflow is introduced. The main risk is accidentally reusing invalid/stale results or changing recipe order. The focused regression uses the real validator with a stale preferred recipe before the valid recipe, checks unchanged summary/buildability and no stock/reservation writes, then changes stock and recipe version between searches on the same matcher instance to prove fresh evaluation and null invalid summaries. Existing product matching tests retain employee activation, permission revocation, responsibility scope and financial-field exclusion checks.

Local focused suite: **11 tests / 68 assertions PASS** on disposable SQLite. The single invocation-count regression against unchanged Staging application code fails as expected: the rejected preferred recipe is validated once, but the selected recipe twice instead of once. The corrected candidate passes without weakening the count or business assertions. Locked Pint formatting, verification and the staged hook passed. This measures validator invocations, not a SQL or production latency improvement.

The same test file is added to the existing mandatory ERP workspace MySQL job. Exact release declaration and mandatory final-head CI remain required; hosted results belong in the PR. No unrelated suites/builds/audits are run locally. Accepted baseline evidence is reused only for unchanged contracts; mandatory final-head CI still runs normally.

## Release/recovery boundary

Draft Staging PR only. Zero migrations, no package versions/assets/settings/data changes. Applied migrations and release guards remain unchanged. No merge/deployment/Main writes are authorized. If later approved, use the existing guarded Staging release with fresh identity/baseline/recovery evidence; do not copy Main data or assets. A regression requires stopping promotion and a separately reviewed code correction/revert; no SQL restore, data repair, role change or automatic retry. Weather, Health Center, separate portals, Technician QC and Owner-only finances stay outside the code delta.
