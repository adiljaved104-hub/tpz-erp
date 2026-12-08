# Historical inventory analytics — ledger phase

Baseline: Staging `33e6fa0fee17c3060d12d2a5a47a17e6fb19c406`. Main is not a target.

## Contract

The approved six upper KPI shapes/layout are retained. Where covered, Inventory cards show explicitly labelled period-end balances, a curve and comparison against the selected period opening balance; current operational balances remain available in the tooltip. Unavailable history retains a clearly labelled current balance. The date selector controls history; current operational totals are not rewritten. Future intervals are truncated at observation time. No extrapolation is drawn. Percentages have no numeric value when the opening balance is zero and the closing balance is nonzero.

Physical ledger quantity chains and QC/non-sellable bucket chains must reconcile with current projections. Incomplete coverage suppresses the curve; no partially covered total is presented as complete. Monetary values use movement average_cost_before/after and immutable bucket values, never current product cost. Financial columns are not selected for unauthorized users. Current responsibility scope is enforced before ledger reads. Staff/manager historical allocation/reservation data is deliberately unavailable, rather than replaced with physical company stock.

The chart uses at most 12 observations from one bounded ledger read, not one query per card/point. 10,000-row guard fails closed; no new indexes, tables, dependencies, scheduled jobs or migrations in this phase. Historical transit units/value are not inferred from mutable current transfer balances. Company units/value history is suppressed when transfer/removal item history exists in scope. Physical location histories can remain available. Low/out counts remain unavailable because historical eligibility, thresholds and no-location product membership are not versioned.

## Snapshot schema and migration plan — proposed, not implemented

To complete coverage efficiently, propose two immutable tables, plus an atomic capture header:

- inventory_analytics_captures: id, captured_at UTC, source watermark/version, completion status, coverage/version metadata. A capture becomes readable only after all rows commit.
- inventory_analytics_positions: capture_id, product_inventory_id, product_id, warehouse_id, physical available/reserved/damaged/QC/non-sellable quantities, contemporaneous pooled/bucket/transit values as DECIMAL(20,4), product eligibility, low-stock threshold, explicit valuation coverage. Unique(capture_id,product_inventory_id); indexes(captured_at via header), (product_id,capture_id), (warehouse_id,capture_id). Transit positions must include stable source identity to avoid double counting.
- inventory_analytics_allocations: capture_id, inventory_id, allocation_account_id, employee_id, allocated/reserved quantities. Unique(capture_id,inventory_id,account_id), index(employee_id,capture_id). Allocations are visibility projections, never added to physical totals.

Capture hourly in a consistent read transaction, using existing authoritative projections, with retries/idempotency and no posting actions. Capture product eligibility/threshold changes at change boundaries or label hourly observations explicitly; hourly snapshots cannot claim exact intrahour history. Restrict financial reads through existing authorization and scope reads using current grants (no resurrection of former responsibility). Newest known capture never backfills older unknown history. Separate management/reporting endpoints from Dashboard if reporting exceeds the bounded read budget.

Migration would be additive only, no historical data rewriting; run on isolated demo DB first. Check disk growth, index/query plans and permissions; deploy with guarded backup and expected migration count only after schema review. Scheduler activation and retention policy require explicit review. Rollback stops capture/read use without deleting populated history. No migration has been added or run here.

## Remaining acceptance

A production-like Staging ledger coverage assessment is still needed; synthetic tests prove the reconstruction contract, not that every existing row has complete history. The snapshot/transit/allocation gaps above prevent full completion of every requested metric. Do not describe this phase as a complete historical reporting solution.

## Focused local validation

- Ledger/chart regressions: 9 tests, 40 assertions passed using synthetic fixtures and SQLite memory only.
- Existing Dashboard period-selector/authorization entry-point regression: 1 test, 4 assertions passed.
- Blade compilation passed; frontend assets built successfully (21.53s build report).
- No live database writes or Staging/Main deployments performed. Browser visual acceptance and live Staging ledger coverage remain unverified.
- Upper KPI layout, line shapes and palette stay unchanged; return/QC rises are adverse, decreases favourable. Stock request/transfer volume changes are neutral rather than automatically green. Monetary/warehouse balance changes are neutral. No comparison percentage is invented against a zero opening balance.
- Historical comparisons require ledger coverage before the opening instant of the selected range. A missing opening balance suppresses the full curve rather than connecting unknown history with zeros.


## Independent coverage follow-up (baseline 0b21182e)

The combined row validator is replaced in the Dashboard read path by field-, metric- and warehouse-specific complete interval coverage. Proven row births with zero origins can establish zero before existence; no arbitrary pre-ledger extrapolation. Costs never gate quantities. See `INVENTORY_INDEPENDENT_COVERAGE_REVIEW.md` for exact safeguards and actual read-only candidate results. This supersedes the old all-lifetime/all-row suppression description above.

The final reviewed schema specification/ER diagram is `INVENTORY_ANALYTICS_SCHEMA.md` / `inventory-analytics-er.mmd`; it supersedes the preliminary three-table sketch. No schema or schedule is implemented. Current source cost, stock, reservations, allocations and accounting posting remain unchanged.
