# B9.2 — Exact proposed schema changes (review only)

**No executable schema change is authorized.** These are individually gated proposals, not a migration batch or a promise that every proposal should be implemented. H2's ten analytics tables and release procedure remain independent. No current field/table/index is removed by this assessment.

## S01 — Optional storage-target relation

Evidence: `SalesConfigurationService.php:86-89` accepts `target_storage_layout` entries with `slot_key`, positive numeric `capacity_gb` and optional `interface`. Existing `target_storage_total_gb DECIMAL(12,4)` has its own meaning and must not be recalculated from entries silently.

**Proposed additions:**
- `sales_configurations.storage_layout_state VARCHAR(16) NULL`: allowed NULL (not classified), `unspecified`, `empty`, `entries`.
- `sales_configurations.storage_layout_shape VARCHAR(8) NULL`: allowed NULL, `list`, `object`. State/shape consistency is checked by the approved writer and, where compatible, a CHECK; an unspecified layout has NULL shape.
- New `sales_configuration_storage_targets`:
  - `id BIGINT UNSIGNED` PK.
  - `sales_configuration_id BIGINT UNSIGNED NOT NULL`, FK to `sales_configurations.id`.
  - `ordinal INT UNSIGNED NOT NULL` for original iteration order.
  - `original_key TEXT NULL` for original associative key where present.
  - `slot_key VARCHAR(64) NOT NULL`.
  - `capacity_gb DECIMAL(20,8) NOT NULL CHECK(capacity_gb > 0)`.
  - `interface VARCHAR(120) NULL`; preserve NULL versus an explicitly empty string.
  - `projected_at TIMESTAMP(6) NOT NULL`: actual projection time, not invented original entry creation time.
  - UNIQUE `scst_config_ordinal_uq(sales_configuration_id,ordinal)`, also covering the parent lookup.
  - Proposed owned-child FK deletion policy: CASCADE only when an already-authorized current configuration parent is legitimately deleted. No issued order/recipe snapshot is linked to this child relation or cascaded. Confirm all parent deletion guards before approving DDL.
- No UNIQUE on `(configuration,slot_key)`: current validation does not establish distinct slots.
- No guessed FK from `slot_key` to a current hardware slot. Product/profile/configuration version identity must be proven before any such relation.

**Representability gate:** existing JSON can contain associative keys and numeric values beyond the proposed decimal range/scale. No truncation, rounding, key loss or inferred backfill is allowed. Test exact key/order/shape/capacity/interface parity; leave any unrepresentable row on the original JSON path and block complete cutover until the design is adjusted. NULL and [] do not imply “no physical disks”; they describe target-intent coverage only.

**Rollout:** approve semantics → additive empty schema → separately approved bounded projection with actual timestamps → dual-write through the existing service transaction → compare both representations → separately approve reader cutover. Keep JSON throughout the rollback window. Initial state/shape columns remain NULL; no automatic backfill, scheduler or activation.

## S02 — Optional upload-chunk relation

Evidence: `CustomerReturnVideoUploadService.php:137-181` handles individual indexes with `md5`, `sha256`, `bytes`; duplicate content must match. Its existing `pruneExpired()` deletes the temporary session after successful file cleanup (line 313). Final evidence is a separate retained record.

New `customer_return_upload_chunks`:
- `id BIGINT UNSIGNED` PK.
- `upload_session_id CHAR(36) NOT NULL`, **same character set/collation as the actual parent UUID PK**, FK to `customer_return_video_upload_sessions.id` (the parent is not BIGINT).
- `chunk_index INT UNSIGNED NOT NULL`.
- `md5 CHAR(32) NOT NULL`, `sha256 CHAR(64) NOT NULL`, ASCII/binary comparison; preserve validated checksum semantics.
- `bytes BIGINT UNSIGNED NOT NULL CHECK(bytes > 0)`.
- `observed_at TIMESTAMP(6) NULL`: actual receipt time for future captured chunks; NULL where original per-chunk time is not recorded.
- `projected_at TIMESTAMP(6) NOT NULL`: actual relation insertion/projection time.
- UNIQUE `cruc_session_index_uq(upload_session_id,chunk_index)`; parent-prefix lookup is covered.
- FK `cruc_session_fk` uses ON DELETE CASCADE for **transient chunk metadata only**, matching existing session pruning. No cascade to final evidence, returns, inventory or accounting.

Keep the existing `chunks` JSON while introducing a verified dual representation. Preserve existing locks, retry checksum rejection, expected-byte verification, resumability, finalization and expiry. Reusing a session/index with different content must still reject. Do not add a new cleanup schedule or retention policy. Do not fetch or rewrite stored media during design/backfill. A future implementation needs an explicit flag/rollout gate; none is activated here.

## S03 — Canonical brand/category contract, no product DDL first

Affected: `products.brand_id/category_id/brand/category`, brand/category masters and current readers/import/export. Reuse existing relationships and indexed IDs; preserve nullable legacy mappings. No column removal, inferred identifier assignment, title rewrite or historical document update. Exact first change is reader/writer consistency under existing authorization, not a migration.

## S04 — Conditional exact index cleanup

Candidate: remove **only** nonunique `order_items_order_line_index(order_id,line_number)` if workload/plan evidence proves no benefit. Preserve `order_items_order_line_uq(order_id,line_number)`, PK and every other constraint.

Before any executable PR, verify live index direction, prefix lengths, visibility, column order/collation and FK support; obtain paired plans and write/read measurements. Removing a logically overlapping index is not automatically a speed improvement. Seven other prefix candidates remain retain decisions. No index was dropped or made invisible.

Rollback for this one candidate would recreate the exact previous nonunique index definition after approval; rehearse lock time. Do not alter the unique key to make a failed constraint pass.

## Non-proposals and dependencies

No generic polymorphic entity registry, mass FK addition, new EAV system, currency precision standardization, product deduplication, receipt decomposition or historical event rewrite. Reuse existing source lines, configurations, slots, inventory services, currencies and permissions.

Storage targets depend on configuration/profile/version contracts and issued upgrade snapshots. Upload chunks depend on UUID collation, temporary session lifecycle, file integrity and return authorization. Neither changes physical stock, reservations, allocation balances, posting controls or invoices. Any discovered legacy discrepancy is a reportable fact, not permission to repair it.

## Approval and rollback gates

Each proposal is a separate optional implementation slice. Require exact approved baseline/candidate, lossless representation evidence, disposable MySQL/SQLite rehearsal where applicable, no operational-data change, unchanged permissions, locked dependencies and relevant focused tests. A remote migration needs its own Owner approval and the existing guarded release with fresh verified backup.

Code rollback disables the new readers/writers and retains populated new relations and old JSON. Do not automatically DROP populated tables/columns, delete projection history, rerun partial migrations or restore a database. Inspect current state and use a separately approved recovery decision. No Main action is authorized.
