# B9.3 performance batch 3

## Isolation and safeguards

Base: current Staging `e41cc78459281f3189542d6136d73143fd87e7c2`, incorporated by normal merge after resuming. Initial batch measurements used Staging `9184fc98439d2dea79cf6f41512b6d512849bf62`. Accepted PR #297 remains frozen at `060f0ceb79009831e7996a5f85731a00c90c91d2`. This branch does not copy its implementation. Its independent changes can be integrated after #297 with review of the tiny WorkspaceReservations and Dashboard service overlap. DevOps owns historical CI guard maintenance; this batch does not edit those workflows.

No migrations, dependencies, Main changes, deployment, operational balance changes or permission grants. All fixtures and profiling use disposable databases. H2 capture/read/hourly flags stay disabled. No cross-request, session, application permission or transactional cache is introduced.

## Evidence and implementation

PR297's populated profile exposed repeated per-order release eligibility and inventory authorization queries on Reservations (158 MySQL queries before its filter reuse; 149 after). A dedicated stateless presentation service now evaluates complete order bundles using the existing order/inventory scope builders and permission resolvers in bounded sets. Only booleans are returned. Orders and complete bundles are read fresh on each call, never trusted from client state. Existing OrderReservationReleaseService, prepareRelease, confirmRelease and all locked transactional authorization remain unchanged. Independent/manual holds retain their original path. No display projection grants a mutation.

Navigation performed three same-table preference reads per render. A fresh actor-scoped getMany performs one read, preserving absent vs saved-empty and legacy fallback, with no memoization. Backend navigation rules and protected items remain unchanged.

Dashboard repeated the identical scoped open-claims query for total and needs-filing counts. One conditional aggregate retains that scope and its empty-dataset zero semantics. No financial or inventory calculation changes.

## Focused validation

Dedicated MySQL8.4 and SQLite CI compares canonical vs batched release decisions at10/20 orders for Owner and a responsibility-scoped employee with a disposable existing-format release grant. Validate full bundles, fulfilled/draft denial, cross-user isolation, revoked scope, inactive employee, and denial at the actual Livewire action entry. Operational inventory/allocation/reservation/order/item/invoice hashes remain unchanged during reads; the populated fixture retains102 reserved units (82 initial plus20 synthetic service-created orders).

The same populated document and interactive text-field read profile runs on untouched Staging source and candidate: Dashboard, Inventory, Reservations, Sales Orders, Create Sales Order and Create Tax Invoice, Owner and scoped employee as authorized. It does not save forms or issue invoices. Timings are kernel/Livewire test durations, not production/browser latency or save timings. Artifacts contain sanitized query templates without bindings.

Existing NavigationPreferenceTest and relevant Workspace209 release, retry, rollback and authorization regressions remain enabled. Locked Pint, PHP syntax, Blade and asset compilation are required on the submitted SHA. Cloud has no PHP runtime; Windows disconnected before source edits, so hosted disposable validation is authoritative until local execution is available.

## H3 coordination and remaining work

Current Staging includes accepted H3.1 PR302/306 and operational hotfix PR305. Their WorkspaceReservations changes merged automatically; its dialog binding and all transactional paths are retained. The earlier H3 remote reference is codex/h31-sales-overview-reference-20261210. No Blade, CSS, SalesWorkspace, OrderForm or invoice form files are edited. Coordination messaging was unavailable (parent notification returned404); flag backend call-site overlap to H3 before integration. No duplicate UI implementation or integration branch is created. Interactive form, notification/chat and remaining Inventory query evidence is recorded before proposing further changes; do not add speculative authorization caching.

## Guarded Staging integration and rollback

Keep draft. Owner approval and DevOps disposition of inherited guards are required before integration/deployment. Recheck current GitHub/live Staging separately, accepted PR297 ordering and the complete approved delta. Require fresh checks, zero batch migrations/dependencies and no unexpected pending migrations. Use established guarded release with checksum-verified backup and exact previous/candidate SHAs; verify health/login and read-only Owner/restricted views. Recovery is code-only to the verified prior release through the same guarded process, with no data rewrite. Main is excluded.

## Resume checkpoint

At submitted b37c6928, both database jobs passed the four new tests (64 assertions on SQLite). An existing NavigationPreferenceTest icon assertion failed afterward; the new run executes the untouched current Staging comparison as well, without suppressing either failure. The corrected profile exercises Tax Invoice interactions for both authorized fixture roles and requires successful document loads. No passing baseline or final-head claim is made before CI completes.
