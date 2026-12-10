# B9.1 — ERP database architecture and normalization assessment

Status: **read-only structural assessment and proposed roadmap; no schema implementation approved**. Prepared 10 December 2026 (Asia/Karachi). Separate branch: `audit/b91-database-architecture-20261210`. This audit's diff contains no H2 implementation or H3 UI changes.

## Evidence boundary and baselines

The first live Staging observation was at 15:45 PKT, SHA **0c2be6de7f0554437c85690eed1bc7756d119128**. The target was positively checked as the expected VPS, `/var/www/tpz-erp-staging`, branch staging, database `tpz_erp_staging`, clean tracked worktree, maintenance inactive. Analytics read/hourly flags were false. Inspection used the existing authorized connection, metadata-only reads and eight bounded aggregate-only consistency queries inside read-only transactions, followed by rollback. No business rows, personal data, credentials, backup contents or financial document contents were exported.

GitHub Staging subsequently advanced to **110b8bc18570aa72438c5604631ec7dee6c2e1c9**. Comparison with the observed SHA contains H3 Sales UI/workspace/test/release-preparation changes, **no migrations or Eloquent model changes**. This review branch starts from that newer GitHub tip; the captured physical schema remains explicitly tied to the earlier live observation. Live deployment of the newer tip has not been verified after the Windows disconnect.

Main's GitHub tip at initial verification was **98eede6d7acb102504eae920ef3b11fb74d362c5**. Main application/database was not accessed or changed. This is **not** a live Main schema certification.

H2 PR #292 remains separate and draft at **dce935f8cb0024dbd04dbfe729831a84aa801dc8**. Its ten analytics tables are a proposed additive overlay, not part of the 248-table live observation. H2 release preparation is in that PR's separate review section; it does not authorize a release.

## Coverage and actual measurements

| Area | Observed coverage |
|---|---:|
| Live base tables / tables with primary key | 248 / 248 |
| Live columns | 3,154 |
| Foreign-key definitions | 709 |
| Index definitions (including primary and unique) | 1,330 |
| Applied migrations / repository migration files at observed base | 191 / 191 |
| Pending or applied-but-absent migration filenames | 0 / 0 |
| Model class declarations mapped to live tables | 229 / 229 |
| Relationship methods extracted from model source | 830 |
| Unconstrained identifier columns ending in `_id` | 29 |
| JSON columns | 70 |
| Nonunique indexes with another index sharing their left prefix | 8 |
| Allocated data / index bytes | 6,438,912 / 17,547,264 |
| Total reported table allocation | 23,986,176 bytes (~22.88 MiB) |

Allocation and row counts from `information_schema` are estimates, not exact row counts or disk-free measurements. Model extraction is a reproducible source inventory, not proof every dynamic relationship, framework/vendor model or service query has been semantically certified. There are 230 model-directory PHP files, containing 229 mapped class declarations; some tables are used through query builders, framework/vendor models or services.

There is no evidence that “too many large tables” is a cause of slowness in this Staging dataset. Index allocation exceeds data allocation, but small InnoDB tablespaces have fixed overhead; this alone does not justify dropping indexes. No production latency inference follows from Staging size.

## Normal-form assessment

**1NF:** Every observed table has a primary key and typed SQL columns. SQL scalar structure is consistent with 1NF; text contents were deliberately not inspected. JSON is not automatically a normalization violation: an immutable issued-document snapshot, audit payload or configuration document can be one domain value. Mutable, independently identifiable collections with separate query/update lifecycles are relational candidates.

**2NF:** Existing header/item, event/detail and many-to-many structures show substantial normalization. Composite unique keys and relation keys are listed in the table matrix. A surrogate primary key does **not** prove 2NF: dependencies on business candidate keys still require domain review. This audit does not falsely certify all 248 tables from metadata alone.

**3NF:** Intentional duplicate historical attributes and current projections must be distinguished from transitive live-master dependencies. `products.brand/category` text alongside `brand_id/category_id` is a confirmed compatibility representation: `Product::displayBrandName()` and `displayCategoryName()` prefer current relations and fall back to text. Review a future canonical-ID cutover for current catalog readers; do not rewrite issued documents or remove fallback columns now. No full-ERP rewrite or “normalize everything” migration is recommended.

