# Main release candidate: Web Sales QC, Customer TRN and adjustment scope

Baseline: `98eede6d7acb102504eae920ef3b11fb74d362c5` (verified Main and production).
Branch: `codex/main-websales-qc-trn-stock-scope`.

## Changes for review

- Web Sales creation offers the existing explicit renewed QC override, requiring the Web Sales override permission, a reason and accepted waiver. Normal Save & Confirm still reserves stock for QC dispatch. New products retain their existing completion workflow. Creation and replay use the existing transactional reservation and fulfillment implementation, with Web Sales delivery metadata retained.
- Marketplace and Web Sales order invoice metadata stores one optional Customer TRN per order. Nonempty input must be 15 ASCII numeric digits. Issuance copies it to the existing invoice customer TRN snapshot and PDF field. Empty TRN does not affect automatic invoice eligibility; customer name, address and every invoice product description remain necessary. Product catalogue titles and historical invoice snapshots are not rewritten.
- Restricted adjustment users see their own custody and can adjust only their existing employee allocation, with reserved quantities protected. Owner/Admin and explicit shared warehouse holder adjustment capabilities retain their existing authority. Linked GRN references cannot credit or debit another holder through a restricted request.

## Migration proposal — operational execution requires Owner approval

`2026_12_10_120000_add_invoice_customer_trn_to_orders.php` adds only nullable `orders.invoice_customer_trn VARCHAR(15)`. No backfill, data update, dependency upgrade, invoice change or other migration is included. Existing rows read as NULL. The existing `tax_invoices.customer_trn` column and bilingual PDF layout are reused.

The migration is rehearsed only on disposable GitHub CI schemas as part of requested regression QA. Do not execute it against Staging or production until the proposal has been reviewed and Owner approval has been recorded. Its down migration drops the new column and would discard newly recorded TRNs; prefer reverting application code while retaining the nullable column if release recovery is necessary.

## Guarded release procedure — preparation only

1. Review the PR, focused CI artifacts, code/security reviews and migration proposal. Obtain Owner approval for the exact candidate SHA, target and migration.
2. Re-read current production Main SHA and migration status. Stop if the baseline differs; reconcile and rerun focused QA on a new candidate. Do not pull or merge Staging, H2 normalization or H3 workspace work.
3. Take a verified database backup and retain its checksum and restore instructions, current code SHA, migration list and asset manifest. Use the existing guarded PowerShell release tooling; do not run ad hoc SQL or a broad unreviewed migration set.
4. Permit only the reviewed additive migration, fail on any unexpected pending migration, retain the release log and stop on any failed stage. Never reset a database or overwrite environment configuration.
5. Verify authorized/denied QC override, retry idempotency, Web Sales Delivered transition, optional/valid TRN in a stamped Paid PDF, missing-title invoice suppression, and employee 3-of-10 adjustment scope. Verify physical/allocation reconciliation and reserved stock protection using approved synthetic UAT records.
6. No production release is authorized by this document. Main merge and deployment remain gated on Owner approval.
