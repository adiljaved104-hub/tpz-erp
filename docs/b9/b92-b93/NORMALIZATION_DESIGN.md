# B9.2 — Normalization design and canonical contracts

Read-only design. Accepted foundation: **1b377a59e3757f66ab737b866a18350e1a3c0406**. Separate branch: `audit/b92-b93-design-assessment-20261210`. No migrations, application changes, historical repairs, feature activation, permissions changes, Main access or deployment.

## Review coverage and proof standard

[Table decisions](table-design-decisions.csv) cover **all 248 accepted tables**. [Identifier decisions](identifier-classification.csv) cover **all 29 unconstrained identifiers**; [JSON decisions](json-decisions.csv) cover **all 70 JSON columns**. Each table has declared key/FD evidence, a proposed retain/change decision, priority, impact, risk and source references.

A non-null minimal UNIQUE/PRIMARY tuple establishes a candidate key and its key-to-row functional dependency. MySQL nullable UNIQUE tuples allow multiple NULL-containing rows, so they are **conditional invariants**, not unconditional candidate keys. An application business key can have additional namespace, lifecycle, case/collation, soft-deletion and nullable rules; no blanket UNIQUE additions are proposed. The matrix's non-ID key evidence lists declared constraints, not a certification that every technical unique key is a business identity.

A surrogate PK does not eliminate a partial dependency on an alternate composite candidate key. Conversely, duplicated historical values are not necessarily current-master functional dependencies. The review distinguishes:
1. proved schema/writer normal-form departures;
2. intentional temporal/document or operational projections to preserve;
3. unproved semantic dependencies requiring a domain decision.

**Not certified:** all possible functional dependencies in all live rows, absence of every orphan/duplicate, or a migration-ready fix for every table. The current assessment has no confirmed newly inconsistent business record. Do not interpret an unchanged/retain row as proof of universal 3NF.

## Confirmed normal-form departures and their treatment

### NF-D1 — Receipt item partial dependency (2NF; intentionally retained)

`purchase_receipt_items` has a non-null alternate candidate key `(purchase_receipt_id,purchase_item_id)` (`pri_receipt_purchase_item_uq`). Its `product_id` is a non-prime copied attribute determined by the proper subset `purchase_item_id` under the receipt-posting contract.