The table-by-table matrix generated locally contains one row per table: domain, PK, unique keys, FK column count, typed columns, estimated sizes, 1NF/2NF/3NF qualification, JSON/temporal/index/reference review notes, priority, operational impact, migration risk, models and migration source references. **The complete matrix is now published**; see the artifact manifest below. The matrix explicitly marks unproved dependencies rather than inventing pass/fail judgments.

## Findings and recommendations

Priorities: P1 = address before dependent rollout or targeted optimization; P2 = planned evidence-based improvement; P3 = monitor/document. “Impact” describes affected behavior; risk concerns any later implementation, not this read-only assessment. No finding here authorizes data repair.

| ID | Evidence and recommendation | Priority | Operational impact | Migration risk / gate |
|---|---|---|---|---|
| R01 | Preserve issued invoice/quotation, QC, transfer, event and snapshot facts; add a documented field-level temporal contract before normalization. | P1 | Historical documents, stock provenance, accounting audit trail | High if changed; no rewriting or dynamic replacement with current catalog/cost |
| R02 | Keep physical inventory, transit, employee custody and reservations as separate domains. Reuse existing services and reconciliation rules; never sum custody as extra physical stock. | P1 | All stock availability, valuation and authorization | High; zero-difference reconciliations and concurrency tests mandatory |
| R03 | Catalog compatibility text plus brand/category FKs: plan canonical live-master reads, explicit unknown/fallback handling and a versioned additive transition. | P2 | Product display/search, imports and responsibility mapping | Medium–high; no historical title rewrite; no blanket manufacturer-identifier uniqueness |
| R04 | Classify all 29 unconstrained identifiers. Most are polymorphic, external or opaque; do not attach ordinary FKs to guessed targets. Decide `sessions.user_id` lifecycle separately. | P2 | Logical links, deletion behavior, external imports | Medium–high; full authorized reference validation and target semantics before any FK |
| R05 | Review eight left-prefix overlap candidates using existing query evidence and cloned-schema plans. Do not equate overlap with unused. | P2 | Read plans, write amplification, FK support | Medium; verify collation/order/coverage and replacement FK-support index before any drop |
| R06 | Retain JSON audit/document payloads. Evaluate mutable `stock_request_items.proposed_sources`, `sales_configurations.target_storage_layout` and `components.attributes` only where independent identities/queries justify relations. Reuse existing source-line, recipe, slot and component structures. | P2 | Sourcing, configurations, hardware search | Medium–high; preserve original intent/snapshots, no inferred backfill or duplicate new domain |
| R07 | Existing SQL monetary columns use DECIMAL; no FLOAT/DOUBLE monetary columns were detected. Document amount/rate/cost/quantity scale contracts before any type unification. | P2 | VAT, average cost, totals, FX and reports | High; changing scale can change results; no mass conversion or rounding change |
| R08 | No missing PKs, incompatible existing FK column types, or migration filename drift found. Validate business uniqueness candidates only with approved bounded/read-only evidence; preserve existing reference/idempotency keys. | P2 | Duplicate prevention and relational integrity | High for new unique constraints; no forced deduplication |
| R09 | Measure actual slow-query fingerprints and per-entry query counts before adding indexes. Current ledger history reads are batched and bounded; do not remove the 10,000-row fail-closed guard to obtain graphs. | P1 | Dashboard loading and historical accuracy | Low for observation; medium for later query/index changes |
| R10 | Review possible repeated recipe-validation loads in product matching: the same recipe is validated in selection and again for build summary; its validation uses `loadMissing`. Profile the precise relationship path before calling it a confirmed N+1. | P2 | Product selector latency | Low–medium for a later request-scoped reuse/eager-load correction; preserve scope and matching behavior |
| R11 | Review actual usage and retention policy before declaring any table redundant. Tables without an app-directory model are not necessarily unused. | P3 | Framework, background jobs, histories, imports | High for removal; no table/column deletion recommendation currently established |
| R12 | Adopt a governed additive expand/verify/cutover roadmap with immutable history and explicit rollback contracts. H2 captures have their own current-scope/privacy gates and must not become a replacement stock ledger. | P1 | Cross-module compatibility and future B9 work | High across modules; separately approve each slice |

