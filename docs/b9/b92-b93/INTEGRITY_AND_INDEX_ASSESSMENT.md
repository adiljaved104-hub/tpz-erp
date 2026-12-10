# B9.3 — Bounded integrity and index assessment

Read-only Staging evidence; no correction, index change or telemetry activation.

Live SHA: **110b8bc18570aa72438c5604631ec7dee6c2e1c9**. Observation: **2026-12-10T16:03:08+00:00** (21:03 PKT, 10 December 2026). All source ranges capped at 2,000 rows, using primary-key order. Aggregate results only; no key values or personal/financial record contents exported.

## Business-key checks

| Table | Rows in bounded sample | Duplicate groups | Excess rows |
|---|---:|---:|---:|
| products | 47 | 0 | 0 |
| employees | 12 | 0 | 0 |
| product_brands | 7 | 0 | 0 |
| product_categories | 2 | 0 | 0 |
| product_inventories | 47 | 0 | 0 |
| inventory_allocation_balances | 51 | 0 | 0 |
| orders | 100 | 0 | 0 |
| stock_transfers | 17 | 0 | 0 |
| purchases | 21 | 0 | 0 |
| purchase_receipts | 18 | 0 | 0 |
| purchase_receipt_items | 54 | 0 | 0 |
| inventory_reservations | 98 | 0 | 0 |
| tax_invoices | 29 | 0 | 0 |
| accounting_journals | 1 | 0 | 0 |
| accounting_journal_lines | 2 | 0 | 0 |
| stock_movements | 335 | 0 | 0 |

These checks use already-declared unique business/idempotency tuples. NULL-containing tuples are excluded when checking uniqueness, matching MySQL semantics. No new semantic product-variant/UPC uniqueness is inferred. The output does not certify untested candidate keys or all future/live rows.

## Selected relationships and dependencies

| Check | Sampled | Missing parents | Dimension/alias mismatches |
|---|---:|---:|---:|
| physical_product_parent | 47 | 0 | 0 |
| physical_warehouse_parent | 47 | 0 | 0 |
| allocation_inventory_parent | 51 | 0 | 0 |
| allocation_account_parent | 51 | 0 | 0 |
| reservation_inventory_dimensions | 98 | 0 | 0 |
| movement_inventory_dimensions | 335 | 0 | 0 |
| receipt_item_dependency | 54 | 0 | 0 |
| brand_compatibility | 47 | 0 | 0 |
| category_compatibility | 47 | 0 | 0 |
| nullable_session_owner | 3 | 0 | 0 |

Both physical reserved quantity and active reservation quantity reads returned **82** across 47 inventory rows / 98 reservation rows. This is an observation, not a balancing operation. No balance, reservation, movement or allocation was changed.

The receipt product dependency matches all 54 sampled receipt items. The product brand/category alias comparison matches all 47 sampled products, with no NULL master IDs in this sample. Thus the design identifies controlled duplicated dependencies but **no current alias inconsistency or receipt mismatch**.

Polymorphic/external/transient IDs are classified in identifier-classification.csv rather than falsely reported as missing ordinary FKs. Ten selected relationship checks do not establish universal orphan freedom across 709 FKs and all logical references.

## Eight overlapping-index candidates

All eight were reviewed against fresh index metadata: column order, ASC/DESC, prefix lengths, visibility, uniqueness and BTREE type are recorded in the JSON evidence. The strongest exact candidate is nonunique `order_items_order_line_index(order_id,line_number)` versus unique `order_items_order_line_uq(order_id,line_number)`: both ASC, full-length, visible BTREE. Keep the unique key.

Existing performance-schema index usage is **unavailable: MySQL error 1142**. The read was attempted once; no retry, privilege escalation or telemetry changes. Lack of accessible counters is not evidence an index is unused. Seven left-prefix candidates remain retain decisions. The exact duplicate is an optional S04 design candidate, not a measured operational gain.

## Plain plans and interpretation

- Dashboard sample plan uses `orders_web_sales_channel_date_status_index` (estimated 71 rows).
- Products uses `products_inventory_item_type_status_idx`; its latest-purchase subquery uses `purchase_receipt_items_product_id_created_at_index` and PK joins, with temporary/filesort work. No latency defect is proved by that plan at this scale.
- Inventory uses PK access plus allocation-balance FK indexes for correlated sums.
- Supplemental Sales Orders main-query plan uses `orders_web_sales_channel_date_status_index`, with existing return/warranty/Safe-T FK indexes. The original first non-count plan was an eager-loaded platform query, so the supplemental main plan was collected separately without fetching order rows.
- Stock Adjustment plan scans 47 inventory rows, with scope/grant subqueries, existing FK/unique lookups and temporary/filesort work. A small-table scan is not inherently a missing-index defect. The confirmed per-row holder N+1 has stronger evidence and priority.

EXPLAIN estimates are not execution measurements. No EXPLAIN ANALYZE, ANALYZE TABLE, full production scan or load test was performed. Actual measured backend timings are in PERFORMANCE_BASELINE.md; no after-change measurements exist because no fix was implemented.

## Evidence

- [Bounded counts and index metadata](evidence/integrity-and-index-detail.json)
- [Sanitized query timings/fingerprints/plans](evidence/performance-detail.json)
- [Sales Orders main-query plan](evidence/sales-orders-main-plan.json)

Analytics read/hourly flags were observed false. Main was not accessed. H2/H3 work and deployed state were not changed.
