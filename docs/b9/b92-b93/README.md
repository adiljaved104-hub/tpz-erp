# B9.2 / B9.3 — Design and read-only assessment

Accepted foundation: `1b377a59e3757f66ab737b866a18350e1a3c0406`. Branch: `audit/b92-b93-design-assessment-20261210`. Fresh live checks and backend profiles identify Staging `110b8bc18570aa72438c5604631ec7dee6c2e1c9` / `tpz_erp_staging`; Main was not accessed. H2 migration/pilot and H3 UI work remain independent.

## Review package

- [Normalization findings and canonical sources](NORMALIZATION_DESIGN.md).
- [Table-by-table key/FD/change decisions: all 248 tables](table-design-decisions.csv).
- [All 29 identifier classifications](identifier-classification.csv) and [all 70 JSON decisions](json-decisions.csv).
- [Exact optional schema proposals](SCHEMA_PROPOSALS.md): S01 storage targets; S02 transient upload chunks; S03 no-DDL catalog contract; S04 conditional nonunique index cleanup.
- [Target overview ER](target-design.mmd) and [full proposed key ER](proposed-full-schema.mmd): 248 existing tables plus two optional B9 tables. H2's separate analytics overlay is not bundled into this design.
- [Historical, monetary and scope contracts](HISTORY_MONEY_SCOPE_CONTRACTS.md) and [all 160 DECIMAL column contracts](decimal-contract-inventory.csv).
- [Performance baseline](PERFORMANCE_BASELINE.md), [six measured samples](performance-summary.csv) and [sanitized query detail/plans](evidence/performance-detail.json).
- [Integrity/index assessment](INTEGRITY_AND_INDEX_ASSESSMENT.md), [eight index decisions](index-assessment.csv), [bounded counts/index metadata](evidence/integrity-and-index-detail.json), [main Sales Orders plan](evidence/sales-orders-main-plan.json).
- [Prioritized implementation backlog](implementation-backlog.csv), [cross-module dependency/risk matrix](cross-module-risk-matrix.csv), [phased migration/rollback strategy](MIGRATION_ROADMAP.md).
- [Artifact checksums](artifact-manifest.json).

## Outcome

**Strongest measured improvement:** Stock Adjustment holder loading has a confirmed N+1: 26 queries at 10 rows, 46 at 20. A future authorized batch-load fix has a proposed <=10-query target for these Owner read paths. No fix or after-change gain is claimed.

**Integrity:** 16 bounded declared-business-key checks and ten selected parent/dimension/alias checks found zero sampled violations. Both reservation reads returned 82. This is not an exhaustive certificate across all records or all semantic candidate keys.

**Normalization:** the receipt alternate key has a source-confirmed deliberate partial dependency; preserve its immutable identity. Product brand/category copies are a conditional current-master transitive representation, with all 47 sampled aliases matching. Do not turn these findings into historical rewrite or deletion work. Two typed JSON child proposals are optional; their operational benefit and lossless representation must justify any later implementation.

**Indexes:** exact order-line overlap is confirmed by fresh metadata. Existing index-usage read was denied with MySQL 1142 once and not retried; unused/redundant-for-workload is unproved. No index was changed.

## Validation and remaining scope

Validated artifact counts, CSV shape, original table/key coverage, 250-node/711-edge proposed key ER, non-null versus nullable key classifications, all metadata checksums, sanitized evidence, and documentation-only Git diff. No PHP/application/dependency/migration files changed; full ERP suites and frontend/Blade builds were not repeated. Mermaid source is provided; full graph rendering may need a sufficient renderer limit and was not browser-validated.

Not measured/certified: complete HTTP/Livewire/Blade/network/browser time, restricted-actor performance, large-scale workloads, inaccessible usage counters, every business functional dependency, all logical-orphan/duplicate cases, or actual after-change performance. The scoped backend assessment is complete; these limits remain explicit follow-ups, not green checks.

No remote migrations, data repairs, index/column removals, historical document rewrites, permission changes, accounting activation, scheduled captures/retention, merge, deployment or Main modification. Analytics read/hourly flags were observed false. **Executable changes require separate Owner approval.**
