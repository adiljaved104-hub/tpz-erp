# B7.7-H2 inventory analytics — Staging review

Implementation started from verified Staging `f79ee6e141cccb76e5f6589c8cd6c9f40c530502`. At resume on 10 December, GitHub Staging was `0c2be6de7f0554437c85690eed1bc7756d119128` and Main was `98eede6d7acb102504eae920ef3b11fb74d362c5`. Main is not a release target. Newer Staging workspace changes are preserved when integrating the development branch.

## Delivered behavior

The reviewed ten normalized tables and capture-qualified keys are implemented by exactly three new migrations:

- `2026_12_08_160001_create_inventory_analytics_1`: captures, products, warehouses, source watermarks.
- `2026_12_08_160002_create_inventory_analytics_2`: physical positions/values and separate transit positions/values.
- `2026_12_08_160003_create_inventory_analytics_3`: temporal accounts and custody allocations.

All foreign keys stay inside analytics and use RESTRICT. DECIMAL(20,4) monetary facts retain the recorded average/dispatch cost and separate QC/non-sellable book values. NULL with coverage 0 means unknown. CHECKs enforce quantity, coverage, monetary and timestamp consistency. Thirty engine-native triggers reject inserts/edits/deletes against published observations. Existing source tables, balances, indexes, accounting controls and employee grants are unchanged.

Capture uses one MySQL repeatable-read transaction (SQLite transaction in compatibility tests), nonlocking source SELECTs, batched analytics inserts, complete-domain count validation and atomic header publication. A unique environment/hour/version/basis key prevents duplicate publication; retries return a complete existing observation without updating it. A failed capture leaves no committed partial facts. The actual observation time is distinct from the requested slot, so late attempts never backfill an earlier balance. Source max IDs/timestamps are provenance, not proof of old ledger continuity.

Current Owner authorization is required for manual capture. The command requires exact environment/database confirmation. Captures are rejected on Main/UAT/production identities. Scheduled system capture additionally requires a separate disabled-by-default flag; no new human permission exists.

History reads perform at most six batched analytics reads for an opening plus up to twelve actual points. Current responsibility, product/location identity and own current allocation account scope are applied before aggregate delivery. Unscoped management sees physical stock plus distinct transit, not physical plus employee allocations. Scoped staff sees only its currently authorized custody; it never selects value tables. Existing financial authorization is checked before cost SQL. Historical account/team facts never revive an ended grant.

A missing cost suppresses only valuation; reservation coverage controls sellable/stock-status metrics; an incomplete location does not suppress another complete location. Missing mandatory facts are never partial totals or zero. Snapshots use captured stock thresholds and existing product-grouping predicates. Sparse observed points are labeled with actual timestamps and no percentage unless valid opening, closing and interval coverage exists. A single observed point is a dot. Existing verified-ledger histories retain their own label and take precedence independently per metric. No curve mixes these two bases. The upper KPI design is unchanged.

The existing management team/employee selector fallback remains unavailable for historical graphs; it is not replaced with company totals. Own-employee custody snapshots are supported through the existing company/My Responsibilities path. No new employee-holdings or financial reporting interface is added.

## Local rehearsal evidence

- MySQL **8.4.3**, dedicated data directory under this worktree, localhost port **33379**, disposable schema `tpz_b77_h2_test`. The three new migrations applied successfully against the actual existing application schema. Focused analytics and pre-existing ledger-history suite: **26 tests, 138 assertions passed**.
- SQLite in memory: analytics, existing ledger history and approved upper KPI presentation: **28 tests, 147 assertions passed**. Additional observed-time presentation coverage is recorded in CI.
- Checks cover atomic publication, known/unknown fields, composite FK/CHECK rejection, published immutability, rollback refusal on populated tables, synthetic failure/retry, strict manual/scheduled guards, independently covered fields/locations, current scope revocation, financial SQL privacy, transit exactly once and retention of original recorded costs.
- All **82 synthetic active reserved units** remained unchanged throughout capture tests. No real operational data was used. A synchronized two-process MySQL race forced both workers to observe a missing hourly key before insertion: both returned capture 59, exactly one row was published for that key, and the capture count increased from 26 to 27 with 82 active reserved units unchanged.

### Measured storage and latency

A reproducible disposable-only tool is `scripts/quality/benchmark-inventory-analytics.php`. It refuses a populated source rather than cleaning records. The explicit `--measure-existing` recovery option accepts only the exact preserved 13-capture synthetic fixture; it does not delete/overwrite observations. This was used after the first measurement attempt had left reads correctly disabled by default.

Fixture: 42 products, 47 physical positions across two populated locations, 3 accounts and 51 allocation balances. Thirteen more observations were appended to the original thirteen. At 26 captures the tables contained 1,222 position rows, 1,222 position-value rows, 1,326 allocation rows, 1,092 product facts and 312 watermarks; no transit in this storage fixture (transit correctness has a separate regression).

Actual allocated MySQL `.ibd` files, including indexes: **1,769,472 bytes at 13 captures**, **2,228,224 bytes at 26 captures**; growth **458,752 bytes (448 KiB) for 13 observations**, approximately **34.5 KiB per added observation** over this small window. Minimum tablespace allocation and index growth are nonlinear; this is not a guaranteed long-term per-row/year estimate. Retention remains absent/off.

Twenty warm history reads: **p50 50.33 ms, p95 65.84 ms** wall time; measured SQL p50 **38.64 ms**, p95 **53.15 ms**; at most **6 analytics queries** for all cards. Capture time was **92–131 ms** at this scale. These are Windows disposable-instance measurements, not Staging/production latency claims. The resulting 4,700 physical units and AED 580,246.4900 valuation do not double-count the 4,700 allocated units. The 82 active reserved units remained intact.

