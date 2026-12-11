# Combined PR #294 / #295 Staging review

## Immutable inputs and isolation

- Staging/deployed baseline: `110b8bc18570aa72438c5604631ec7dee6c2e1c9`.
- PR #294 accepted implementation: `a9497244051adfc99739b1fecf93d96eb0631daf`, Main base `98eede6d7acb102504eae920ef3b11fb74d362c5`.
- Final-review invoice customer snapshot correction is backported to PR #294 at `afec32cb46b1a92dd9c8276822fbfb5608cc24d3`; the same two-file correction is integration commit `7845abb11ff9ed31f0e5c422719cea3c0fbd7e77`.
- PR #295 performance candidate: `299b2ff73f0c68f6a6b73fa9b17058a9f933a5e5`, based on the same Staging baseline.
- Integration branch: `codex/pr294-staging-integration`. Only feature commits are applied to Staging; Main history is not merged. Source PRs remain isolated; #294 receives only the reviewed invoice correction above. Existing H2/H3 files and history remain the baseline except #294's single TRN argument in `SalesWorkspace`.

## Final review correction

Code review found a customer snapshot race in Web Sales invoice generation: the TRN was reread after preflight while name/address came from preflight. The corrected service snapshots TRN under the same initial order lock as the other customer fields. A regression invokes the real authorized `updateDetails()` between preflight and issuance through reference allocation, verifies that the complete original customer's snapshot is issued while the order has the updated customer, and verifies immutable retry and unchanged stock. Existing reference-allocation transaction boundaries are preserved. [Review discussion](https://github.com/adiljaved104-hub/tpz-erp/pull/296#discussion_r4876309381).

Adjustment replay review also found that stock availability and entry-point custody filters could reject a committed submission after its employee allocation was exhausted. Existing submission keys are now checked before new-write stock validation. The service verifies the actor, payload, current adjustment permission, responsibility and own-account identity before returning the historical result. Mobile POST and Web Save All recognize an actor/inventory-bound posted key so they can reach that service despite depleted custody; new submissions retain existing selection/status checks and transactional stock authorization. The grid still excludes exhausted custody. Four cases exercise implicit/explicit accounts, exhausted/reserved stock, actual mobile POST and Livewire retry, forged payloads/actors and revoked permission, with no repeated stock, reference, audit or notification effects. These retry corrections belong to the combined integration and must be backported separately before independently promoting source PR #294.

## Stock Adjustment coordination