### Foreign keys and orphan evidence

All existing FK child/target SQL types compared equal in the metadata inventory. This does not establish that every FK points to the correct *business* entity. Current unconstrained identifiers include:

- Polymorphic/logical sources: `stock_movements.source_id`, `inventory_allocation_events.source_id`, `damaged_stock_events.source_id`, activity subjects, task links, conversation context and import links.
- Framework morph references: notifications and personal access tokens.
- Opaque/external identifiers: employee code, mobile device ID, marketplace external order ID, biometric source event ID, evidence public/upload/request identifiers and AI response ID.
- Notification dispatch linkage and session ownership require lifecycle review, not guessed cascade rules.

The eight executed queries capped each source sample at **2,000 rows** and returned aggregate counts only:

| Check | Rows sampled | Missing parents | Dimension mismatches |
|---|---:|---:|---:|
| Physical inventory → product | 47 | 0 | n/a |
| Physical inventory → warehouse | 47 | 0 | n/a |
| Allocation balance → inventory | 51 | 0 | n/a |
| Allocation balance → account | 51 | 0 | n/a |
| Transfer item → transfer | 17 | 0 | n/a |
| Invoice item → invoice | 33 | 0 | n/a |
| Reservation → inventory/product/warehouse | 98 | 0 | 0 |
| Stock movement → inventory/product/warehouse | 333 | 0 | 0 |

These are successful **bounded samples**, not an orphan-free certification of every relationship/table or of Main. No inconsistent record was corrected. Full row-level dependency and duplicate-key assessment remains outstanding; historical compatibility data must not be silently treated as an orphan.

### Exact index overlap candidates

1. `hr_notices_communication_type_index` vs `hr_notices_type_current_index`.
2. `iatl_context_type_idx` vs `iatl_context_account_inventory_uq`.
3. `leave_cycle_adjust_employee_period_idx` vs `leave_cycle_adjust_employee_ref_uq`.
4. `mrr_items_removal_fk_idx` vs `marketplace_removal_source_unique`.
5. `notice_templates_communication_type_index` vs the type/category/name unique and type/category/status indexes.
6. `notifications_notifiable_type_notifiable_id_index` vs inbox/type composites.
7. `order_items_order_line_index` vs `order_items_order_line_uq`.
8. `sales_configurations_profile_version_idx` vs `sales_configurations_product_version_name_uq`.

No index was dropped or added. MySQL's existing FK support and unique constraints must remain valid. An index with more columns may be larger/slower for a hot access pattern despite covering a prefix. Obtain workload evidence, then test specific plans on a disposable copy; avoid blanket index cleanup.

### Data types, currency and uniqueness

Live monetary shapes include DECIMAL(14,2), (15,2), (15,4), (18,4), (19,4) and other purpose-specific scales. Unit costs, document totals, currency conversion rates, percentage rates and fractional component quantities are different domains. SQL exact storage alone does not prove all PHP arithmetic is exact; a targeted rounding-boundary review is still required. No SQL precision alteration is proposed before lossless range/rounding evidence.

AED and PKR books/accounts stay separate. Existing unique invoice/reference/idempotency and journal book/source keys must not be relaxed. SKU is an ERP key; manufacturer part numbers and UPC values may legitimately repeat across variants. Employee codes, opaque external IDs and identifiers with leading zeroes remain text where currently designed. Do not infer new uniqueness from column names.

### JSON and immutable historical fields

Retain historical `tax_invoices.seller_snapshot`, quotation seller snapshots, invoice adjustment seller/customer/line snapshots, price-proposal originals, QC certificates/inspection product/order/configuration snapshots, upgrade configuration/recipe/component snapshots, and audit old/new values. Raw imported payloads and validation summaries are provenance, not a substitute for relational posted accounting entries.

Movement before/after balances, deltas, occurred timestamps, recorded unit costs, transfer dispatch costs, item SKU/product-name/document descriptions and source references must preserve their original meaning. `StockMovement` rejects updates/deletes; accounting journals use posting controls, locked periods, immutable postings and idempotent source keys. Future migrations must not replace these facts with joins to mutable current products or retroactive current costs.

