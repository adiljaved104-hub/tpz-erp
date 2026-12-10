# B9.2/B9.3 — Phased implementation and rollback strategy

No phase below has been executed. Design acceptance does not authorize code fixes, DDL, data projection, feature activation or release.

| Phase | Exact gate | Rollback / preservation |
|---|---|---|
| 0. Review | Approve the relevant backlog item, business contract and exact affected paths; keep H2/H3 independent | No runtime change |
| 1. Measured read optimization | First consider B93-01 application-only authorized batching with synthetic Owner/restricted/shared-scope tests | Revert exact code commit; no schema/data rollback |
| 2. Schema rehearsal | For separately approved S01/S02 only, rehearse additive DDL on disposable MySQL/SQLite, FK collation/type, uniqueness, CHECKs and lock duration | Disposable rehearsal only; no remote operation |
| 3. Additive Staging release | Exact baseline/candidate, applicable CI, fresh checksum-verified backup, expected migration filenames and official guarded release/operator gates | Old readers remain active; never edit old migrations or drop populated relations |
| 4. Approved projection | Separately approve bounded representable records; actual projection timestamps, resumable/idempotent writes, original JSON retained; no invented per-entry history | Stop new writers/readers; preserve source JSON and populated observations; inspect partial state before retry |
| 5. Dual representation | Existing authorized service transactions update both forms; exact shape/key/order/capacity/hash/bytes/null parity; scoped tests | Switch back to old code path; retain both representations for investigation |
| 6. Reader cutover | Separate approval after semantic, privacy, version and performance acceptance | Disable new reader; do not rewrite historical documents or automatically delete new facts |
| 7. Optional index slice | S04 only after usage/paired-plan evidence, exact old definition, unique/FK coverage and lock rehearsal | Recreate exact approved nonunique index if required; never relax unique keys |
| Future contract phase | Any removal needs a new decision proving no active readers/writers, retained-history requirements and recovery window | No automatic DROP, truncation, cleanup or backup restoration |

Schema proposals are in SCHEMA_PROPOSALS.md. Mandatory before any cutover: unchanged physical/custody/transit totals, reservations, financial totals/currency, current responsibility scope, historical descriptions, posting controls and Marketplace lifecycle. All SQL projections/backfills are future data changes requiring their own review. No scheduled analytics capture/retention is activated.

A partially failed migration/release must be inspected using its exact migration, backup and deployed state. Do not blindly rerun, expose a partially migrated app, force-push, execute down() on populated history or restore a database as routine code rollback. A restore is a separate recovery authorization. Main/UAT requires separate explicit approval and is excluded here.
