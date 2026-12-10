# B9.3 — Performance baseline and acceptance criteria

Assessment only. No application optimization, database change, logging activation or deployment was performed.

## Verified basis

Staging SHA: **110b8bc18570aa72438c5604631ec7dee6c2e1c9**, clean tracked worktree; database **tpz_erp_staging**. Captured 10 December 2026 through existing authorized Windows SSH access. An existing active Owner account supplied its normal application permissions in process; no permissions were granted or bypassed.

The probe used one MySQL READ ONLY transaction, rolled back at completion. It rejected any query other than SELECT/SHOW/EXPLAIN before execution. **Blocked write attempts: 0.** SQL bindings, identities, records, payloads and financial values were not exported. Query instrumentation was in memory for this process only.

These are **single in-process service/query samples**, not full HTTP/Livewire/browser latency or Main performance. Bootstrap/auth setup, middleware, Blade rendering, assets, network and browser work are excluded. Profiles ran sequentially in one process; later samples can benefit from warmed services/caches. Instrumentation adds overhead. Do not infer percentiles or compare the wall times as an optimization result.

## Measured results

| Existing read path | Page size | Queries | SQL ms | Wall ms |
|---|---:|---:|---:|---:|
| Dashboard `ErpDashboardService::forUser(today)` | n/a | 56 | 46.990 | 112.918 |
| Products resource base query/pagination | 10 | 4 | 4.080 | 9.562 |
| Inventory authorized location read/pagination | 10 | 4 | 2.120 | 5.325 |
| Sales Orders resource query/pagination | 10 | 5 | 5.110 | 8.429 |
| Stock Adjustment `rows()` | 10 | 26 | 23.070 | 35.384 |
| Stock Adjustment `rows()` | 20 | 46 | 19.990 | 36.502 |

[Machine-readable summary](performance-summary.csv). The exact timestamp, sanitized detailed fingerprints and tabular plain EXPLAIN outputs were saved in the Windows worktree at `.codex/b923-performance.json`. They are now published as [performance-detail.json](evidence/performance-detail.json). No query-plan values are reconstructed or invented here. The main Sales Orders plan is also recorded separately in [sales-orders-main-plan.json](evidence/sales-orders-main-plan.json).

## Confirmed finding: Stock Adjustment N+1 (B93-01)

`app/Filament/Pages/Inventory/StockAdjustmentGridPage.php:305-315` iterates each result row and invokes:

```php
$row->loadMissing('allocationBalances.account:id,name,status,is_system,employee_id,team_id');
```

Observed at line 309:

| Read | 10 rows | 20 rows |
|---|---:|---:|
| allocation-balance SELECTs keyed by one inventory | 10 | 20 |
| allocation-account SELECTs for each row's balances | 8 | 18 |
| Total query-path queries | 26 | 46 |

This is a confirmed row-dependent fetch pattern, supported by both actual query counts and the writer-free source path. The accounts query is absent where a row has no matching balances; it is not guaranteed to be exactly two queries for every possible row.

**Proposed fix, not implemented:** determine holder-visible IDs for the current page using existing authorization, then batch-load balances/accounts for only that authorized subset. Do not eager-load unrelated colleague stock and hide it afterward. Do not replace responsibility policies or grant stock actions. Employees need their own scope/performance cases; only the existing Owner context was measured here.

**Acceptance:** at most **10 queries** for this Owner row retrieval at both 10 and 20 rows, no per-row balance/account SELECT, identical result quantities/holder labels, no unauthorized prefetch, zero writes. This target is proposed, not an observed after-change result. Restricted users, shared responsibility and warehouse visibility must also pass focused tests on synthetic/disposable data.

## Other findings and non-findings

- Products, Inventory and Sales Orders query retrieval used bounded batched reads in these samples. No N+1 was established in those retrieval paths. Row-cell/Blade callbacks and full workspace lifecycle are not included, so this is not a full-page N+1 certification.
- Dashboard ran 56 queries. Several normalized fingerprints appeared twice, including metadata checks and HR/purchase counts. **Different parameter bindings can represent different legitimate datasets**; repeated normalized fingerprints are not proof of redundant identical queries. Do not remove counts merely because they look alike. Any later request-scoped reuse must be keyed by exact arguments and authorization context.
- The stock-adjustment scope query has subqueries/correlated expressions. Their presence alone does not prove a slow join; inspect its recorded plan before proposing an index or rewriting scope logic.
- Product matching source uses bounded candidates and contains searches. A B-tree index is not assumed to solve all `%token%` predicates. Existing query relevance and responsibility scope must remain unchanged.
- No database lock, CPU, full-page or network bottleneck is inferred from this small service sample. No Main endpoint was measured.

## Before/after protocol

Future implementation is a separate approved slice. Use the same code baseline, database fixture, current actor scope, filters and page sizes; compare paired measurements, not cold versus warm single samples.

| Area | Baseline / acceptance |
|---|---|
| Stock Adjustment | Existing 26/46 queries at 10/20 rows; target <=10 for each measured Owner path, with scope parity |
| Products | Existing retrieval 4 queries/10 rows; preserve batching, no query growth from rendering related labels |
| Inventory | Existing retrieval 4 queries/10 rows; preserve physical/custody distinction and existing privacy/scopes |
| Sales Orders | Existing retrieval 5 queries/10 rows; preserve summaries, refunds, historical labels and authorization |
| Dashboard | Existing service 56 queries; any reduction must retain every requested widget/filter/calculation |
| Timings | At least 5 paired warm disposable samples for a median; no >10% median regression without explained tradeoff; collect >=20 samples before discussing p95 |
| Security/correctness | Restricted actor and shared-responsibility cases, no unauthorized SQL prefetch, zero mutation, exact quantity/currency parity |
| Browser | Separate normal read-only navigation measurements for TTFB, total and visible render; no automation-latency substitution |
| Writes/locking | No performance improvement obtained by removing validation, transactions, reservation locks or idempotency |

Absolute wall-time budgets should be set only after representative page-level and restricted-actor baselines. Current SQL timings are too small and too few to justify a promised user-visible speedup.

## Completed assessment and remaining limits

The saved detailed profiles were uploaded without rerunning them. Sixteen new bounded duplicate-key checks and ten selected orphan/dimension/alias checks completed against the exact Staging SHA, with zero sampled violations. Exact metadata for all eight overlap candidates was captured. Existing index-usage access was denied once (MySQL 1142), not retried. See [integrity/index assessment](INTEGRITY_AND_INDEX_ASSESSMENT.md).

Remaining unmeasured: full HTTP/Livewire lifecycle, Blade and browser rendering, network/TTFB, restricted-actor performance, representative larger-scale workloads, inaccessible index-usage counters, exhaustive data integrity and actual after-change gains. This is a completed scoped backend assessment, not a claim those remaining measurements passed. Any future read-only browser work must honor browser safety checks and must not submit a business record.
