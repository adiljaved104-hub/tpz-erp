# Stock requests before marketplace Sales Orders

Staging-only candidate based on protected `3b16c79b`. This change must use the
existing protected PR gates and coordinated Staging release helper. It does not
promote to Main, alter Sales UI, include reservation PR310/311/318, change Sales
Order stock validation, or enable deployment automation.

## Workflow and safeguards

For Order offers an authorized existing unreserved draft Sales Order or a new
marketplace reference. Existing orders populate all required products and their
unreserved quantities; the server checks the complete set again under locks.
Already reserved, fulfilled and cancelled orders cannot request more inventory.
Pending Review recovery remains outside this change.

New references use the existing Sales identity normalization: platform plus
trimmed, case-insensitive reference. Different marketplaces may reuse a number.
Existing orders, including cancelled orders and legacy padded references, block
new pre-order requests. An additive nullable unique key prevents duplicate
requests racing on the same identity. Existing request rows are not backfilled;
the existing-order path also checks their order IDs.

All products must use one fulfillment warehouse. Submitted quantities must fit
current unreserved source balances. Optional source choices must be unique and
sum exactly to the requested quantity. Destination employee stock is excluded
from pre-order transfer sources. Every source still requires its original
holder/Owner approval; current product and marketplace scope is rechecked.

Partial approvals remain on the same request. Pre-order execution waits for all
products and all sources to be fully approved, then transfers the exact approved
custody atomically, using the existing execution ledger and retry guards. It
does not reserve or deduct physical stock. Linking never transfers, reserves or
deducts inventory. Existing Sales Order execution still uses reserveDraft.

When the Sales Order commits, link only a unique matching reference, exact
product/warehouse/quantity set, currently authorized requester, and matching
creator or handling employee. Ambiguous legacy references and mismatches remain
unlinked. Any existing matching Sales Order blocks further pre-order transfers,
even if unsafe linkage was refused. Linking and closing outstanding work append
audit history; previous source approvals, executions and transfers remain intact.

## Tradeoffs and operational edge cases

- Without fetching verified marketplace order contents, a reference and its
  requested quantities are employee declarations. Availability, source approvals,
  unique identity and later exact matching bound the operation; this feature
  does not assert the marketplace's actual ordered quantity.
- Custody transfer is not an order reservation. Another authorized sale may use
  the employee's available stock before this Sales Order is created; normal
  Sales availability validation then blocks over-allocation.
- One incomplete/rejected source delays the whole pre-order transfer. Owner can
  close outstanding work with a reason and obtain fresh approvals on a new
  request. Closing preserves stock/history; it does not reverse stock movements.
- Completed pre-order identity remains claimed, preventing a second allocation
  under a new request. If the marketplace order is cancelled after transfer,
  stock stays in recorded employee custody. Owner must review an ordinary stock
  transfer/reconciliation rather than automatically reclaiming stock that may
  already have been reserved or sold. Cancellation never reopens the identity.
- Typographical reference errors, employee changes, amended quantities and
  ambiguous legacy duplicates need Owner review. Identity is immutable. Do not
  guess links, silently increase quantities or reuse old approvals.

## Schema and recovery

Exactly one additive migration:
`2026_12_13_180000_add_marketplace_identity_to_stock_requests`.
It adds nullable marketplace FK/reference/identity and nullable unique request
key. Existing requests remain readable with null new fields. No operational
backfill, dependency resolution or environment changes are included.

Before release: require current-base release/regression/Pint gates, verify live
Staging identity/SHA, complete live-to-candidate delta, exact pending migrations,
locked dependency compatibility and an exclusive release window. The existing
helper must verify its database-only backup before the one migration. If the
live baseline has undeployed dependency changes, do not bypass the helper's
dependency guard; prepare a separately reviewed compatible release route.

Recovery uses reviewed forward code recovery with the additive columns and all
audit/execution rows retained. No automatic database rollback/restore. Monitor
failed linkage, duplicate-reference validation, approval authority failures and
execution errors. Staging acceptance must cover both classic and workspace
forms, exact-once transfer, subsequent Sales Order linkage and cancellation
without live test sales or inventory mutations outside an authorized UAT plan.
