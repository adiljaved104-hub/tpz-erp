# B3 — Renewed Platform Sales direct shipment

## Release boundary

Based on approved Staging `0ae089fba7286405af22e67b26b99e8ddcc641f0` (PR242/243). No schema, dependency, invoice, payment, accounting or Responsibility B3/B4 changes. Draft Staging review only; no deployment or live records changed.

## Authorization and implementation review

- Independent advanced Orders permission `order.renewed_direct_ship_without_qc`. Only Owner has a role default grant; Admin and other employees require an explicit Allow. Block and Role Default use the existing override service. Normal View, Fulfill and current complete-order responsibility scope still apply.
- Platform classification uses the existing marketplace relationship and absence of a Web Sales channel. No platform names are special-cased. A Web Sales grant cannot authorize Platform shipment or vice versa, including at the shared service entry point. Ordinary manual orders without a platform are excluded.
- Existing `OrderService::fulfillCore()` handles reference preallocation, Order/item locks, reservations, costing, allocation ledger, stock movements, status, rollback and idempotency. The channel permission is checked before processing and again under the Order lock. Employee status and permission grants are refreshed for the capability recheck rather than reusing pre-lock cached grants.
- Existing QC dispatch checks retain failed/rework, device/product/certificate/inspection/version/warehouse validation and transaction/device locks. No synthetic QC pass, assignment or certificate is created. Normal QR dispatch is unchanged.
- Platform audit event: `order.platform_renewed_direct_shipped_qc_override`, in the same transaction as inventory posting. Includes employee/user, order/fulfillment references, marketplace identity, product/quantity lines, reason, UTC time, source and idempotency key. Existing Web event and historical entries are retained. Replays cannot relabel a normal fulfillment as an override.
- Filament Order details, Sales Workspace popup and Mobile Order action reuse the explicit warning/reason/confirmation flow. The normal shipment action is not silently given an override.

## Mobile source compatibility (not device certification)

Read-only inspection of `tpz-mobile-build19-release-20261124`, commit `48840e408a94423b2552bcb6dd5ecfcb33706275`:

- `src/app/(app)/record.tsx` renders arbitrary server-provided actions, posts to the action-key route with a retained idempotency key and reloads details after success. There is no action whitelist excluding this action.
- `operation-ui.tsx` supports multiline reason and boolean confirmation fields, shows the server confirmation message and prevents a second in-flight submission.
- The existing `direct-ship-qc-override` API action schema is reused for both channels. This inspected client needs no native changes. Installed employee versions and actual device rendering have not been verified; Owner Mobile UAT remains required.

## Focused QA design

Dedicated `platform-renewed-direct-shipment-qa.yml` uses PHP 8.3, locked Composer/npm dependencies, temporary APP_KEY and separate disposable MySQL 8.4 schemas for B1 Reports/exports, B2 Web/normal QR/sourcing and B3 Platform. Includes asset build, syntax, Pint, Blade and zero-migration/dependency boundary checks.

B3 tests use committed synthetic fixtures without an enclosing test transaction and enforce the production reference-sequence guard. Coverage includes configured marketplaces, channel isolation, default/Admin/Block/Role Default, normal permissions, locked revalidation, responsibility transitions without ownership transfer, QC rejection, costing/reservations, failure after actual stock posting, concurrent workers, retries, Filament/Livewire and Mobile submission.

Local MySQL 8.4.3 results: B3 16 tests / 217 assertions; B2 direct-shipment 18 / 178; B1 Reports/exports, catalog and responsibility 49 / 301. PHP syntax, scoped Pint and diff whitespace checks passed. Final GitHub CI additionally verifies fresh assets, normal QR and legacy sourcing on clean disposable schemas; consult the PR checks for the final-commit result.

## Owner release gates

Review focused CI at the final commit; test both channel grants independently in Staging and verify Mobile warning/confirmation on installed clients. Only after approval merge/deploy through the existing guarded PowerShell helper with a freshly verified Staging baseline, backup and zero expected migrations. Main/UAT remains out of scope.