A JSON collection should move to a child relation only when its independent identity, cardinality, lifecycle, querying, FK semantics and ownership are specified. Prefer existing source lines/slots/recipe tables. Preserve the submitted historical document verbatim even if a separately versioned relational projection is added.

## Query performance and N+1 assessment

No slow-query log/APM samples or route latency measurements were collected in B9.1, and no logging was enabled. Therefore **no slow-query cause or live N+1 is claimed as confirmed**.

Confirmed source characteristics:

- `app/Services/Dashboard/InventoryHistoryService.php` loads scoped inventories and movements in batches, enforces `MAX_ROWS = 10000`, batches bucket rows and checks transit coverage. Existing indexes include inventory+occurred_at and product+warehouse+occurred_at. Missing historical coverage is not an excuse to lift its guard or invent history.
- `app/Services/ProductIntelligence/ProductMatchService.php` bounds candidate reads and eager-loads brand/recipe/component relations. Its token search uses contains (`%token%`) across multiple attributes; ordinary B-tree indexes cannot be assumed to accelerate all of these predicates. A broader full-text/search redesign requires relevance/scope tests and evidence first.
- That matcher calls recipe validation for recipe choice and again for build summary. `app/Services/Upgrades/UpgradeRecipeValidationService.php:18` calls `loadMissing` on nested hardware/profile/component relations. This is a **candidate repeated-load/query path**, not a measured N+1 finding.
- `Product::displayBrandName()`/category helpers can lazy-load if callers omit relations. The inspected quotation selected-label path explicitly loads the brand relation; do not label it an N+1 merely because the helper accesses a relationship.
- `AccountingLedgerService` intentionally uses transaction locks and idempotency checks. Do not remove these locks to improve apparent latency or enable posting.

Smallest next performance input: existing sanitized query-count/timing evidence for one normal Dashboard and one product-selector request, with SQL fingerprints and parameter values removed. If unavailable, run focused query-count tests on synthetic data in a disposable environment. Use a plain plan for one observed expensive query only when appropriate; no production full scans, ANALYZE, telemetry activation or load test.

## Module dependencies and proposed target architecture

Existing relational boundaries include catalog, sales, purchasing, physical inventory, allocation/reservations, returns/QC/repairs, marketplace integration, accounting/payables/imports, Pakistan office finance, employee/identity/responsibility, collaboration and infrastructure. The full 709-edge metadata ER and domain dependency view are published in the evidence directory.

- Catalog/warehouse/responsibility are shared inputs, not shared permission grants.
- Purchases and receiving establish stock/cost provenance.
- Reservations and transfer/fulfillment paths consume/release authoritative physical/custody projections through existing services.
- Returns/QC/repairs preserve bucket/event provenance and marketplace lifecycle.
- Invoices and accounting preserve issued snapshots, original financial precision and posting gates.
- Analytics consumes observations of these domains; it never posts operational stock/accounting events.
- HR/biometric and mobile structures are inventoried only. No processing/synchronization/mobile development is authorized.

The proposed architecture is **conservative preservation plus explicitly versioned projections**, not a replacement database. Keep existing current master keys, operational documents, append-only events, physical/transit balances and allocation custody. Add or adjust a relation/index only after validating the actual missing invariant. The proposed target diagram in this branch shows these boundaries and the separately reviewed H2 overlay; it is not an executable migration specification.

## Phased migration roadmap and risk controls