## CI boundaries

A dedicated non-deploying MySQL 8.4 / SQLite matrix runs the new and existing history regressions. Old Staging UI-only guards now delegate only their migration portion to an explicit complete-three-file analytics boundary. It permits no migration delta or exactly the three newly added reviewed files, rejects any old migration edit/deletion/rename or incomplete batch, verifies their analytics-only table groups, and retains all dependency/protected-service and real regression checks. The B7.1 legacy single-file allowance is preserved separately. No branch protection or deployment guard is changed. Positive/negative disposable Git rehearsals accepted empty/exact-three deltas and rejected incomplete batches and existing migration edits. The three older product/photo/grid migration allowlists retain their accepted baseline migrations and now recognize only the exact H2 batch after the shared whole-tree check.

## Separate approvals and release procedure

No remote migration, capture, scheduler enablement or deployment is authorized by this implementation PR. Do not merge or run these commands until Owner approval for the exact release candidate and three remote migrations.

After approval, use a clean isolated checkout of the exact merged Staging commit. Reverify live identity, current live baseline, the complete live-to-candidate diff, required CI and free space. Use the existing guarded `scripts/deployment/Deploy-TpzRelease.ps1` with `-Environment staging`, exact `-Commit` and `-ExpectedBaseline`, `-DataChange`, and the **three exact ExpectedMigrations names above**. Keep all built-in operator confirmation, target/database, maintenance, checksum-verified backup, health/login and migration-count gates. No dependencies change. Do not substitute UAT. Trigger DDL requires the existing approved migration principal's TRIGGER/DDL privileges; do not grant runtime/human permissions as a workaround.

Initial code deployment must retain `INVENTORY_ANALYTICS_READ_ENABLED=false` and `INVENTORY_ANALYTICS_SCHEDULED_ENABLED=false`. After separately approved DDL and a reviewed manual pilot:

```text
php artisan inventory:analytics-capture --actor=<existing-authorized-owner-id> --expected-environment=staging --expected-database=tpz_erp_staging --confirm=CAPTURE-OBSERVATION
```

Verify the complete publication, timestamps, independently valid coverage, units/82 reservations against a read-only source comparison, and scoped/financial behavior before approving read enablement. Do not copy demo data or apply snapshots on Main. Hourly activation is a later explicit change to `INVENTORY_ANALYTICS_SCHEDULED_ENABLED`; this PR does not enable it. No retention cleanup command/job exists.

Rollback disables read/capture feature use and reverts application code through the documented guarded release process, retaining all populated analytics tables. `down()` refuses populated tables; never delete observations to make rollback pass. Restore a backup only under a separately reviewed recovery decision, not as a routine code rollback. Existing stock and accounting projections remain untouched.

## Remaining verification

Remote MySQL principal capabilities, remote migration rehearsal/backup/disk checks, a real Staging capture, browser graph acceptance and scheduled operation are pending Owner-approved execution. No observed snapshot can supply missing July–December history before its actual capture time. The current small storage/latency sample does not certify large-scale retention or a future B9 crosswalk.

## Hosted execution checkpoint

At head `2fca471bad9d3fb6855ab119ef8588b71f16676b`, the dedicated H2 MySQL and SQLite jobs passed. Seven other Staging jobs failed during trigger DDL with MySQL error 1419 (schema-limited migration user with binary logging enabled); three older migration allowlists rejected the new names before DDL. The allowlists are corrected with the same exact-three boundary, without altering protected paths or skipping regressions.

At `bca97333dd872b9af5e288b454245961822a78e8`, six checks passed, ten failed with error 1419, and one conditional check skipped. The Owner subsequently approved a narrow CI-only correction for exactly these ten workflows:

- `enterprise-auth-staging-qa.yml`
- `responsibility-b1-223-qa.yml`
- `b77-workspaces-qa.yml`
- `multisource-stock-request-rejection-qa.yml`
- `dashboard-b74-qa.yml`
- `b71-marketplace-removal-lifecycle-qa.yml`
- `stock-request-cards-staging-qa.yml`
- `stock-location-live-filter-qa.yml`
- `product-picture-qa.yml`
- `stock-product-level-qa.yml`

Each migration command retains its original flags and runs in its own step using that workflow service's existing disposable DDL administrator. Original job-level application credentials, service settings, guards, tests and non-migration commands remain unchanged. No grants, persistent credentials, MySQL settings or branch protections change. Administrator credentials are step-local, never written to the environment file, GitHub environment file or configuration cache.

Immediately after migration, a read-only assertion runs under the original restricted job environment. It verifies environment/configuration username, actual MySQL `CURRENT_USER()`, exact disposable database allowlist, and disabled analytics read/hourly flags. The following build and application regression steps continue with the original restricted account. Static before/after comparison verifies all ten service/job environments, original non-migration commands, migration flags and existing environment writes are unchanged. The final hosted results are recorded in PR #292 after execution; no remote migration, capture, scheduler activation, merge or deployment is authorized.


### Restricted test bootstrap follow-up

The first corrected candidate `b3f8f43f3e08add3aa9771cf6e748d3cf5448ee4` passed migration and restricted-principal assertions, but the enterprise-auth test process then attempted a redundant `RefreshDatabase` schema rebuild, again receiving error 1419. The three `tpz_qa` jobs (enterprise-auth, multi-holder rejection and stock-request cards) now pass a CI-only bootstrap to their unchanged test selections. Following the existing workspace bootstrap pattern, it verifies the restricted connection, MySQL 8.4, exact disposable schema and **all migration files recorded as applied**, then marks the schema initialized. Per-test `RefreshDatabase` transactions and rollbacks remain active; no test/assertion is removed, and test processes receive no administrator credentials. Hosted CI checks this complete setup on the final candidate.
