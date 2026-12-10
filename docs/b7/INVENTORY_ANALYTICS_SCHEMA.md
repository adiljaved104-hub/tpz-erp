# Inventory analytics schema specification — Owner review

Status: B7.7-H2 implementation prepared for Staging review: ten tables in three additive migrations. Remote migration execution and scheduler activation remain unapproved and disabled. Baseline Staging `0b21182e30c7b45c737d8caf3414afe56afc7f66`. The accompanying Phase 1 read correction is independent of this proposal. Main is excluded.

## Normalization decisions and existing-source reuse

Use ten analytics fact/dimension tables in three additive migrations; do not duplicate operational services, master products, warehouses, employees, accounts, reservations or transaction ledgers. Existing IDs are source identities. Captured product/warehouse/account rows hold **temporal facts**, not new editable master records; names, titles, thumbnails, customer data, journal data and biometric data are excluded. B7.2 product presentation still comes from existing authorized components.

Functional dependencies are temporal: capture_id determines observation and global calculation policy; (capture_id, product_id/warehouse_id/account_id) determines captured source facts; (capture_id,inventory_id) determines its then-current product/location mapping and quantities; (capture_id,source_kind,source_item_id) determines a shipment position. No nonkey labels determine other stored attributes. These tables are in 3NF under those temporal identities; no multivalued lists/JSON arrays of facts.

Refinements from the previous sketch:

- `StockStatus::low()` currently resolves one global `mobile.low_stock_threshold`. Capture it once in the header, not redundantly on every product/position. B9 product-specific threshold policies would require a separately reviewed policy relation, not arbitrary per-product JSON.
- Products retain source `status` and `inventory_item_type`, not a duplicate computed eligibility boolean. The header versions the precise existing counting predicate, including treatment of no-location stock. Do not silently apply a new active/product-only filter to the existing Dashboard calculation.
- Derive sellable=available−reserved, allocated available=allocated−reserved, pooled value=recorded average cost×(available+damaged), transit value=recorded dispatch cost×outstanding, and totals at read time with existing precision. Do not persist redundant sellable/total/percentage/pooled-value columns.
- Position values preserve independent QC/non-sellable book values; they cannot be derived from the current pooled cost. Currency is capture-global for the current AED inventory domain, not repeated on every monetary row. PKR office accounting is excluded, not converted or combined.
- Transit derives product/source warehouse from the captured source position. No duplicate product/source-warehouse columns on transit. Unknown lineage is explicitly incomplete and cannot contribute to a certified scoped total.
- Position mapping is captured because the operational schema does not enforce timeless product/location immutability and B9 may re-key identities. If B9 establishes an immutable canonical identity relation, a later version may reuse that mapping; published capture facts must not be rewritten.

## Exact proposed types, keys and nullability

Prefix every table below with `inventory_analytics_`. `u64` = BIGINT UNSIGNED; `t6` = UTC DATETIME(6); `d4` = DECIMAL(20,4). Source monetary precision and rounding remain unchanged. All rows are immutable after publication. Unless marked `?`, fields are NOT NULL. Named numeric coverage codes are CHECKed: 0 unknown, 1 observed projection, 2 ledger-verified. Coverage describes evidence, not transaction authorization.

