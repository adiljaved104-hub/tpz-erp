# B9.3 — read performance batch 2

## Scope and ownership

This is a new performance-only branch from Staging `9184fc98439d2dea79cf6f41512b6d512849bf62`. Accepted PR #295 is classified under B9.3; its historical branch/workflow/file names remain unchanged.

The separate #294 session owns the combined #294/#295 integration. This batch does not change its Stock Adjustment, OrderForm, Web Sales, TRN, invoice service or migration files. Earlier local integration exploration was stopped and remains unpublished. No H2/H3 changes are imported.

## Confirmed changes

1. Products performed 90 repeated per-record existence/scope checks in the prior fixture. ProductAuthorization now offers a read-only batch projection using the SAME applyVisibilityScope and ProductPermissionResolver, with current product existence enforced by one bounded ID query.
2. A server-only Livewire component hook starts that projection during Products rendering and clears it after render or exceptions. No public component hook/action is added. It is request-scoped, keyed by actor, never serialized to Livewire/session/cache, and contains only current-page IDs and boolean decisions. Other actors and missing IDs fall back to fresh canonical authorization. Policy view/update and table presentation consult the projection only during rendering.
3. ProductAuthorization::allows/authorize and all writer services remain fresh and unchanged. A regression verifies clients cannot start a batch by calling a component rendering method. This Livewire version permits public rendering hooks, so the implementation uses the server ComponentHook API instead. Revoked scope is rechecked by authoritative authorization even while a prior display projection exists.
4. TaskQueryService::summary groups three status counts into one query, retaining the same authorized Builder and active-status predicate. Grouped/limited builders retain the legacy path. Completion, overdue and due-soon rules are unchanged.
5. Dashboard's approved/partially-received purchase counts share one conditional aggregate under the existing permission check. This also benefits Inventory Overview's use of the Dashboard service.

6. The populated Inventory profile exposed per-movement lazy inventory loading. Eager load only inventory identity keys for the already-scoped recent movements; the existing fresh movement authorization remains unchanged.

No new palette/layout, product data changes, title rewrites, financial calculations, invoice snapshots, reservation rules or permission grants.

## Focused verification

- Disposable MySQL 8.4 and SQLite only. No VPS tests.
- Actual Products Livewire renders at 10/20 records for Owner and responsibility-scoped Manager. Enforce bounded query growth and a total query budget. Assert unrelated products and cost fields remain hidden.
- Batch decisions versus canonical permissions, cross-actor fallback, scope revocation, exception cleanup, and lifecycle-hook direct-call rejection.
- Grouped task counts compared to the original seven-query calculation with real synthetic statuses and authorized/filter-specific queries.
- Populated initial HTTP documents: Dashboard, Products, Inventory, Sales Orders, Sales Reservations, Create Tax Invoice.
- Synthetic fixture: 44 products, initial 82 reserved units, plus 20 legitimate demo Sales Orders reserved through the existing service (102 reserved units before profiling). No shipment, accounting posting or invoice issuance is performed. Hash operational inventory, allocation/reservation ledgers, orders/items/fulfillment snapshots and invoices before/after reads.
- Matched unchanged Staging application source runs the same populated document profile. Record counts, SQL duration, kernel/render duration and repeated SQL templates without bindings.
- Existing ProductAuthorization, TaskWorkflow and TaskResourceList regressions cover affected canonical behavior.
- Locked Pint/PHP syntax/Blade gates. A temporary runner formatting correction still FAILS the submitted commit and emits a reviewable patch; it never counts as accepted formatting.

Timing samples exclude browser/network/assets/deferred requests and are not production SLAs. Final measured results and limitations are reported on the draft PR; no improvement is claimed before measurements pass.

## Guarded Staging release / rollback plan

Owner approval remains required. Verify exact candidate, current GitHub/live Staging identities separately, complete approved delta, successful final-head checks, zero dependency/migration changes and no unexpected pending migrations. Reconcile any concurrent changes before release. Use the established guarded Staging workflow with a fresh checksum-verified backup and exact previous/candidate SHAs. Verify commit, maintenance exit, health/login and read-only Owner/employee lists. Rollback is code-only to the exact verified previous release through the same guard. Do not roll back or rewrite historical data. Main is excluded.

## Deferred evidence

Populated profiles may reveal further list bottlenecks; implement only confirmed low-risk fixes outside the files owned by #294. Create Tax Invoice is measured but its services remain unchanged while the operational session integrates invoice/TRN changes. Historical inventory reporting and H2 capture activation remain separate work.
