# B9.4A — application read performance and integrity

## Candidate and boundaries

Base: Staging `110b8bc18570aa72438c5604631ec7dee6c2e1c9`.
Canonical design: B9.2/B9.3 `a0120201beee986fdac13a7bf63ad283f42cf5fb`.

This candidate batches the existing Stock Adjustment holder-visibility query over the current page IDs, then eager loads allocation balances and accounts only for authorized rows. It does not change the underlying visibility predicate, operational writers, reservation logic, financial selection or stored snapshots. No migrations, dependency changes, scheduler activation or remote data changes.

## Coordination gate

Operational PR #294 (`codex/main-websales-qc-trn-stock-scope`) owns restricted employee Stock Adjustment policy, including `InventoryAdjustmentScopeService`. This performance PR does not duplicate that policy or import its invoice/QC/schema changes.

Both branches touch `StockAdjustmentGridPage::rows()`. When integrating, apply #294's canonical restricted predicate BEFORE the holder batch prefetch, exclude restricted rows from other-holder eager loading, and retain its own-employee label fallback. Its restricted row-status refresh also requires measurement after integration. Do not resolve the overlap by retaining broader pre-correction employee access or inventing a second scope service. Re-run restricted-account regressions on the combined candidate before release.

## Focused measurements

The accepted B9.3 operational read-path baseline was 26 queries for 10 rows and 46 for 20. Those server timings are not comparable with disposable CI elapsed times.

The added test measures the actual `StockAdjustments::rows()` Owner and responsibility-scoped Manager paths at 10 and 20 rows with shared allocations and exactly 82 active reserved units. Owner budgets are <=10 queries at both sizes; both roles must have bounded growth (difference <=1). Fixtures and query logs are disposable and contain no production/customer data. The same measurement runs against unchanged baseline application files. A baseline budget failure is expected and must be backed by measured evidence; all candidate assertions remain enforced.

Seven HTTP initial documents and the Dashboard service are profiled separately. HTTP measurements include the Laravel test kernel and server render, exclude network/assets/browser rendering, and may exclude deferred Livewire work. They are not production latency measurements or proof of a form's final usable time. Query counts and summed DB query durations are recorded alongside elapsed server time.

The read tests fingerprint physical inventory, allocations, reservations, reservation lines, movement/allocation events, adjustments, orders and invoice snapshots before and after. Existing InventoryAdjustment regressions cover writers, idempotency, authorization, receipt identity and reservation preservation.

Evidence: GitHub workflow `B9.4A Read Performance QA`, MySQL 8.4 and SQLite artifacts `b94a-*-evidence`. Final results and timings must be reviewed before readiness; no passing or speedup claim is made in this initial candidate.

## Remaining assessment

Only the holder N+1 is confirmed for optimization in this candidate. Do not change the other six areas solely on query count: distinguish repeated authorization, scoped aggregation and deferred forms from actual redundant work. Record representative counts and repeated query fingerprints before proposing further changes. The separate operational correction remains an integration/release dependency.

## Guarded Staging deployment and rollback plan (not authorized for execution)

1. Keep the PR draft until focused and existing applicable hosted checks pass on its exact final SHA, local test limitations are disclosed, and overlapping employee-scope changes are reconciled.
2. Verify current GitHub/live Staging identities separately and the full live-to-candidate diff. Require zero migration/dependency changes; stop on drift or pending migrations. Keep analytics capture/read/hourly flags unchanged and disabled.
3. Obtain Owner release approval. Use the documented guarded Staging release procedure, fresh checksum-verified backup, exact expected previous/approved SHAs and an available previous release artifact.
4. Deploy only the approved merged SHA; check maintenance exit, deployed commit, health/login, authorization and read-only Stock Adjustment views.
5. Roll back code to the verified previous release through the same guard if necessary. No database rollback, inventory rewrite or permission workaround is required or permitted by this change.
6. Main is excluded. Never deploy or run test fixtures on either VPS as part of performance validation.

## Local SQLite checkpoint

Matched baseline: Owner 26/46 queries; responsibility-scoped Manager 16/26 at 10/20 rows. Candidate: Owner 8/8; Manager 7/7. The 32 focused tests passed with 284 assertions before the additional blank-order optimization. Plain Staff without inventory.view is explicitly rejected; no fixture privilege grants or application permission changes.

The seven-document profile confirmed 14 empty product-condition lookups during blank Sales Order creation. containsRenewed now returns false without SQL for an empty product-ID set; nonempty inputs still use the existing QC requirement service unchanged. Added empty/new/renewed regression and existing confirmation/QC authorization checks must pass on the final candidate.

Product list rendering also issued 90 product-existence authorization queries across the visible records. Those checks remain intact: batch authorization design must preserve fresh canonical scope checks, and a memoization shortcut is not assumed safe. Other repeated templates include UI preferences, login-security reads and Dashboard counts; no speculative optimization or cross-request permission cache is introduced.

OrderForm also appears in operational PR #294, but its reviewed edits are customer-TRN fields/reset at separate hunks. Preserve both when integrating; this candidate changes only the empty condition lookup.

Local elapsed times are sensitive to cold Blade compilation/Windows filesystem overhead. They must not be represented as production latency or a guaranteed percentage speedup. The full measurement report and hosted final-head status remain pending.

The disposable MySQL database is named `tpz_renewed_direct_ship_test` to honor the existing shipment suite's exact-name/8.4/no-outer-transaction guard. The B9.4A bootstrap also requires this exact name (rather than a broad test-name pattern). Shipment regressions run after rolled-back read/baseline profiling, on MySQL only as required by their unchanged guard. Synthetic accounts use unique approved-domain emails, so HTTP profiling exercises the normal login policy without a legacy Owner-ID exception.
