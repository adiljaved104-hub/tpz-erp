# PR360 R10 — Main acceptance and closure

Recorded 21 December 2026 (Asia/Karachi).

## Accepted release

The Owner explicitly confirmed: **“Main browser acceptance passed.”** This closes R10's reviewed implementation and Main release. It records Owner attestation, not a new agent browser test or an independently observed role-by-role matrix.

| Identity | Accepted value |
|---|---|
| Staging PR / deployed merge | [PR359](https://github.com/adiljaved104-hub/tpz-erp/pull/359) / `04ae32fcb4ca28d7cc9c327cfc20fc37c9fde924` |
| Main PR / reviewed candidate | [PR360](https://github.com/adiljaved104-hub/tpz-erp/pull/360) / `790717b14d9286f528ee68ea041e7379726ba1c7` |
| Main protected merge / deployed commit | `0ab8dfb13fad08cfb79ae4a592520710e36637bf` |
| Previous Main baseline | `d737b58b18fb6b3b41eacfac41ce774ec51121f4` |
| Accepted candidate / merge tree | `63db4833b9c8c7907affdb33768cb93282b5fc79` |
| Canonical deployment receipt | `/var/lib/tpz-main-r10-pr360/deploy-925384bbaffb48c0957ad91887d84ce3/receipt-03e807ebab184ae8bdab834d2af96026.json` |
| Canonical receipt SHA-256 | `b2c62bda58a9ab5b0698a5a0d15b3e8392c69147b0db8d90c674ee5872cbe6c0` |
| Owner launcher receipt | `owner-deployment-launch-fa27d3049bef49a28caf9a3243cc5ab9.json` |
| Owner launcher receipt SHA-256 | `f9114fc05aaa1756358cdb48acccc604486e869bd8c13c17319ca916306bc2f8` |

The supplied canonical receipt reports `PR360_DEPLOYMENT=PASS`, `DEPLOYMENT=SUCCESS`, the exact deployed merge above, fresh paired database/private-storage backup verified, zero migrations, scheduler restored, workers verified, maintenance inactive, Weather/Health preserved, Staging unchanged and clean worktree. There was no automatic retry or restore. Private recovery material and earlier stopped receipts remain retained; this documentation does not prune, replace or repurpose them.

## Reused validation

- Accepted Staging focused regression: **11 tests / 68 assertions**, plus Owner Staging browser acceptance. The new invocation-count regression failed against the original matcher and passed with R10's reuse correction.
- Main focused compatibility: **16 tests / 109 assertions**, route boot **928 routes**, locked Pint and exact release validation passed in PR360's accepted package.
- Final ready-event [ERP CI 50784347200](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/50784347200) and [Pint 50784347031](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/50784347031) passed; exact-candidate [Access Control QA 50769800740](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/50769800740) was reused.

R10 establishes one successful validation per recipe in the current candidate evaluation, preserving ordered first-active-valid selection and fresh evaluation on subsequent searches. It is not a measured SQL N+1 resolution, query-count reduction or production latency claim. Any future performance claim needs separate evidence.

## Next justified Staging batch

This follow-up is documentation only: close the accepted R10 release and reconcile the still-open assessment gates in [the R01–R12 record](B91_OUTSTANDING_DISPOSITION.md). It contains no application, test, dependency, workflow, schema or business-record change. No dependency installation or repeated application suite is needed for this delta; mandatory hosted checks remain in force.

The accepted B9.1 report identifies preservation requirements and conditional design/workload investigations, not eleven additional established defects. Targeted review of current Staging source reconfirms model-level movement update/delete rejection, issued-invoice content controls, catalog relation/text fallback, the fail-closed 10,000-row history cap and accounting transaction locks/idempotency checks. These observations do not certify all writers, database rows, rounding boundaries, dynamic relationships or concurrency. No additional application correction is justified by this evidence alone.

Prioritize the existing P1 R01/R02/R09/R12 gates before dependent changes. Field-level temporal contracts, domain lifecycle/key decisions and new synthetic-data/query-baseline investigations belong to deferred B9.2/B9.3 where the accepted roadmap places them. This PR records those dependencies; it does not execute those phases or approve their designs. Missing evidence is not proof of corruption, and no schema/index/data cleanup is proposed.

## Review boundary

Draft PR to Staging only. No merge, deployment or Main change is authorized by this follow-up. B9.2/B9.3 remain deferred. R10 is closed; other B9.1 findings remain explicitly gated rather than silently marked fixed. Preserve stock, scopes, portals, Technician QC, Owner financial visibility, Weather, Health Center and all business workflows.
