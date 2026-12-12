# Main operational hotfix — 11 December 2026

This candidate addresses mixed Web Sales source loss, Stock Request response/retry handling, and automatic Sales Order invoice dates. Main deployment and historical reconciliation require separate explicit Owner approval. No Main business records have been changed.

## Verified baselines

- GitHub Main: `0f26a0b1a1686fe4008706f323d8b21561bac1be`, fetched directly from origin. Isolated branch: `codex/main-operational-hotfix-20261211`.
- Deployed Main: `d9bdb88f301b91a2076d565efd62f642f2cb8d0b`, independently read using SSH from `/var/www/tpz-erp-uat`. This is the deployed PR #298 release, retained in full.
- Intervening GitHub commits `0f842883` and `0f26a0b1` are PR #303's CI/governance installation plus its two test-harness repairs: no application, schema, dependency or asset delta. PR #303's accepted CI candidate passed its consolidated regression and Pint checks. No new push check exists on the merge commit because ERP CI is PR/manual triggered.
- Main environment is the existing deployment helper's `uat` profile: branch `main`, database `tpz_erp_uat`, URL `https://tpzerp.cloud`.

## Read-only Main investigation

Queries ran inside a MySQL-enforced read-only transaction and rolled back. No shipment, transfer retry, invoice regeneration, reconciliation, migration or backup was executed on Main.

| Order / item | Actual Main evidence |
| --- | --- |
| SO-2026-000674 / order 659 | Pending review; creator/handler 11 (reported M Anas). |
| Item 662, TPZ-000257 × 1 | Manual supplier-direct line 24, pending sourcing; AED, valid positive recorded cost and purchase date; supplier master optional. No linked purchase, receipt, delivery posting or fulfillment. Main warehouse quantity 0. |
| Item 663, TPZ-000033 × 1 | Existing physical product. No reservation, allocation attribution or consumption for this order. Source selection was not persisted. At investigation time Main inventory 12 held 11 units: account 3 Eesa Kah 6, account 11 Ahmad Ali 5. Availability is not evidence of the intended source. |
| SO-2026-000651 / order 637 | Pending review; includes a second line absent from the initial report. |
| Item 639, TPZ-000097 × 20 | Manual supplier-direct line 23, pending sourcing; AED, positive recorded cost, purchase date and supplier 1. No linked purchase/receipt/posting/fulfillment. Main warehouse quantity 0. |
| Item 640, TPZ-000408 × 15 | Existing physical product. No reservation or consumption for this order. Main inventory 611 had 66 units attributed to account 2 M Saad; the intended selected source is not recoverable from the saved order. |

All four products are New. Neither order has QC assignments or requires renewed-product QC for these current lines. Both orders already have issued invoices: order 637 → invoice 1982; order 659 → invoice 2012. These records are preserved. There were no order fulfillment, line fulfillment, manual shipment posting, reservation or allocation event records for either order. Morph-qualified stock movement checks also found no order consumption; unrelated records sharing numeric source IDs were excluded.

SR-2026-000056 is completed. Request 56 / item 91 / source line 91 has execution 41 and exactly one execution line 66: inventory 460, TPZ-000353 × 1, source account 4 Asif Hameed → destination account 11 Ahmad Ali. Allocation event 1979 records the same one-unit transfer, at database timestamp `2026-12-11 13:13:43`. Physical inventory remains 2, reserved 0; the two accounts hold 1 each. This was an allocation transfer, not a physical stock movement. Global read-only checks found zero negative or overreserved physical/allocation rows.

The daily Main application log has no exception matching that execution. The initial diagnostic encountered a wrong invoice foreign-key name; its diagnostic-only exception at 13:28 was corrected to `source_order_id` and is not the reported application failure. Privileged HTTP access-log inspection was unavailable (`sudo` required a password). No historical Livewire response body was available, and the supplied screenshot has not arrived in accessible attachments. Therefore the exact original HTTP/browser failure is not proven.

## Causes and corrections

1. A manually sourced line sends the entire Web Sale through `saveDraft()`. That path discarded physical lines' selected `allocationSources`; shipment later called `reserveDraft()` with no saved source map. The default allocator uses the acting employee/team/shadow account, so an otherwise authorized explicitly selected other-employee source is lost. The Products UI read only reservations and described supplier-direct lines as having no allocation source.

   New mixed orders record validated per-line source maps and selector identity while still Draft, in the same transaction as the order/manual lines. Automatic selection uses only the normal own/team/shadow candidates; it does not search unrelated holders. Multiple lines cannot over-plan one account. Shipment revalidates each recorded source and current availability. Valid exact existing reservations are reused; inconsistent or orphaned consumption is blocked for review. Supplier-direct lines retain their authorized atomic purchase/direct-receipt workflow and never reserve warehouse stock. Exact existing manual postings are reused after provenance validation, even with a new shipment key. Renewed QC remains in the canonical fulfillment path. Existing invoice services are not called by this correction.