1. **captures** — `id u64 PK`, `capture_key VARCHAR(96) UNIQUE`, `scheduled_for t6`, `observed_at t6`, `read_started_at t6`, `read_completed_at t6`, `published_at t6?` (NULL only inside the unpublished creation transaction), `schema_version SMALLINT UNSIGNED`, `calculation_version SMALLINT UNSIGNED`, `basis VARCHAR(24)` (observed/verified_ledger), `environment_tag VARCHAR(16)`, `low_stock_threshold INT UNSIGNED`, `valuation_currency CHAR(3)`. CHECK threshold≥1, valid basis/currency, read_started≤observed≤read_completed and, when published, read_completed≤published. Publication timestamp is assigned at the end of the write transaction. Insert the header with published_at=NULL, insert children, then publish with a guarded UPDATE WHERE published_at IS NULL in the same transaction. No pending header is committed/readable; publication is atomic. The job key includes environment, scheduled UTC slot, schema/calculation versions and basis. A retry returns an existing complete capture; it must not upsert/overwrite it.
2. **products** — PK `(capture_id u64, product_id u64)`, `status_code VARCHAR(24)`, `inventory_item_type VARCHAR(24)`, `source_created_at t6?`, `facts_coverage TINYINT UNSIGNED`. FK capture. Capture the complete source product domain required by the versioned predicate, including relevant zero/no-location products; do not infer eligibility from missing positions.
3. **warehouses** — PK `(capture_id u64, warehouse_id u64)`, `code VARCHAR(64)`, `location_type VARCHAR(32)`, `marketplace_platform_id u64?`, `is_active BOOLEAN`, `facts_coverage TINYINT UNSIGNED`; UQ `(capture_id,code)`; FK capture. No duplicated warehouse/platform names or mutable permissions.
4. **positions** — PK `(capture_id u64,inventory_id u64)`, `product_id u64`, `warehouse_id u64`; nullable `available_qty/reserved_qty/damaged_qty/qc_qty/non_sellable_qty u64?`; separate `available_coverage/reserved_coverage/damaged_coverage/qc_coverage/non_sellable_coverage TINYINT UNSIGNED`. UQ `(capture_id,product_id,warehouse_id)` matching existing inventory identity. Composite FKs `(capture_id,product_id)`→products and `(capture_id,warehouse_id)`→warehouses. CHECK known reserved≤available; a failed field's unknown value remains NULL, never zero. A captured observed projection may be labelled as such despite incomplete older ledger history; do not label it ledger-verified.
5. **position_values** — PK/FK `(capture_id u64,inventory_id u64)`→positions; `average_cost/qc_value/non_sellable_value d4?`; separate `cost_coverage/qc_value_coverage/non_sellable_value_coverage TINYINT UNSIGNED`. CHECK known monetary values≥0. Positive pooled stock with unknown historical cost gives unavailable valuation. Zero pooled quantity contributes zero without fabricating an average cost. No `products.cost_price` fallback.
6. **transit_positions** — PK `(capture_id u64,source_kind VARCHAR(16),source_item_id u64)`; `source_inventory_id u64?`, `destination_warehouse_id u64?`, `outstanding_qty u64?`, `quantity_coverage/lineage_coverage TINYINT UNSIGNED`. `source_kind` CHECK transfer/removal. Composite nullable FKs `(capture_id,source_inventory_id)`→positions and `(capture_id,destination_warehouse_id)`→warehouses; direct FK capture because both other links can be NULL. A positive unresolved source prevents a complete authorized/company total. Capture actual outstanding items once by immutable source identity; do not duplicate on source/destination physical rows. Complete-domain source watermarks distinguish known absence/zero transit from uncollected data.
7. **transit_values** — PK/FK `(capture_id u64,source_kind VARCHAR(16),source_item_id u64)`→transit_positions; `dispatch_unit_cost d4?`, `cost_coverage TINYINT UNSIGNED`. Derive value using recorded source cost and quantity. Do not infer cost from current products or status alone.
8. **accounts** — PK `(capture_id u64,account_id u64)`; `account_type VARCHAR(24)`, `employee_id u64?`, `team_id u64?`, `is_system BOOLEAN`, `is_active BOOLEAN`, `facts_coverage TINYINT UNSIGNED`; FK capture. Preserve source type/flags independently; do not derive historical account team from an employee's current team. No employee names/financial facts. Historical membership never restores a revoked grant.
9. **allocations** — PK `(capture_id u64,inventory_id u64,account_id u64)`; `allocated_qty/reserved_qty u64?`, separate `allocated_coverage/reserved_coverage TINYINT UNSIGNED`, `physical_reconciliation_code TINYINT UNSIGNED`; composite FKs to positions and accounts. CHECK known reserved≤allocated. Allocations partition custody; they are **never added to physical units/value**. Explicit System/Unallocated account is separate from an unexplained reconciliation difference. Do not manufacture a balancing account or event.
10. **source_watermarks** — PK `(capture_id u64,source_code VARCHAR(48))`; `source_row_count u64`, `max_id u64?`, `max_effective_at/max_recorded_at t6?`, `validation_code TINYINT UNSIGNED`, `reason_code VARCHAR(48)?`; FK capture. Stable source codes identify inventory, movement/bucket, reservation, transfer/removal, allocation, product/policy inputs. No arbitrary payloads. Max IDs/times are provenance and lag checks, **not proof of completeness**, especially with backdated events.

