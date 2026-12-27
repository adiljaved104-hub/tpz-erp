# Consolidated accepted B9 and quantity KPI Main promotion

Preparation only; Main merge and deployment require separate Owner approval.
Baseline: `8f34bab0267c0874411188daf309cf361bf81ef6`.
Accepted Staging: `c6c9ad122d0ab468b15d140c46a9bc4309a5d281`.

The pending B9 delta is only PR372's bounded inventory-history read optimization
and regression. Earlier PR367 invoice history and product-selector work is
already in Main and is preserved. Combine that accepted delta with PR379's
Dashboard, Sales and Returns & QC record/unit metrics. Owner reported PR379
Staging acceptance passed. This supersedes the separate draft PR373 promotion.

Application, view and regression blobs are identical to accepted Staging. Keep
Main's existing QA, portal behavior, latest Sales Workspace, Sales Reservations,
PR323 stock requests, historical financial facts, employee scope and asset
provenance. The only workspace CI addition runs the new quantity suite through
its existing owner. Do not merge Staging wholesale. No migrations, dependencies,
frontend source/assets, stock/refund/accounting writers or permission changes.

Reuse PR372's 15 tests/66 assertions and accepted behavior, plus PR379's focused
and corrected-receipt evidence, all 21 Staging ERP gates, Pint, verified guarded
deployment and Owner acceptance. Mandatory fresh Main-base CI and Pint remain
required for this combined candidate; no duplicate local application tests or
asset build is needed. The existing Main CI still records asset provenance.

After authorization, use normal protected merge and verify actual merge parents,
approved tree and exact path/blob hashes. Reconfirm deployed Main and Staging,
no competing host maintenance or release, both existing locks and stop markers.
Reuse the supervised Main mechanism: pause only Main scheduling, drain only its
three verified workers, establish owned maintenance, capture private code,
environment, runtime and scheduler recovery, and create/checksum-verify a fresh
paired database/private-storage backup before the exact cutover. Expect zero
pending/executed migrations; preserve installed assets, dependencies, Weather,
Health Center and Staging. Restore exact scheduling/workers and verify HTTP,
runtime, migration set and recovery receipts. Stop on guard failure, retaining
evidence without automatic retry or code/database restoration.

Accepted KPI semantics remain visible: partial/mixed return card counts overlap
and must not be summed; cancelled return records remain in Total Returns while
unit totals exclude cancellations. Return dates select the created cohort and
show its current receipt/QC progress. Owner Main acceptance should compare known
orders/returns and a familiar inventory history range using existing authorized
accounts. No genuine stock transaction needs replaying to validate these reads.