2. Normal disposable Livewire execution succeeded, closed the modal, notified success and rendered Completed. A concrete defect exists on a repeated workspace submit: the cleared pending ID and Completed status fail pre-execution checks with 403 after the prior commit. Owner partial transfers also generated a fresh operation key on each click, allowing repeated contributions from a stale confirmation. Completion notification errors occurred outside the transaction and could be reported as execution failures.

   Authorized completed retries now return the existing execution. Owner confirmations retain a server-locked operation key, including partial-contribution retries. Every replay still checks current authorization and full operational scope; new source decisions still require a new confirmation. Successful actions refresh stock counters, clear confirmation state and render status/actions from current records. Post-commit completion notification failure is logged without changing the committed execution result. These reproduced paths explain misleading failure possibilities, but are not claimed as forensic proof of SR-000056's original browser error.

3. `TaxInvoiceService::createForMarketplaceOrder()` explicitly used the current date. It now supplies the selected saved `order_date` to immutable invoice issuance. Actual `created_at`/`issued_at`, shipment-derived Supply Date, invoice numbering, TRN, VAT, paid status, stamp, eligibility and bilingual template are retained. The PDF label is `Invoice Date`. Existing issued invoices are adopted/reused and never rewritten. Manual invoice creation and the separate Web Sales Generate Invoice action are unchanged.

## Schema and recovery

Only migration `2026_12_11_150000_add_stock_source_snapshot_to_order_items` is added. It adds nullable JSON `order_items.stock_source_snapshot`, without backfill or historical updates. Old-code inserts omit the nullable field safely. Existing migrations, environment files and dependency locks are unchanged. Rollback refuses to remove recorded source evidence. Preferred recovery is an Owner-reviewed forward code recovery retaining this migration and column; never reset Main or restore a database automatically.

## Validation and release

Disposable SQLite bootstrap creates a new empty file per process and runs ordinary migrations, then marks the schema ready for transactional tests. It never invokes a database reset. MySQL invoice tests use a newly created local `tpz_marketplace_invoice_b6_test` database on MySQL 8.4.3, committed synthetic records and the production reference guard. No PHPUnit is run on an operational VPS.

The consolidated ERP operational owner includes the mixed-sourcing and Stock Request suites. Automatic invoice tests remain owned by the existing invoice batch. Release validation and all required ERP/Pint gates remain enforced; no historical guard is waived or weakened.

Focused evidence covers both actual line combinations (direct 1 / physical 1 and direct 20 / physical 15), physical quantity 20, own stock with another authorized shipper, exact other-employee attribution, restricted source labels, revoked permission, missing historical sources, existing reservations/manual postings, renewed QC rollback, invoice preservation, complete/partial Stock Request retries, post-commit notification failure, and backdated invoices on all three enabled marketplaces. Final counts and submitted-commit CI links are recorded with the PR/release checkpoint.

Final local sourcing/Stock Request run: **29 tests / 239 assertions passed**. Final three backdated marketplace cases: **3 tests / 39 assertions passed** on MySQL 8.4.3. Five other focused invoice lifecycle/manual-adoption cases passed in the earlier invoice run. The three new backdated cases initially exposed the template's lowercase `Invoice date` label; after aligning it to the requested `Invoice Date`, only those affected cases were repeated. The earlier missing-average-cost fixture was corrected without weakening production costing validation. Locked Pint is version 1.30.3, matching `composer.lock`. Submitted-commit CI and Staging verification remain release checkpoints, not implied by local passes.

Initial submitted-commit consolidated CI passed the new operational hotfix owner and the other operational/invoice/authorization owners, but caught an existing reserve → release → reserve regression introduced by the new reservation reuse check. The corrected check treats properly released history with no live attribution/consumption as eligible for a new reservation, while still blocking inconsistent or fulfilled evidence. The existing `Workspace209Test::test_complete_order_release_is_idempotent_preserves_physical_stock_and_can_be_reserved_again` is the focused regression. A separate product-display job failed before PHP tests on an external font-fetch connection timeout. Neither failure is waived; the corrected submitted commit must pass its required gates.

Coordinate a separate integration from the latest Staging head and cherry-pick only this hotfix. Preserve Staging's existing H3 changes there; do not merge Staging history into this Main candidate. Confirm release reservations and live/GitHub identities again before any integration or deployment. Staging migration and inventory behavior require a reviewed, explicitly authorized release, not the low-risk auto-deployment path. Capture Staging health and read-only UI acceptance after integration; do not execute the affected Main records.

After Staging validation and explicit Owner approval, integrate the exact reviewed Main candidate through the protected PR process. The live expected baseline remains `d9bdb88f...` unless independently reverified otherwise; do not substitute GitHub's CI-only head as the live baseline. Use the unchanged guarded deployment helper with the exact approved commit, expected live SHA, one expected migration and `-DataChange`. Its backup/verification, maintenance, identity, ancestry, permissions, migration-list and health safeguards remain required. Assets are unchanged. Recheck no pending migration, clean deployed SHA, maintenance inactive and health/login HTTP 200. No Main release is authorized by this document.

Historical sourcing correction is separately planned in [the reconciliation proposal](main-operational-hotfix-reconciliation-20261211.md).
