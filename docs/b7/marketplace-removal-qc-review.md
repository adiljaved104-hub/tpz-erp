# Marketplace Removal QC review

PR #252 remains draft. Checkpoint `8602341eaec678fb0cda90008643fd6495d6da08` was not an ancestor of reviewed candidate `5f42e699993379915f43afbdc65a1a973938e14c`, and its QC helper/search/options/indicators were absent. Its exact five-file patch was applied selectively rather than merging its older branch. Newer allocation-service dispatch calls and allocation regression tests remain intact.

## Implemented correction

- Shared remaining-QC helper preserves the existing received-quantity ceiling and linked-return inspection checks. The locked posting transaction rechecks the same ceiling.
- Fully inspected/unreceived lines are excluded from the searchable QC product selector. Labels include SKU, full title, recorded specifications and remaining QC quantity.
- Classic and B7 embedded Process pages use the same original page; a stale mounted form cannot produce a second QC posting.
- Requested, Dispatched, Received, Pending Dispatch, In Transit, QC Completed and Pending QC are distinct indicators. No request quantity is represented as proof of physical receipt.
- The displayItems projection includes customer_return_item_id so an inspection through the Customer Return route also removes the linked item from the removal QC UI.
- Existing whole-removal dispatch/receipt workflow, authorization, reference preallocation, stock/value posting, allocation ownership and audit history are unchanged. No partial dispatch or partial receiving was added.

## Focused validation

MySQL 8.4 focused QC/allocation/dispatch/receipt run: 9 tests, 95 assertions PASS. This covers partial and completed inspection classification, Classic/embedded searchable options, stale forms, linked Customer Return inspection, duplicate dispatch, source allocation posting and atomic dispatch/receipt rollback. Diagnostic SQL/schema and unchanged-inventory test: 1 test, 19 assertions PASS, including MySQL rejecting a no-op write inside the read-only transaction. Final combined run: 10 tests, 114 assertions PASS. Both PowerShell scripts parse successfully; embedded diagnostic PHP passes syntax validation.

The exploratory full 20-test Marketplace Return workflow run was not green: six legacy disposition paths fail because disposition appends `-sellable` or `-non_sellable` to a UUID while the existing posting_key column is 36 characters. The old candidate test was replayed from `5f42e699` against disposable MySQL and reproduces SQLSTATE 22001 / MySQL 1406 in the unchanged disposition method. One additional checkpoint assertion initially compared MySQL's aggregate string with an integer; its numeric assertion is corrected. No failing legacy test is deleted or weakened, no SQL mode is relaxed and no historical migration is edited.

The new linked-QC fixture uses a valid short service idempotency token to exercise that existing supported path without changing production code. This does not establish that UUID-based disposition creation is safe. Separate Owner direction is required for that pre-existing defect; it is not silently bundled into this QC correction. The focused CI group is explicitly scoped and does not claim a full legacy-suite pass.

## Read only Main UAT diagnostic

Use `scripts/diagnostics/Read-TpzUatMarketplaceRemoval.ps1`. It is self-contained and fixed to `MRV-2026-000002` / `TPZ-000216`. Default expected Main/UAT commit is `8dc2f4343ac8a9667a6ee5175924fd25d3c76044`; only supply another verified deployed SHA after independently confirming it. Drift, wrong host/repository/database/branch, dirty worktree or maintenance mode stops collection.

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\Read-TpzUatMarketplaceRemoval.ps1
```

The override is process-only. It uses the existing strict-host-checked SSH key and never installs dependencies, boots Laravel providers, invokes Artisan, writes server files, changes permissions, migrates, dispatches, receives or corrects inventory. PDO reads the existing connection settings into memory without printing credentials. All SELECTs run under a consistent read-only MySQL transaction, ended with ROLLBACK. A 15-second per-query limit and 2,000-row output limit fail rather than silently truncate evidence. A missing target is not reported as success.

Evidence includes lifecycle events, requested/dispatched/received fields, linked inspection totals, physical inventories, immutable allocation events, stock/bucket movements, the full SKU ledger, other removal records for the SKU and activity history (morph alias and class name). The resulting local evidence folder is restricted to the executing Windows identity, and the SHA-256 is printed. Keep it private; do not attach raw business/audit output publicly. Collection success does not establish that any historical quantity is correct.

The script and SQL have been validated locally only. Main/UAT has not been queried in this revision. No real database or audit evidence establishing the reported six-versus-four difference has been obtained. Status remains **UNRESOLVED**. Do not restore, backfill, transfer or edit the four-unit discrepancy based on UI labels or synthetic tests.

## Release boundary

One unchanged Owner-approved Product metadata migration, zero dependency changes. No live data changes, production backfill, new stock pools, employee reassignment or financial activation. Use the final PR #252 candidate SHA as ReviewedCandidate in Prepare-TpzB7Staging.ps1, and only the separately approved actual Staging merge SHA as ApprovedStagingCommit. The script verifies their source trees match and permits exactly the one metadata migration. Do not run deployment before review; Main/UAT is not a deployment target.
