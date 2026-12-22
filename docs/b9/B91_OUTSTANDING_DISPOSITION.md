# B9.1 outstanding findings — focused Staging disposition

Originally reconciled against Staging `7cf3b2ce67a936c442c13be88c2ff6aa03988ea1`; disposition refreshed 21 December 2026 against verified GitHub Staging `04ae32fcb4ca28d7cc9c327cfc20fc37c9fde924` and Main `0ab8dfb13fad08cfb79ae4a592520710e36637bf`. Source assessment: [accepted B9.1 report and published evidence](https://github.com/adiljaved104-hub/tpz-erp/blob/1b377a59e3757f66ab737b866a18350e1a3c0406/docs/b9/B91_DATABASE_ARCHITECTURE_REPORT.md), audit branch `audit/b91-database-architecture-20261210`. That report's physical-schema measurements remain tied to its 10 December observation; they are not a current Main/Staging schema certification. No new remote audit or business-record inspection was performed.

## Consolidated authorization and accepted R01 update

On 22 December 2026 the Owner accepted PR362 Staging at `cf0bf272d729c00d0766ba057c087e006a188833` and authorized an evidence-led consolidated B9.1/B9.2/B9.3 workstream. The earlier deferral/draft gates below are historical and are superseded by [the implementation-linked reconciliation and acceptance](CONSOLIDATED_WORKSTREAM.md). This does not authorize Main integration/deployment or historical/destructive changes. R10 remains closed; accepted schema samples are not rerun or relabelled as current certification.

## Prior release closure

B7.8 is closed following the Owner-run Main deployment and Owner attestation that all browser acceptance passed at `d737b58b18fb6b3b41eacfac41ce774ec51121f4`. Canonical deployment receipt SHA-256: `819eba613b7235bf3a2856c4835012649a83d46f93132b64037a7508497864d8`. The receipt reports fresh paired backup verified, zero migrations, scheduler/workers restored, maintenance inactive, clean worktree, Weather/Health preserved and Staging unchanged. This records Owner evidence, not new agent browser testing. Original stopped-window and recovery receipts remain retained in the release package.

## R10 Main acceptance and closure

Owner Main browser acceptance passed after PR360 deployed protected merge `0ab8dfb13fad08cfb79ae4a592520710e36637bf`. **R10 is closed for the accepted request-scoped duplicate-validation correction.** See [the acceptance, receipt identities and reused validation](PR360_MAIN_ACCEPTANCE.md). Other findings remain gated; this does not close the whole B9.1 assessment or start B9.2/B9.3.

## Prioritized reconciliation

| Finding | Current evidence / disposition | Action in this batch / remaining gate |
|---|---|---|
| R01 — immutable temporal facts (P1) | `StockMovement::booted()` still rejects updates/deletes; issued snapshot contracts remain preservation requirements. | No historical rewrite. The proposed field-level temporal contract remains open for an individually scoped follow-up; no blanket certification. |
| R02 — inventory domains (P1) | Current inventory/allocation/reservation services and their regression suites remain separate. The old bounded samples are reused only as historical evidence. | No stock/valuation writer change. Full zero-difference/concurrency evidence is required before any future domain cutover. |
| R09 — measured reads / history cap (P1) | `InventoryHistoryService::MAX_ROWS` remains 10,000 and its readers fail closed above the cap. Existing mandatory B77 CI covers the history tests. B9.4A's documented holder batching already addressed that separate confirmed path. | Preserve the cap and reuse accepted evidence. No new indexes, telemetry, broad benchmark or graph workaround. |
| R12 — governed slices (P1) | Existing release validator, immutable-migration rule, scoped services and protected Staging review remain applicable. | This batch records R10 closure and remaining B9.1 gates only; documentation-only, with no application change or DDL/backfill/cutover. Wider contract roadmap remains open; B9.2/B9.3 remain deferred. |
| R10 - repeated recipe validation (P2), CLOSED | PR359 corrected Staging; PR360 promoted the identical service/regression to Main `0ab8dfb1`. Owner Main browser acceptance passed. | Accepted request-scoped reuse preserves first-valid ordering and fresh evaluation across searches. No new correction remains for this reproduced issue. Relationship/query profiling is not claimed complete; no live latency or SQL N+1 claim. |
| R03 — catalog compatibility (P2) | `Product::displayBrandName()` and `displayCategoryName()` still prefer relations and retain text fallback. | Preserve both forms; canonical-reader cutover remains gated on domain/unknown-value contracts. No title/ID rewrite. |
| R04 — 29 unconstrained identifiers (P2) | Accepted classification distinguishes polymorphic/logical and opaque/external identifiers; session and notification linkage lifecycles still require decisions. | No guessed FKs or cascade. Complete individual writer/target/lifecycle decisions before proposing a constraint. |
| R05 — eight overlap candidates (P2) | Accepted report explicitly did not establish unused indexes. | No index removal/addition. Specific workload/plan and FK-support evidence remains required. |
| R06 — mutable JSON candidates (P2) | Existing recipe/slot/component/source-line domains remain in use; historical snapshots are not relationalization defects. | No new parallel domain or inferred backfill. Identity/lifecycle/ownership gates remain open. |
| R07 — precision contracts (P2) | Accepted SQL inventory found DECIMAL monetary shapes, not floating SQL money. This is not a certification of all current PHP arithmetic or later schema additions. | Preserve scales/rounding/AED and PKR separation. Targeted amount/rate/quantity boundary contracts remain open. |
| R08 — keys and consistency (P2) | Assessment found no missing PKs/type mismatch/migration-name drift at its observed baseline; eight bounded samples were clean. | No forced uniqueness/deduplication or exhaustive current orphan-free claim. Any new invariant requires its own bounded evidence and migration review. |
| R11 — usage/retention (P3) | No table has been demonstrated redundant by the accepted assessment. | No table/column deletion. Usage and retention proof remains a prerequisite. |

The report's numbering includes future-phase proposals; this PR does **not** start B9.2/B9.3 or adopt their unapproved work. Outstanding design/workload/data-certification gates are explicitly unresolved, not silently counted as fixed. Further B9.1 disposition should select a justified individual finding, not restart metadata collection or assume missing evidence proves corruption.

## Accepted R10 implementation and validation (historical)

Only `ProductMatchService` changes behavior: the real validation result used to choose the first active valid recipe supplies its summary without a second validation call. No new service, persistence, cross-request cache, permissions, stock writer or workflow is introduced. The main risk is accidentally reusing invalid/stale results or changing recipe order. The focused regression uses the real validator with a stale preferred recipe before the valid recipe, checks unchanged summary/buildability and no stock/reservation writes, then changes stock and recipe version between searches on the same matcher instance to prove fresh evaluation and null invalid summaries. Existing product matching tests retain employee activation, permission revocation, responsibility scope and financial-field exclusion checks.

Local focused suite: **11 tests / 68 assertions PASS** on disposable SQLite. The single invocation-count regression against unchanged Staging application code fails as expected: the rejected preferred recipe is validated once, but the selected recipe twice instead of once. The corrected candidate passes without weakening the count or business assertions. Locked Pint formatting, verification and the staged hook passed. This measures validator invocations, not a SQL or production latency improvement.

The same test file is added to the existing mandatory ERP workspace MySQL job. Exact release declaration and mandatory final-head CI remain required; hosted results belong in the PR. No unrelated suites/builds/audits are run locally. Accepted baseline evidence is reused only for unchanged contracts; mandatory final-head CI still runs normally.

## Original R10 Staging release/recovery boundary (historical)

The following was the original PR359 preparation boundary, not the current deployed status. The later protected promotion/deployment and Owner acceptance are recorded above.

Draft Staging PR only. Zero migrations, no package versions/assets/settings/data changes. Applied migrations and release guards remain unchanged. No merge/deployment/Main writes are authorized. If later approved, use the existing guarded Staging release with fresh identity/baseline/recovery evidence; do not copy Main data or assets. A regression requires stopping promotion and a separately reviewed code correction/revert; no SQL restore, data repair, role change or automatic retry. Weather, Health Center, separate portals, Technician QC and Owner-only finances stay outside the code delta.

## Post-R10 disposition and next batch

The current draft Staging batch changes documentation only. No additional application defect was established by the accepted assessment plus this bounded source reconciliation. Do not invent a fix to consume the remaining finding numbers.

- **P1 R01:** retain the existing model-level movement immutability and issued-document controls; field-level temporal decisions remain an unapproved design gate, not a database-wide immutability certification.
- **P1 R02:** preserve separate physical/custody/reservation domains and existing scoped writers; any cutover still requires its own zero-difference/concurrency evidence. No new reconciliation or stock repair was run.
- **P1 R09:** preserve the existing 10,000-row fail-closed history guard and accepted holder batching. No observed expensive query justifies an index or telemetry change in this batch.
- **P1 R12:** existing protected release slices remain enforced. Recording this disposition does not approve the later normalization roadmap.
- **P2 R03/R04/R06/R07/R08:** unknown/fallback semantics, identifier lifecycles, independent JSON identity, precision boundaries and uniqueness require individual domain/evidence decisions. None is a current authorized schema correction.
- **P2 R05 / P3 R11:** no demonstrated unused index or redundant table; preserve all structures pending workload, FK-support, usage and retention proof.

Targeted current-source references: `app/Models/StockMovement.php::booted`, `app/Models/TaxInvoice.php::booted`, `app/Models/Product.php::displayBrandName` / `displayCategoryName`, `app/Services/Dashboard/InventoryHistoryService.php::MAX_ROWS`, and transaction/lock/idempotency checks in `app/Services/Accounting/AccountingLedgerService.php`. They substantiate these limited preservation observations only. The accepted 10 December physical-schema measurements and bounded samples have not been rerun or relabelled as current live certification.

**Next implementation gate:** select a demonstrated defect within an individually authorized scope, or separately authorize the specific deferred B9.2 design / B9.3 evidence work it needs. B9.2/B9.3 are not started here. No application tests, builds, package installation, new audit, database reads or business writes were necessary for this documentation-only update. Hosted mandatory CI/Pint and the unchanged release policy still apply.
