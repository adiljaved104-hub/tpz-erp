# Consolidated B9.1–B9.3 — evidence-led implementation

Owner authorized the consolidated workstream on 22 December 2026. Main integration/deployment remain separately gated. This record accompanies executable read-path changes; it is not a documentation-only PR or a repeated audit.

## Accepted Staging normalization

PR362 deployed `cf0bf272d729c00d0766ba057c087e006a188833`, and Owner explicitly accepted Staging browser testing. Canonical receipt `/var/lib/tpz-staging-r01-pr362/deploy-83ad1210346a4039b38e74e96c172ab4/receipt-ac99fcfaeba64052a51c0def5f735394.json`, SHA-256 `6ec80d6c4aa6506b47b7066a2542cfd51728edeeff1296b5f1ce0331d0ec1720`. It reports paired backup verified, one additive migration, scheduler/workers restored, maintenance inactive, Main unchanged and clean source. This records Owner evidence, not new agent browser testing.

The eventual consolidated Main PR must include those customer revisions and this accepted read-path batch, preserving corrected-customer PDF/display, forward-only `issued`/observed `legacy_baseline` history and original financial/stock/accounting facts. Other immutable domains are preservation requirements, not grounds for speculative relationalization. No Main merge or deployment is authorized by this workstream.

## B9.1 reconciliation without a new audit

Source: accepted B9.1 report/evidence at `1b377a59e3757f66ab737b866a18350e1a3c0406`; prior R10 closure and disposition remain retained. Its physical-schema/bounded samples remain historical observations, not current database-wide certification.

| Finding | Current disposition / justified action |
|---|---|
| R01 temporal facts | Customer history slice implemented and Owner-accepted on Staging in PR362. Preserve all other issued snapshots, costs, stock provenance and accounting facts. No retrospective reconstruction. |
| R02 inventory domains | Preserve authoritative physical/transit/custody/reservation boundaries and current scoped writers. No cutover or stock-calculation change is justified by this batch. |
| R03 catalog compatibility | Preserve canonical relations and legacy text fallback; no title/ID rewrite or fallback-column removal. Existing title/snapshot regressions are reused and exercised. |
| R04 unconstrained identifiers | Polymorphic, opaque/external and logical keys do not imply missing ordinary FKs. No guessed constraint/cascade or unproved orphan correction. Individual lifecycle decisions are needed only for a proposed future constraint. |
| R05 index overlap | Overlap was not proof of redundancy. Measured selector SQL stays at six queries; no index addition/removal is justified. Preserve FK support and unique keys. |
| R06 JSON domains | Preserve submitted sourcing intent, layouts and historical payloads. No independent identity/lifecycle defect is demonstrated that requires another parallel child domain. |
| R07 precision | Preserve purpose-specific DECIMAL scales, AED/PKR separation, rounding and posted costs. No type/rounding unification is justified or implemented. |
| R08 keys/integrity | Preserve current references, uniqueness and idempotency. Historical bounded clean samples are not exhaustive certification; no forced deduplication or speculative new invariant. |
| R09 measured reads | This batch supplies real synthetic query/processing counts. SQL is already bounded; remove only reproduced unnecessary selector processing. History cap remains 10,000; no graph/history bypass. |
| R10 duplicate recipe validation | Previously closed by PR359/360 and Owner Main acceptance. Preserve first-valid recipe ordering, fresh per-search validation and permission/scopes. This batch does not reopen or claim an unresolved SQL N+1. |
| R11 retention/usage | No table/column was demonstrated redundant. No removal, retention-policy change or destructive action. |
| R12 governed slices | Owner consolidated authorization supersedes the earlier blanket B9.2/B9.3 deferral. Retain protected integration, exact release declaration, scoped tests, fresh runtime/recovery and separate Main authorization. |

No further **demonstrated application/schema defect** is claimed solely to close a finding number. Evidence/semantic obligations remain explicit; they are not silently marked database-wide passes. Any later historical rewrite, destructive operation or business-rule change still requires the exact Owner decision. None is needed for the current read-only processing correction. There is no new DDL/backfill/data repair in this batch.

## Measured selector correction (B9.3)

The existing matcher formats every candidate's advisory operational label before ranking/filtering/limiting, and parses a base configuration even when the configuration collection is empty. These are reproduced redundant application operations, not a database N+1. Format only selected authorized results; skip empty configuration parsing. Keep ranking/reasons, SKU precedence, limits, exact labels, financial exclusions, role/responsibility scopes, stock and request-fresh recipe validation unchanged. DTOs remain readonly; copying an operational label preserves all other fields.

| Synthetic catalog / returned | Before label / interpreter calls | After label / interpreter calls | SQL before / after |
|---|---:|---:|---:|
| 25 / 10 | 25 / 51 | 10 / 26 | 6 / 6 |
| 150 / 10 | 150 / 301 | 10 / 151 | 6 / 6 |

Both full result/compact-label fingerprints match unchanged Staging exactly. Limit=1 and oversized-limit clamping are also covered, as are read-only stock/reservation checks. Final focused SQLite run: **17 tests / 198 assertions PASS**, including existing matching permission/revocation/configuration tests and invoice title/snapshot tests. Locked Pint passed. Single local timing observations (including warm/cold variation) are retained in [raw evidence](evidence/product-selector-processing.json); no production-latency claim is made. Mandatory final-head MySQL CI/Pint and exact declaration remain required.

## Coordination and release

Reuse the existing isolated R01 worktree and matching locked dependencies; primary checkout/user edits/stashes/private release evidence and shared dependency targets remain untouched. Owner-requested coordination notice sent to the active ERP development session: this batch avoids Inventory Workspace/UI, order forms, stock writers, live business records and its warehouse correction branch. Reconcile only shared QA/release metadata against the latest Staging baseline; retain all other coverage. Cleanup remains paused.

Zero new migrations, dependencies, asset changes, permissions or background-feature activation. Staging may receive this compatible read-only implementation through normal protection and existing guarded release policy after exact checks, baseline and recovery readiness verification; do not run fixtures on the VPS. Preserve existing PR362 revision history. Failure stops with receipts, no automatic retry or SQL restore. Main promotion includes only accepted B9 changes against its latest protected baseline, excluding unrelated Staging changes; Main merge/deployment need final Owner authorization.