All internal capture FKs use RESTRICT and all tables use InnoDB. No cascading deletion, operational DDL changes or new restrictive FKs into operational tables. Historical source IDs are validated logical references; source deletion/re-keying cannot erase analytics or change existing business behaviour. Analytics-only FKs enforce a consistent captured domain. An absent mandatory value row is unavailable, not zero.

## Composite indexes and query contract

- captures `(published_at,observed_at,id)` for published range lookup; add `(observed_at,id)` only if plans justify it. UNIQUE capture_key enforces hourly idempotency.
- positions `(product_id,capture_id,warehouse_id)` and `(warehouse_id,capture_id,product_id)` in addition to its PK/UQ.
- accounts `(employee_id,capture_id,account_id)`; allocations `(account_id,capture_id,inventory_id)`; transit_positions `(source_inventory_id,capture_id)`.
- All parent/composite FK keys are PK/unique or left-prefix indexed; explicit short constraint names <64 characters. No redundant capture-first index where the PK already covers it.
- No new operational indexes proposed: existing stock movements already index inventory+occurred_at; allocations index inventory+created_at; buckets index movement+bucket.
- Dashboard selects an opening plus at most 12 observed points, then performs bounded SQL aggregates for **all cards together**, scoped before summation. Product-level sellable grouping precedes low/out counts. No N+1 and no 13 separate per-point query loops. Financial readers alone join value tables.
- Initial target ≤4–6 batched history reads and <100ms added backend time on representative synthetic scale, to be measured rather than claimed. Do not hydrate millions of fact rows in PHP. Current Staging scale implies at most 611 physical rows and 663 allocation rows across 13 captures before grouping.

## Atomic capture, integrity and access

Hourly Staging pilot only after separate migration/capture approval. Capture service reuses canonical calculation rules as bulk reads, not operational create/post/reserve actions. One pinned InnoDB repeatable-read source view; no FOR UPDATE/business-row locks. All analytics inserts and header publication commit atomically. If source and target connections differ, keep the source view pinned through collection and commit analytics only after validation; no network waits inside long source transactions. A mid-capture failure leaves no published header/facts. Reject collisions with a published capture_key; retries cannot mutate existing observations.

Capture actual observed_at separately from scheduled_for and effective movement time. A late retry is not labelled as the earlier hourly balance. Later backdated entries never rewrite prior observations. A verified-ledger restatement would require a separately approved version/basis. No July backfill from today's balances. Source quality is field/metric-specific; incomplete lineage/reservations/costs must not contaminate another verified metric, and partial sums remain unavailable as complete totals.

Propose a dedicated capture DB role with source SELECT and analytics INSERT, plus publication-column-only header UPDATE; no operational DML or analytics-fact UPDATE/DELETE grants. This role/grant setup also requires later approval and is not activated here.

Capture accounts, products and scope inputs from authorized system read capability; do not grant new human permissions. Dashboard reads intersect captured IDs with **current** inventory/warehouse/responsibility and employee-account scopes, preserving predecessor/successor rules and shared-holder restrictions. No unrelated colleague inventory, costs or sales details. Financial SQL joins remain owner/authorized only, not hidden after retrieval. Company, physical location, transit and employee custody remain distinct series.

Start with request-local reuse. Any future cache must include current scope/permission revision and capture watermark, with authorization checked before reads and delivery. No owner-valued payload may be served via an employee cache. No Dashboard visit writes a capture; optional latest live observation is read-only and distinctly timestamped.

## Growth, frequency and retention

At current observed cardinality (47 physical rows, 42 products, 51 allocation balances, three accounts, two warehouses), hourly storage yields 411,720 physical position rows/year plus their values, 367,920 product-fact rows and 446,760 allocation rows. Transit remains sparse. Estimate **60–150 KiB/capture**, ~0.50–1.25 GiB/year including indexes at unchanged scale; verify in a disposable pilot. Fifteen-minute frequency is ~4×; do not activate it without measured need and approval.

Proposed retention for approval: hourly 90 days, actual daily observations 36 months, monthly observations up to seven years if needed. No averaging/closing-balance fiction; preserved observations keep their exact timestamps and resolution. Retention remains off initially and requires separate approval before any cleanup. Analytics-only deletion, if later approved, deletes children in a controlled order and preserves selected captures/provenance; no operational history deletion. Avoid partitioning initially.