Evidence: [receipt posting writer, lines 109–110](https://github.com/adiljaved104-hub/tpz-erp/blob/1b377a59e3757f66ab737b866a18350e1a3c0406/app/Services/Purchases/PurchaseReceiptPostingService.php#L109) assigns the purchase item ID and its product ID. [PurchaseReceiptItem guards](https://github.com/adiljaved104-hub/tpz-erp/blob/1b377a59e3757f66ab737b866a18350e1a3c0406/app/Models/PurchaseReceiptItem.php#L35) reject updates/deletes.

Thus the writer contract contains a partial dependency despite the surrogate `id`. This is a **confirmed deliberate departure**, not a recommendation to delete the product fact. It preserves issued receiving identity and direct inventory provenance. Keep it. Any later consistency guard must respect immutable documents and legitimate purchase lifecycle rules; never backfill receipt products from today's catalog/purchase edits.

### NF-D2 — Current catalog compatibility labels (conditional 3NF departure)

`products` stores nullable `brand_id/category_id` plus required legacy text `brand/category`. [UpdateProduct:64–65](https://github.com/adiljaved104-hub/tpz-erp/blob/1b377a59e3757f66ab737b866a18350e1a3c0406/app/Actions/Products/UpdateProduct.php#L64) copies the current referenced names on update; creation follows the same canonical catalog assignment. `Product::displayBrandName()/displayCategoryName()` prefer relations and fall back to compatibility text.

For ID-backed current-master rows, the intended dependency is product key → brand/category ID → canonical name, while a copy is stored on the product. This is a **conditional transitive representation**, confirmed by schema and writers. NULL-ID legacy rows cannot be included in that FD unconditionally. Rename/stale-alias mismatches were not measured in B9.2; none are asserted.

Proposed S03: canonical current labels come from the referenced master; NULL-ID rows retain explicitly legacy/unknown compatibility text. Keep both legacy columns and their fallback until every caller/import/export is reviewed. Do not infer IDs from title/text, impose manufacturer/UPC uniqueness, rename original product titles or update issued document text. No product DDL is needed for the first reader-contract improvement.

### NF-D3 — Inventory identity projections and historical facts

Reservations repeat product/location alongside inventory identity, and movements record dimensions plus before/after/cost/time. Under stable current inventory identity there is non-key dimensional duplication, but immutable event-time facts must not become joins to mutable current state. Keep dimensions, lifecycle and idempotency. The accepted B9.1 samples reconciled 98 reservation and 333 movement rows; that earlier observation is not a new exhaustive certificate.

No automatic composite-FK addition or dimension rewrite is proposed. Such a constraint could block legitimate historical/lifecycle operations and would require a separate complete preflight.

## Canonical sources of truth

| Shared entity / fact | Canonical current or historical source | Required boundary |
|---|---|---|
| ERP product identity | `products.id/sku`, existing duplicate review/creation services | Original title is preserved; manufacturer IDs are not globally unique by assumption |
| Current brand/category | `product_brands/product_categories` IDs and canonical names | Legacy product text is fallback, not an independently updated master |
| Physical location stock | `product_inventories` maintained by existing transactional stock services | Do not replace current balances by an incomplete legacy replay |
| Stock provenance | `stock_movements` and bucket changes | Append-only recorded deltas, timestamps and historical costs |
| Employee custody | `inventory_allocation_accounts/balances/events` | Custody is part of physical stock, never an extra physical total |
| Responsibility / visibility | Current responsibility assignments, succession rules and existing authorization services | Ownership/visibility does not grant consumption/transfer/adjustment |
| Reservations | `inventory_reservations` and allocation reservation lines under existing services | Preserve active quantities and idempotency; no balancing repairs |
| Transit | Transfer/removal shipment, receipt, return/loss facts | Separate from location balances; use existing company aggregation rules |
| Receiving / costs | Issued receipt items and recorded inventory costing events | Current `products.cost_price` is not historical valuation or average cost |
| Orders and issued invoices | Operational order lifecycle plus issued invoice/item snapshots | Preserve explicit unpaid/paid paths, totals, VAT and document descriptions |
| Accounting | Book/period/journal/line/source identities and existing posting controls | No posting activation, mutation of posted entries or period-lock changes |
| Pakistan office finance | Office finance account/transactions in PKR, with recorded AED/FX inputs where present | No cross-currency summing or retroactive exchange rates |
| QuickBooks / external imports | Company/object/source identity plus reviewed mappings | Source IDs are not ERP PKs; preserve checkpoints, reconciliation and idempotency |
| H2 analytics | Observed captures / verified ledger history with explicit independent coverage | Read model only; never an operational stock/accounting writer |

## Identifier and JSON decisions

All 29 identifier decisions are explicit in the CSV. A suffix `_id` alone does not imply a missing FK. External response/order/device/event IDs, public handles, request UUIDs and employee codes retain their namespaces. Morph pairs retain their discriminator. Initial notification links can outlive an inbox item; upload correlation can outlive a pruned session. A new FK must not quietly enforce a different retention policy.

All 70 JSON decisions are explicit. Retain immutable snapshots/audit payloads and atomic preferences/configuration. `stock_request_items.proposed_sources` captures submitted intent; existing `stock_request_source_lines` remain the operational approval/allocation relation. Do not create a competing source-line system. `components.attributes` remains a flexible extension alongside existing typed fields; no generic EAV redesign is justified.

Two conditional candidates have typed, independently identified children: storage target entries and upload chunk metadata. Their exact proposals and gates are in [SCHEMA_PROPOSALS.md](SCHEMA_PROPOSALS.md). A structured JSON array alone does not prove an operational defect or measurable migration benefit.

## Delivery status

Design decisions are reviewable; no executable migrations are supplied. Detailed live profiles/plans and fresh bounded duplicate/identity checks are published. Existing index-usage counters remain unavailable after a single permission-denied read. The [performance report](PERFORMANCE_BASELINE.md) distinguishes measured results, source evidence and missing measurements. All unresolved semantics stay explicit rather than being guessed into a constraint.
