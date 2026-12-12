# Staging integration of Main operational hotfix

Integration baseline: GitHub Staging `c50e0151aece793e0b6ef09c7a26c9357561dc06`.

Source: Main-based hotfix `bdb5584676a632fd6ca799a3036dd0123f21ccbe` / PR #304, based on Main `0f26a0b1`. Only its one correction commit is applied; no Main history merge or H2/H3/B9 promotion into Main occurs.

The isolated integration resolves the stock-source presentation conflict while retaining Staging's existing `ViewRevenue` gates on selling price and line total. Existing Staging workspace/dialog changes remain. Git mapped Main's operational CI owner to Staging's existing `pr294-pr295-staging-qa.yml`; its only integration change is adding the two hotfix regression suites to that existing consolidated owner. The release declaration is regenerated against this exact Staging baseline rather than carrying Main's hashes forward.

One pending additive migration is expected: `2026_12_11_150000_add_stock_source_snapshot_to_order_items`. No backfill, Main data correction, shipment, transfer retry, invoice reissue or activation of the separate DevOps automation is included. All required Staging release/regression/Pint checks must pass. Recheck the live Staging SHA and exact pending migrations before the guarded release, and coordinate with the H3 owner to prevent concurrent deployment.

The DevOps coordinator reported no active/queued deployment or reservation; automation from PR #299 is not activated. H3 follow-up development remains independent and must be preserved. Operational Staging validation and Main approval are separate checkpoints. Main release and historical reconciliation remain explicitly Owner-gated.
