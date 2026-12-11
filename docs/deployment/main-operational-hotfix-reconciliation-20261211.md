# Owner review proposal — historical mixed Web Sales sourcing

This is a plan, not an approved correction or executable mutation. Shipping-code approval does not approve historical data edits or shipment execution.

## Records needing review

- SO-2026-000674 / order 659: physical item 663, TPZ-000033 × 1 has no persisted selected source or reservation. Manual item 662 / source line 24 remains supplier-direct × 1.
- SO-2026-000651 / order 637: physical item 640, TPZ-000408 × 15 has no persisted selected source or reservation. Manual item 639 / source line 23 remains supplier-direct × 20.
- Existing issued invoices 2012 and 1982 respectively must remain byte-for-byte unchanged in stored invoice data. No invoice reissue/regeneration is proposed.
- SR-2026-000056 needs no stock correction: its exact one-unit execution and matching ledger evidence reconcile.

## Approval must identify the source, not infer it

Owner should review the original sale/source selection, source-holder confirmation, any Stock Request approval, and supplier/purchase/delivery evidence. Name the exact account and quantity for each physical item. Current availability alone must never select a holder. An employee's responsibility scope does not grant approval to consume another holder's stock.

The investigation found no recorded physical reservation or consumption for either order. If the business asserts an earlier physical handover or deduction, locate its actual inventory movement and allocation event before changing any balance. Do not create a replacement deduction to match an unproven narrative. Any mismatch or changed record moves this proposal back to review.

## Proposed controlled operation after separate explicit approval

1. Record an Owner approval reference, reason, approver identity, exact order/item/account/quantity list and evidence references. Reverify Main SHA/schema and acquire the existing release/operation coordination lock.
2. In one transaction per approved order, lock the order, its items, relevant inventory and source balances. Recheck status, quantities, active reservations, manual postings, fulfillment, invoices and current authorization. Stop on any drift, duplicate consumption, missing receipt, insufficient stock, inactive source or QC requirement.
3. If a valid existing reservation or consumption is found, preserve and reconcile that evidence rather than reserving/deducting again. If no reservation/consumption exists, record only the explicitly approved source snapshot and, only if separately authorized, reserve the physical quantity through the canonical inventory service. Do not change physical available stock as part of recording the lost selection. Do not transfer general employee ownership as a shortcut.
4. Write an append-only activity event containing the approval reference, old/new source snapshot, exact linked reservation/evidence IDs, actor and reason. The source snapshot is otherwise immutable after Draft; any repair implementation must be a narrowly scoped audited Owner-only reconciliation, never a generic order-edit bypass.
5. Compare before/after physical, reserved and allocation totals and prove the operation replays without another reservation or deduction. Preserve all manual provenance and issued invoice records. Retain sanitized evidence and a read-only verification result.

This correction must not ship either order. Subsequent shipping is a separate authorized user action through the fixed workflow. Supplier-direct purchase/receipt materialization, its required permissions and renewed QC gates remain intact. No SQL update script or automatic backfill is supplied.
