# B9.1 R10 — focused Main promotion

Protected target baseline: `d737b58b18fb6b3b41eacfac41ce774ec51121f4`. Accepted deployed Staging release: PR359 merge `04ae32fcb4ca28d7cc9c327cfc20fc37c9fde924`, source candidate `c9ddfe74cd27b163355b2896d22ef301297fe0ac`.

## Acceptance and exact scope

Focused Staging browser acceptance passed on 21 December 2026 in the Management session authenticated by the Owner. Existing demo product TPZ-000001 returned both 16GB/512GB and 32GB/1TB current configurations as buildable; preferred recipe details refreshed when configuration changed. Product TPZ-000002's inactive/version-stale configuration was excluded and previous recipe details cleared. Forms were cancelled without saving or confirming shipment. The same six product/component stock rows had identical before/after checksums; visible order/reservation/stock counts remained unchanged. Other-role scope evidence was reused from the accepted automated regressions, not represented as freshly browser-tested. No Staging test records, permissions or stock were changed.

This branch starts from protected Main and promotes only the accepted R10 service/test blobs, its required MySQL CI coverage and release/disposition records. It does not merge Staging history or replace Main-specific workflows. In particular, Main's Sales UI asset-provenance steps and existing broader workspace tests stay intact; only the R10 test step is added. Main's B7.8 notification/portal corrections, Weather, Health Center and existing authorization/business workflows remain outside the code delta.

The matcher reuses a successful real validation result only inside one candidate evaluation, preserving ordered first-active-valid selection and revalidation on later requests. No cross-request cache, inventory/accounting writer, schema, dependency, frontend source or live setting changes. This addresses redundant validation, not a measured live SQL N+1 or latency claim.

## Validation contract

Reuse accepted Staging SQLite evidence (11 tests / 68 assertions), its expected failing baseline reproduction, MySQL regression and ERP/Pint success. Run focused matching and existing Main portal/Weather/Health/QC compatibility on the new Main candidate; retain normal mandatory Main CI/Pint and the unchanged exact release validator. No unrelated local builds/audits or package upgrades. Final counts, full commit and hosted run IDs are recorded in the PR and guarded review package.

## Release/recovery boundary

Draft Main review only. No Main merge/deployment is authorized. A deployable protected Main merge SHA does not yet exist; do not deploy the candidate or GitHub's provisional merge-test ref. After separate authorization, refresh current required checks, protected baseline/head, review threads and exact merge parents/tree/scope before binding a clean release checkout and Owner command.

Main retains the supervised release contract used for PR358: coordinated 75–90-minute window with other releases/external writers excluded, cross-environment locks and stop markers, private completion/recovery verification, full effective private FPM/runtime/database/migration checks, Main-only scheduler pause and exact worker drain/restoration/probes, owned maintenance, fresh verified paired database/private-storage backup plus exact baseline code/environment/assets/runtime/scheduler recovery. A zero-migration code change does not waive that Main contract. Revalidate Weather/Health, environment/assets, permissions/portals and Staging preservation before success. No Main data or asset copy from Staging.

The previous PR358 canonical success receipt is `/var/lib/tpz-main-b78-pr358/deploy-5d38db22d59f4ba797efba150a8379de/receipt-dfff296117b24d7ba00c24a242d540f6.json`, SHA-256 `819eba613b7235bf3a2856c4835012649a83d46f93132b64037a7508497864d8`, retained from the Owner's deployment evidence. Root-private receipt/recovery bytes and backup freshness require fresh privileged verification at actual release preparation; this record alone does not certify their current availability or grant clearance. Do not replay PR358 operators pinned to the old `8a6291b0...` baseline or relabel its backup provenance as this new baseline.

Every failure stops and retains exact stage/receipt/logs; no automatic retry, rollback, SQL restore, role change or guard workaround. Recovery requires reviewed, specifically authorized action. Main browser acceptance follows any later authorized deployment separately.

R01–R12 disposition remains verbatim in `docs/b9/B91_OUTSTANDING_DISPOSITION.md`; gated reference/precision/schema/index/retention proposals remain open. This promotion does not close all B9.1 findings or begin B9.2/B9.3.
