# Reservation shortfall after stock adjustment

This candidate preserves the accepted Main operational hotfix and changes only future adjustment-driven reservation releases. No schema change, data migration, stock restoration or historical backfill is included. Existing historical inconsistencies require separate Owner approval; preparing this candidate authorizes no deployment or data repair.

## Defect and expected state

The adjustment workflow can release some or all of an unfulfilled order reservation before removing or damaging counted stock. `InventoryService::releaseForAdjustment()` correctly updates physical reserved counters, allocation attribution, reservation state and QC reservation effects, but previously never reassessed the parent order. An order could remain Reserved with a released or short-quantity reservation.

This is a general workflow defect. Disposable reproductions against the unchanged Main runtime fail for full release, partial release and damage-related release. The counted-stock operation is not a shipment; it must not imply that the customer's order was fulfilled or cancelled.

The expected state after an involuntary shortfall is **Pending Review**, retaining the existing Confirmed Web Sales business stage. Draft represents a New order. An inventory adjustment must not silently reopen a confirmed sale as a generic draft, particularly when an immutable invoice exists. The separate explicit complete-order release workflow remains unchanged and continues returning eligible ordinary orders to Draft.

## Correction

- Negative stock/damage adjustments lock existing affected parent orders in deterministic order before acquiring stock locks. A newly appearing parent reservation causes a safe refresh/review error instead of extending the lock set after stock locks.
- Each reservation quantity released by the canonical adjustment path invokes `OrderReservationShortfallService` inside the same transaction. Reserved/Processing/Confirmed parents become Pending Review; the complete-reservation actor/time fields clear. Remaining active reservation quantities are retained.
- An append-only order status event and activity event link the transition to its inventory adjustment, reservation, actor and released quantity. Orders already awaiting review do not receive duplicate transitions. Replaying the original adjustment uses its existing idempotency ledger.
- Closed or fulfilled parent orders cannot be reopened by releasing an inconsistent active hold; the entire adjustment is rejected.
- An adjustment using only unreserved stock leaves the order Reserved. Positive adjustments and damage restoration do not acquire the new parent-order lock set.

All stock/accounting/source/receipt/invoice/permission behavior otherwise remains in the existing services. In particular this correction does not replenish inventory, create a replacement reservation, alter item quantities or prices, rewrite source selections or invoices, or activate accounting posting.

## Validation and release boundary

Focused disposable coverage includes full/partial/damage releases, normal unreserved decreases, audit-failure rollback, immutable issued invoice/items/payments, multiple affected orders, closed-order protection, ordinary-order review state and idempotent adjustment replay. Current related module coverage and exact-candidate consolidated CI results accompany the PR. The existing adjustment CI owner runs the enhanced suite; no new workflow or test owner is added.

Locked Pint and the mandatory staged hook remain required. The target-specific release declaration contains exact hashes for the current protected delta only. No dependencies, environment files, used migrations, deployment helper or automation are changed.

Any future release requires the protected review process, current GitHub/live baseline verification, the normal coordinated validation/release window and explicit Owner approval. Recovery is a reviewed forward code change retaining all emitted status/activity evidence. Do not restore a database or reset historical inventory to recover a status-only code change.