The [reviewed coordination contract](https://github.com/adiljaved104-hub/tpz-erp/pull/294#issuecomment-7593232114) requires employee custody to precede holder batching. The canonical adjustment projection now returns its own restriction decision with each row. Only unrestricted IDs enter #295's batch visibility and balance/account prefetch. Restricted rows retain own-employee labels and allocated/reserved quantities; other holders are not fetched. Owner batching remains unchanged. No mutable authorization cache is introduced.

Unselected row status returns `No Change` without a redundant quantity query. Selected rows still refresh the actor's canonical custody projection, and `saveAll` and the transactional adjustment writer independently reauthorize. Combined tests require physical-model input to respect own reserved stock, no other-holder relationship prefetch, bounded 10/20-row queries and unchanged inventory/accounting fingerprints. #295's empty-product condition short circuit is retained.

## PR #294 CI classification (exact source candidate)

Focused [run 48598914235](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/48598914235) passed **138 tests / 1,210 assertions**; [submitted-commit Pint](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/48598934612) passed. No successful source check was manually rerun during final preparation. Combined tests are required because the target source and overlapping adjustment read path change.

All seven failed PR workflows stop in feature-boundary checks before PHP application tests. Their existing guards are preserved. These are candidate scope rejections, not evidence of passing application tests and not seven reproduced baseline test failures:

| Failed run | Gate/evidence | Baseline comparison |
|---|---|---|
| [48598934531](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/48598934531) Product Display | Job 149339357063: zero schema/dependency delta from product-display base `302f9616…` | Workflow is unchanged from Main; the new TRN migration violates this feature's zero-schema contract. |
| [48598933783](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/48598933783) B7.7 | Job 149339354193: zero migration/order/invoice delta from PR base `98eede6d…` | Unchanged Main-to-Main delta is empty. #294 intentionally changes these modules and adds the TRN column. |
| [48598933796](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/48598933796) Web Sales cancellation | Job 149339353857: schema allowlist accepts only the 2026-12-02 marketplace invoice migration | Exact Main PR base has no new schema delta; TRN is outside this historical allowlist. |
| [48598933534](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/48598933534) Responsibility B1 | Job 149339353158: migration allowlist accepts only manual reservation metadata and marketplace invoice workflow | Exact Main PR base has no new schema delta; TRN is outside this historical allowlist. |
| [48598934121](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/48598934121) B7.1 | Job 149339356410: only removal-quantity-events migration permitted; order/invoice writers forbidden | Existing Main/Staging schemas lack the new TRN column. #294's intentional migration and writers violate this unrelated lifecycle boundary. |
| [48598934228](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/48598934228) Product Photo Import Main | Job 149339357379: zero migration/dependency delta from pinned `4ec8289e…` | The pinned-to-Main migration comparison is empty (`git diff --name-only 4ec8289e… 98eede6d… -- database/migrations`). Candidate TRN creates the intentional out-of-contract delta. |
| [48598934043](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/48598934043) Product Picture Upload | Job 149339356424: fixed migration allowlist from `9a2a150b…` excludes TRN | Existing approved historical migrations are allowlisted; the single new TRN migration is not. Frontend tests in this step report zero failures. |

Unchanged Main `98eede6d…` was separately checked by baseline job 149339282511 in run 48598914235: **31 tests / 192 assertions; three failures** in `WebSalesWorkflowV2Test`. Two assertions expect old full product labels instead of the existing compact operational labels. The third expects an authorization exception but reaches the Company Profile HTTP guard. These existing tests remain unchanged; the full baseline diagnostic is advisory only, while every candidate-specific assertion remains mandatory. The previously reported Accounting B2 `ai_assistant.manage_settings` registry issue is separate; do not attribute it to this candidate without exact target-baseline evidence.

## Single nullable migration and recovery

The complete Staging delta must contain exactly one **added** migration: `2026_12_10_120000_add_invoice_customer_trn_to_orders.php`. It adds nullable `orders.invoice_customer_trn VARCHAR(15)`, without backfill, invoice rewrite, stock or accounting change. No existing migration or dependency lockfile changes.

`RehearseCustomerTrnMigration.php` starts only on an empty named disposable MySQL schema or in-memory SQLite under `APP_ENV=testing`. It migrates the existing baseline, inserts synthetic legacy order/invoice/stock records, applies the single migration, verifies historical fingerprints and NULL defaults, inserts using old-code fields, round-trips a TRN, rolls back only that migration, checks preserved records and an old-code insert, then reapplies. Existing issued invoice TRNs survive. Schema rollback necessarily loses newly saved order TRNs; prefer code-only rollback retaining the nullable column. Do not roll the column back with new code active. Operational DDL remains subject to explicit Owner approval.

## Guarded Staging plan — not executed

1. Review the final combined SHA, focused hosted results, full baseline-to-candidate file list and this single migration. Source acceptance does not constitute deployment approval.
2. Obtain Owner approval for the exact integration candidate, Staging promotion and migration. No Main merge is part of this plan. Preserve the existing H2/H3 baseline; stop on any ref drift and rebuild/retest the integration if needed.
3. Promote the exact reviewed candidate to `origin/staging` only after approval. The deployment helper requires remote Staging to equal `-Commit`; an unmerged feature branch cannot satisfy that guard. If promotion creates a different merge SHA, review that SHA and refresh the command rather than substituting it silently.
4. Recheck live clean Staging SHA `110b8bc18570aa72438c5604631ec7dee6c2e1c9`, database identity `tpz_erp_staging`, exactly the approved pending migration, disabled analytics/accounting activation settings, and the release asset/tool prerequisites. The helper must make/checksum a backup before code or migration steps. Stop on any failed guard.
5. Use `scripts/deployment/Deploy-TpzRelease.ps1 -Environment staging -Commit <reviewed-integration-sha> -ExpectedBaseline 110b8bc18570aa72438c5604631ec7dee6c2e1c9 -ExpectedMigrations @('2026_12_10_120000_add_invoice_customer_trn_to_orders') -DataChange`. There are no new CSS/JS sources; existing H2/H3 assets remain the baseline. Do not build or upload unrelated assets.
6. After separately approved deployment, verify login/health, renewed override authorization and waiver, normal dispatch/delivery and retry safety, empty/valid/invalid TRN, per-order multi-product metadata and immutable issued PDF, missing-title suppression, restricted employee quantities/reserved protection, management reads and bounded query growth. Use approved synthetic UAT records only.
7. Recovery: approved code-only rollback through the established release guard, retaining the additive nullable column and invoice snapshots. No inventory rewrite, ownership transfer, permission bypass or automatic database restore. Any schema rollback or backup restoration needs a separate reviewed plan and approval.

No merge, deployment, remote migration, production write or B9 schema normalization is authorized by this document. Final code/security review and Owner Staging acceptance remain release gates.
