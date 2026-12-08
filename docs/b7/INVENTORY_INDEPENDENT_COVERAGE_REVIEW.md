# Independent inventory coverage and integrity review

Baseline: Staging `0b21182e30c7b45c737d8caf3414afe56afc7f66`; Main is excluded. No migrations, captures, correction postings or schedules are part of this patch.

## Implemented read correction

Coverage is per field, metric and authorized warehouse. Sellable needs available + reserved; damaged needs damaged only; QC needs QC quantity only; physical/company owned needs available + damaged + QC + non-sellable. Valuation additionally needs recorded contemporaneous cost and bucket values. A value reconciliation failure cannot suppress a verified quantity. Every row in the required dataset must reconcile; no partial aggregate is presented as a complete total.

Reconstruction validates the complete tail from the current projection backwards to a recorded opening for the selected period. A discontinuity older than that opening does not invalidate a separately proven later interval. A break at/after the opening, an internally inconsistent delta, or a latest-state mismatch still fails closed. This does not change or repair any record.

Zero before creation is allowed only with a proven row birth after the opening, birth no later than its first event, and an origin that actually reconciles to zero for the required field. Backdated effective events preceding row creation do not qualify. No current cost is used for earlier valuation. Zero pooled quantity contributes zero without inventing an average cost; positive pooled quantity requires known historical cost.

QC/non-sellable quantities use their independent immutable bucket ledger. Zero defaults are bounded by the known bucket baseline or a proven physical row lifetime; no arbitrary pre-ledger extension. Positive first bucket openings require their own anchor. Bucket values are validated separately. Existing employee/responsibility and financial authorization remain in front of reads. Unproven allocation and transit history remains unavailable.

## Read-only candidate check on actual Staging

The candidate's pure evaluator was executed in memory within an explicit read-only database transaction, rolled back; no server file/application deployment. Live deployed SHA remained `0b21182e`. All periods used PKT calendar boundaries. The complete source-domain read returned these independently verified series:

| Selected period | QC Pending | Amazon UAE | Company Units / Sellable / Damaged / Value / Main Warehouse |
|---|---:|---:|---|
| 1 July–8 December | unavailable | 15 period-end | unavailable |
| Today | 2 | 15 | unavailable |
| Week | 2 | 15 | unavailable |
| Month | 2 | 15 | unavailable |

Compared with the original diagnosis, Amazon's longer interval becomes provable through genuine zero-origin row births, rather than requiring every row to exist before the selected opening. This is a new explicit proof rule, tested against nonzero carried openings and backdated rows; it is not zero-filling unknown legacy history. Low/out-of-stock still require historical product membership/threshold facts. Reservation projection and active reservation total were both **82**, unchanged.

## Integrity classification (no corrections)

See `INVENTORY_INTEGRITY_CLASSIFICATION.csv` for each recorded exception (inventory/field/movement ID, UTC timestamp and confirmed category). Counts can overlap and must not be added as distinct bad products:

- Incomplete legacy history: inter-event quantity chains fail on 20 available rows (69 links), 12 reserved rows (46 links), five damaged rows (nine links). Fifteen rows have effective movements earlier than row creation. This confirms missing/contradictory historical linkage, not who caused it or whether a legacy import/direct edit/omitted event was responsible.
- Missing opening balance: 15 inventory rows begin with a nonzero physical before-state. A nonzero carried opening is not an arithmetic error; its earlier origin is unrecorded. Separately, 32 rows first appear after the July opening; proven post-opening births can be zero before existence, otherwise opening coverage remains unknown.
- Historical cost inconsistency: 19 rows / 35 failed cost links. 48 missing before-costs and two missing after-costs are observations; a NULL before-cost on an initial empty receipt is not automatically an error.
- Projection mismatch: seven latest field disagreements across six inventory IDs. Available: 8/15/16; reserved: 8/22; damaged: 12/21. No current balance was changed. All examined individual quantity deltas were arithmetically valid; the failures are between events or versus the projection.
- Allocation opening deficiency: migration-time reserved openings were copied into mutable balances/lines but not into the immutable legacy allocation event. Unit-event replay reconciles all 51 allocation balances; a zero-based reserved replay lacks 15 opening units across 12 balances. Do not label these as erroneous current reservations.
- Source-attribution/reconciliation differences: nine physical available units lack matching allocation totals (inventory 18:1, 119:8); physical reserved 82 versus allocation-reserved 15 differs on inventory 1/2/6. Do not convert differences into an invented system/unallocated account.
- Transfer history completeness: status events do not cover every quantity movement; old removal quantity events are missing while physical movement evidence exists. Current examined transit is zero. Source-specific reconciliation is still needed before transit-inclusive historical totals are certified.

Root provenance beyond these confirmed categories is unresolved without original posting/import evidence. No operator fault, duplicate posting or missing physical unit is inferred solely from a failed historical link.

## Remaining review

The final schema is in `INVENTORY_ANALYTICS_SCHEMA.md`; the ER diagram is also available as `inventory-analytics-er.mmd`. No B9 design document was present in the repository; compatibility is an explicit identifier/versioning strategy, not certification against an unseen B9 schema. Browser visual acceptance and scheduled snapshot functionality are not claimed. Upper KPI views/styles remain untouched.


## Focused verification

Local synthetic regressions passed: 17 tests / 73 assertions across field/metric isolation, complete warehouse totals, interval anchors, zero-origin birth, unknown valuation, employee rejection, nonfinancial SQL column selection and unchanged sparkline presentation. Existing Dashboard date-selector/authorization entry point passed: 1 test / 4 assertions. PHP syntax and locked Pint passed on all four changed PHP files. Blade compilation and frontend build passed (29.01s build report). The staged Pint hook is the final commit gate. No repeated full-suite run or remote migration was performed.