## B9 compatibility and rollout decision

No B9 specification was found in this repository, so this is compatibility by design, not sign-off against an unseen normalization plan. Use an analytics_ namespace, stable source identities, explicit calculation/schema versions and source adapters. Do not normalize or re-key business ledgers in this batch. A future B9 crosswalk must resolve old published identities without rewriting them or changing current grants. Separate dimensions allow replacing source adapters and policy relations through reviewed additive versions. Existing master relationships and services remain authoritative.

B7.7-H2 implements the three approved additive migrations (remote execution requires separate approval): (1) captures/products/warehouses/watermarks; (2) positions/values/transit/values; (3) accounts/allocations. No existing migration edits, seeds, repairs, scheduler activation or dependency changes. B7.7-H2 has **three analytics-only migrations** and zero dependency changes. Future release guards must declare the approved count, retain backup/target/rollback checks and never be disabled. Test MySQL and SQLite FKs/CHECKs, idempotency, partial publication, unknown-versus-zero, historical costs, 82 reserved-unit preservation, scope revocation and query budget on synthetic data before any remote DDL.

Rollback disables capture/read feature use and reverts application code, retaining populated analytics tables. Down migrations must refuse populated rollback. Do not delete observations or alter operational balances to make rollback pass. Schema implementation was authorized for B7.7-H2; remote execution, capture activation and retention cleanup still require separate Owner approval.

## ER diagram

Composite capture-qualified FK relationships and optional unresolved transit lineage are shown below. Source IDs are logical operational references; all drawn FKs are within analytics.

```mermaid
erDiagram
    CAPTURES ||--o{ PRODUCTS : owns
    CAPTURES ||--o{ WAREHOUSES : owns
    CAPTURES ||--o{ ACCOUNTS : owns
    CAPTURES ||--o{ WATERMARKS : records
    PRODUCTS ||--o{ POSITIONS : contains
    WAREHOUSES ||--o{ POSITIONS : locates
    POSITIONS ||--o| POSITION_VALUES : values
    POSITIONS o|--o{ TRANSIT_POSITIONS : source
    WAREHOUSES o|--o{ TRANSIT_POSITIONS : destination
    TRANSIT_POSITIONS ||--o| TRANSIT_VALUES : values
    POSITIONS ||--o{ ALLOCATIONS : partitions
    ACCOUNTS ||--o{ ALLOCATIONS : holds
    CAPTURES {
        bigint id PK
        string capture_key UK
        datetime observed_at
        int low_stock_threshold
        string valuation_currency
        int calculation_version
        datetime published_at
    }
    PRODUCTS {
        bigint capture_id PK,FK
        bigint product_id PK
        string status_code
        string inventory_item_type
    }
    WAREHOUSES {
        bigint capture_id PK,FK
        bigint warehouse_id PK
        string code
        string location_type
        bigint marketplace_platform_id
    }
    POSITIONS {
        bigint capture_id PK,FK
        bigint inventory_id PK
        bigint product_id FK
        bigint warehouse_id FK
        bigint available_qty
        bigint reserved_qty
        bigint damaged_qty
        bigint qc_qty
        bigint non_sellable_qty
    }
    POSITION_VALUES {
        bigint capture_id PK,FK
        bigint inventory_id PK,FK
        decimal average_cost
        decimal qc_value
        decimal non_sellable_value
    }
    TRANSIT_POSITIONS {
        bigint capture_id PK,FK
        string source_kind PK
        bigint source_item_id PK
        bigint source_inventory_id FK
        bigint destination_warehouse_id FK
        bigint outstanding_qty
    }
    TRANSIT_VALUES {
        bigint capture_id PK,FK
        string source_kind PK,FK
        bigint source_item_id PK,FK
        decimal dispatch_unit_cost
    }
    ACCOUNTS {
        bigint capture_id PK,FK
        bigint account_id PK
        string account_type
        bigint employee_id
        bigint team_id
    }
    ALLOCATIONS {
        bigint capture_id PK,FK
        bigint inventory_id PK,FK
        bigint account_id PK,FK
        bigint allocated_qty
        bigint reserved_qty
    }
    WATERMARKS {
        bigint capture_id PK,FK
        string source_code PK
        bigint max_id
        bigint source_row_count
        datetime max_effective_at
        datetime max_recorded_at
    }
```