| Phase | Deliverable / gate | Priority | Operational impact | Migration risk |
|---|---|---|---|---|
| B9.1 (this assessment) | Metadata/source inventory, qualified normalization matrix, diagrams, bounded integrity evidence, findings. No DDL/DML. | P1 | None | None from schema changes |
| B9.2 | Owner/domain review of candidate keys, mutable-vs-snapshot fields, polymorphic targets and retention obligations; approve each exact future slice. | P1 | Design contracts only | Low |
| B9.3 | Synthetic/detached-copy duplicate/orphan/range checks and query-count baselines; classify any legacy defect without repairing it automatically. | P1 | Test systems only | Low |
| B9.4 | Rehearse specific additive indexes/relations/nullable columns after plan evidence; no old migration edits. | P2 | Targeted readers/writers | Medium; backup, lock-time and compatibility review |
| B9.5 | Versioned canonical catalog/live-reader cutover only if R03 is approved; preserve fallback, snapshots, IDs and original titles. | P2 | Catalog/search/import callers | Medium–high |
| B9.6 | Individually approved source-field relationalization only where R06 proves value; reuse existing tables; retain submitted historical JSON. | P2 | Sourcing/configuration | High |
| B9.7 | Validate exact invariant/permissions/currency/reservation/ledger reconciliations and concurrent behavior before a staged cutover. | P1 per slice | All affected domain callers | High |
| Later contract phase | Consider deprecation only after proven no readers/writers, retained-history/export obligations and a separately approved rollback window. No deletion assumed. | P3 | Legacy compatibility | High |

Every later executable slice needs an isolated Staging PR, exact additive DDL/backfill scope, disposable MySQL/SQLite rehearsals where applicable, locked dependencies, expected pending migration names, fresh verified backup, approved operator gates and read-only post-release verification. Do not backfill from current costs, alter period locks, edit issued documents, normalize away historical facts, or double-count allocations. Main requires separate approval. Scheduled analytics/retention remain off.

## Validation and remaining limitations

Completed: positive Staging identity, metadata collection in read-only transactions, 191-file migration-name comparison, PK/type/index inventory, 229 model/table mappings, source relationship extraction, eight bounded aggregate consistency checks and targeted source review. There were no schema changes to test or migrate and no reason to run full application suites for this audit.

Not completed: exhaustive row-level orphan/duplicate certification, proof of every business functional dependency, per-caller dynamic relationship tracing, historical restoration/replay, slow-query measurements, index workload validation, full cascade/deletion policy certification, and live verification after the new H3 GitHub tip. These are explicit gates, not evidence of an error.

### Published audit bundle

The Windows worktree was reconnected and fast-forwarded normally to the published report; the saved metadata artifacts were preserved. No database access or new measurements were needed to publish this bundle. Source observation remains 10 December 2026, 15:45 PKT, Staging `0c2be6de7f0554437c85690eed1bc7756d119128`.

- [Table-by-table normalization matrix](evidence/table-normalization-matrix.csv): 248 distinct tables, with priority, impact, risk and source references.
- [Current full ER source](evidence/current-schema.mmd): 248 tables, 709 FK definitions.
- [Proposed full ER source](evidence/proposed-schema.mmd): preserves the existing schema and adds the conceptual ten-table H2 overlay. No executable DDL is proposed by B9.1.
- [Proposed target overview](proposed-target.mmd) and [module dependencies](evidence/module-dependencies.mmd).
- [Column inventory](evidence/columns.csv): 3,154 columns; no defaults or business data.
- [Keys](evidence/foreign-keys-and-keys.csv), [referential rules](evidence/foreign-key-rules.csv), and [indexes](evidence/indexes.csv).
- [Model mapping](evidence/models.csv) and [relationship methods](evidence/model-relationships.csv).
- [Unconstrained identifiers](evidence/unconstrained-identifiers.csv), [JSON classification](evidence/json-classification.csv), and [coverage](evidence/coverage.json).
- [Bounded integrity evidence](evidence/bounded-integrity-checks.json): sanitized counts only.
- [Artifact checksums](evidence/artifact-manifest.json).
- [Local inventory generator](tools/build_inventory.py): reads saved metadata and repository source; never connects to a database.

Publication validation: CSV shape/count checks, full matrix table-set reconciliation, ER node/FK count checks, ten-table overlay check, model mapping/relationship counts, bounded integrity result verification, credential-pattern screening and Git whitespace checks. No PHP/application/migration/dependency files changed, so full ERP suites were not repeated. Mermaid source has not been browser-rendered; the full diagrams may require a renderer with a sufficient graph/text limit.

The remaining semantic and workload limitations listed above still apply. Publishing the bundle does not certify every functional dependency or every live record, authorize a schema change, or remove H2's separate release gates.
