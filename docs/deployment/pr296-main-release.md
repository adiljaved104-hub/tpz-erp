# Main release preparation from accepted PR #296

## Baseline, accepted scope and isolation

Verified GitHub and clean live Main baseline: `98eede6d7acb102504eae920ef3b11fb74d362c5`.
Main preparation branch: `codex/pr296-main-release`.
Accepted, deployed and browser-approved Staging input: `9184fc98439d2dea79cf6f41512b6d512849bf62` (PR #296).
The Staging input's own baseline was `110b8bc18570aa72438c5604631ec7dee6c2e1c9`.

Only the application, resource, test and single migration delta of PR #296 is applied to Main. Staging history and unrelated H2/H3 source are excluded. Among those application files, only `SalesWorkspace.php` differs between the two pre-feature baselines. Main keeps its own implementation, with exactly one added DTO argument for Customer TRN. All other operational application/resource changes match the browser-approved Staging input byte for byte. No Main configuration, accounting/responsibility service, workspace runtime/support class, invoice design, frontend source or dependency file is replaced.

Included corrections: Web Sales renewed QC override and permission/waiver validation; optional per-order Customer TRN and immutable invoice snapshots; employee-only adjustment custody, reserved protection and backend authorization; authorized holder batching and empty-product condition lookup optimization; consistent customer snapshot across interleaved invoice edits; service/mobile/Web adjustment retries after exhausted custody with actor/payload/current-permission verification and no repeated stock/audit/reference/notification effects. Normal product, dispatch, delivery, allocation, reservation and management workflows retain existing services.

## Focused Main compatibility and reused evidence

Accepted Staging input passed 231 MySQL/SQLite test executions and 2,668 assertions, both migration rehearsals, locked Pint, code review and security review, then Owner browser acceptance. Those completed suites are not manually repeated wholesale.

The dedicated Main compatibility workflow verifies source parity, Main ancestry, exactly one added migration, identical pre-feature migration trees, zero dependency/configuration/H2/H3 delta and locked Pint. It builds Main's locked assets and Blade only in disposable CI. Targeted tests exercise Main's existing workspace entry points/permissions, classic and workspace TRN transport into an issued invoice, Web Sales customer snapshots, actual mobile/Livewire exhaustion retries, bounded holder reads and Main's seven initial documents. The existing form regression is strengthened with explicit order and invoice TRN assertions. No unrelated historical test or scope guard is changed.

All regression/schema work occurs on disposable GitHub databases. No test fixture, migration or business operation is run on Main. The unchanged historical Main label/Company Profile diagnostic failures and feature-specific migration/module guards must remain distinguished from functional results. Strict guards are not waived by Staging acceptance; review any Main candidate check failure explicitly.

## Single nullable migration proposal

`2026_12_10_120000_add_invoice_customer_trn_to_orders` adds only nullable `orders.invoice_customer_trn VARCHAR(15) DEFAULT NULL`. The file is identical to the approved Staging migration. Main and the prior Staging baseline have identical migration source trees, so completed MySQL/SQLite upgrade, old-code insert, targeted rollback/reapply and historical invoice/stock/accounting preservation evidence applies. Existing rows are not backfilled. Existing `tax_invoices.customer_trn` and bilingual invoice design are reused. No invoice snapshot is rewritten.

Main operational execution remains prohibited until final Owner approval for the exact candidate and migration. Before execution, require current Main migration status to have no unexpected pending migration; the guarded tool must allow exactly the one filename above and stop on any additional pending schema change.

## Guarded Main procedure — do not execute during preparation

The existing helper calls the deployed Main target `uat`: branch `main`, application `/var/www/tpz-erp-uat`, database `tpz_erp_uat`, public domain `https://tpzerp.cloud`. This environment name must not be confused with Staging. Main's identity and database must be independently rechecked before final release.

1. Obtain final Owner approval of the exact Main candidate, migration, CI findings and release window. Coordinate all other release chats; stop if any Main deployment/migration conflicts. Staging approval does not authorize Main deployment.
2. Reverify GitHub Main and live clean Main both equal baseline `98eede6d7acb102504eae920ef3b11fb74d362c5`. Stop on drift; preserve subsequent Main work and prepare a newly reviewed candidate rather than overwriting it.
3. Through the authorized process, promote only the exact approved Main-based candidate to `origin/main`, without force or bypassing branch protection. If promotion creates a different commit, refresh approval and required compatibility checks. This preparation does not perform that promotion.
4. From a clean local checkout of the approved candidate, run the existing unchanged `scripts/deployment/Deploy-TpzRelease.ps1` with `-Environment uat`, exact approved `-Commit`, `-ExpectedBaseline 98eede6d7acb102504eae920ef3b11fb74d362c5`, `-ExpectedMigrations @('2026_12_10_120000_add_invoice_customer_trn_to_orders')` and `-DataChange`. No new frontend source/assets are introduced; do not upload unrelated H3 assets.
5. The helper verifies host/path/branch/database, ancestry, remote exact SHA, clean worktree, unchanged dependencies and the precise pending migration set. It creates one pre-deployment database backup with retention dry-run, validates manifest/checksums with `erp:restore --verify-only`, and retains both logs before maintenance/code/migration steps. Independently retain backup baseline commit, latest migration, component filename/size/hash and private storage path. Backup verification is not a database restore.
6. Permit only the approved migration, then verify exact deployed SHA, nullable VARCHAR(15)/NULL default, recorded migration batch, zero pending migrations, cache/www-data permissions, unchanged environment and accounting activation, clean worktree, login and `/up` HTTP 200, maintenance INACTIVE and retained release log. Stop on any failed guard; do not rerun automatically.
7. Use read-only production checks during the technical release. Browser/business acceptance and any synthetic records require their own approved verification scope. Do not reship existing orders or mutate stock to prove a release.

## Recovery

Prefer a separately reviewed code-only rollback to the verified previous Main release, retaining the additive nullable TRN column and issued invoice snapshots. The rollback must use the established guard with the actual deployed SHA as expected baseline and an approved origin/main target; it is not an unchecked `git reset`, force push or database rewrite. Retain previous source/assets, backup/checksum, migration list and release logs. Old application inserts remain compatible with the retained nullable column.

If code-only recovery is insufficient, keep the application protected and seek separate Owner approval of a specific schema/data restoration plan. Dropping the column discards newly saved order TRNs; never run the down migration with new code active. Do not automatically restore a backup over later transactions, transfer stock, change permissions, enable accounting/H2 activation or rewrite historical invoices. The guarded helper deliberately does not automatically expose a partially migrated release.

No Main promotion, deployment, remote migration or rollback is authorized by this document. H2 migration/activation and unrelated H3 development remain separate.
