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

## Approved disposition posting key correction

Owner authorized this correction after reviewing `52d744b6`. The old generator produced 45-character sellable and 49-character non-sellable keys from 36-character UUIDs, overflowing MySQL CHAR(36). Its retry lookup also used `-non-sellable` while persisted enum values use `-non_sellable`. SQLite's unsized VARCHAR masked the overflow.

All posting_key definitions were audited in migrations and the disposable MySQL 8.4 information schema. Each MySQL column is CHAR(36), NOT NULL, with a single-column unique index named `{table}_posting_key_unique`:

| Table | Existing generation |
|---|---|
| purchase_receipt_items | UUID on receipt item creation |
| order_fulfillment_items | Preallocated fulfillment UUID |
| stock_transfer_items | UUID on transfer item creation |
| customer_return_inspections | Request UUID for first result; UUID for additional result |
| marketplace_return_removal_items | UUID on removal item creation |
| customer_return_marketplace_dispositions | Corrected deterministic UUIDv5 per request/result |

SQLite definitions retain NOT NULL UNIQUE and unsized VARCHAR, including bulk-removal rebuilds. Foreign keys and result/quantity checks remain unchanged. Inspection posting keys copied into damaged-stock idempotency remain unchanged. Stock movements reference disposition rows by immutable source type/ID, not by rewriting their keys. No other posting_key generator appends a suffix.

The locked Ramsey dependency already used in ERP provides UUIDv5. New keys use namespace URL and the fixed name `tpz-erp/marketplace-disposition/v1/{result}/{complete request key}`. UUID request tokens are canonicalized so uppercase/lowercase representations replay identically. The complete request token participates; no substring is truncated. Result names are domain-separated. The persisted key is a standard 36-character UUID and the existing unique index remains the final duplicate/collision barrier. Keep the namespace/version stable after release.

Fast retry lookup and the locked transaction recognize canonical keys and historical `-sellable`, `-non_sellable` and `-non-sellable` forms. Existing keys and records are never rewritten. Cross-item or changed-quantity key reuse is rejected. Existing authorization, item/return locks, stock/value posting, reference preallocation and transactional audit remain intact. New tests cover UUID retries, legacy keys, an interleaved retry after preflight, and rollback after a second-result posting failure. The race-window test is deterministic, not a production load test.

The short-token workaround was removed from the linked-QC fixture. All six original failing UUID tests remain unchanged. CI now runs the entire MarketplaceReturnWorkflowTest class without its former focused filter, alongside all existing B7 groups. No additional migration or dependency is required. Final exact results are recorded on PR #252.

## Read-only Main/UAT diagnostic (Owner reviewed)

Use `scripts/diagnostics/Read-TpzUatMarketplaceRemoval.ps1`. It is self-contained and fixed to `MRV-2026-000002` / `TPZ-000216`. Default expected Main/UAT commit is `8dc2f4343ac8a9667a6ee5175924fd25d3c76044`; only supply another verified deployed SHA after independently confirming it. Drift, wrong host/repository/database/branch, dirty worktree or maintenance mode stops collection.

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\Read-TpzUatMarketplaceRemoval.ps1
```

The override is process-only. It uses the existing strict-host-checked SSH key and never installs dependencies, boots Laravel providers, invokes Artisan, writes server files, changes permissions, migrates, dispatches, receives or corrects inventory. PDO reads the existing connection settings into memory without printing credentials. All SELECTs run under a consistent read-only MySQL transaction, ended with ROLLBACK. A 15-second per-query limit and 2,000-row output limit fail rather than silently truncate evidence. A missing target is not reported as success.

Evidence includes lifecycle events, requested/dispatched/received fields, linked inspection totals, physical inventories, immutable allocation events, stock/bucket movements, the full SKU ledger, other removal records for the SKU and activity history (morph alias and class name). The resulting local evidence folder is restricted to the executing Windows identity, and the SHA-256 is printed. Keep it private; do not attach raw business/audit output publicly. Collection success does not establish that any historical quantity is correct.

Owner reports the completed Main/UAT diagnostic confirms the stored and operational QC counts and that no pending QC remains; the QC eligibility defect is confirmed. Available database evidence does not establish an earlier requested quantity of 6. No historical quantities, stock balances or allocations were changed. Production diagnostic output is private and is not committed. Partial-dispatch/receiving quantity events, related idempotency and allocation-ledger reconciliation remain B7.1; the separate approved disposition posting-key correction is documented above and remains in B7.

## Release boundary

One unchanged Owner-approved Product metadata migration, zero dependency changes. No live data changes, production backfill, new stock pools, employee reassignment or financial activation. Use the final PR #252 candidate SHA as ReviewedCandidate in Prepare-TpzB7Staging.ps1, and only the separately approved actual Staging merge SHA as ApprovedStagingCommit. The script verifies their source trees match and permits exactly the one metadata migration. Do not run deployment before review; Main/UAT is not a deployment target.
