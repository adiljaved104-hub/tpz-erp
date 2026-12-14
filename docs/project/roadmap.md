# Master roadmap and development progress

This is the current workstream index. Detailed planning stays in the linked existing
specifications; an implementation matrix is not a deployment or acceptance ledger.

| Workstream | Evidence/state recorded at initialization | Next actionable step / authority boundary |
| --- | --- | --- |
| Core ERP foundations, products, purchasing, inventory ledger/allocation, stock requests | Established implementation references in [project context](../../PROJECT_CONTEXT.md), [module specifications](../../MODULE_SPECIFICATIONS.md) and [B7 matrix](../b7/module-completion-matrix.md) | Preserve accepted workflows; consult module-specific issues rather than reopening completed foundations |
| Sales Workspace H3.1 and drawer/sidebar correction | Main PR320 and Staging PR321 deployed and Owner-accepted in recorded evidence | Keep accepted source/theme and operational safeguards; new UI requests need their own scope |
| Invoice/TRN/SKU and historical duplicate protections | Main PR316 accepted; retained in PR320 | Preserve immutable snapshots, authorization and duplicate protection; see [release ledger](releases-and-issues.md) |
| Marketplace stock requests | PR323 merged Staging; PR324 merged Main | Record later runtime/Owner results separately; [existing design](../deployment/stock-request-marketplace-orders.md) |
| Responsibility and after-sales scope | PR322/325/327 merged through Staging integration `816af917167674f54b59c2d7fab4e9be8a115c1e` | Verify final integrated evidence and runtime delivery; broader Handover Wizard remains with Inventory |
| B8 native mobile parity | [Existing sync plan](../MOBILE_PLATFORM_SYNC.md) and [report](../MOBILE_PLATFORM_SYNC_REPORT.md) | Confirm the separate mobile repository baseline and Owner priorities before implementation |
| B9.3 read performance | Open proposals PR295/297/301; [existing measurements](https://github.com/adiljaved104-hub/tpz-erp/blob/816af917167674f54b59c2d7fab4e9be8a115c1e/docs/b9/B94A_PERFORMANCE_AND_RELEASE.md) | Reconcile overlapping scopes and reuse valid measurements; do not claim production speedups from CI timings |
| B9.4 security/isolation | Existing accepted assessment/remediation work; PR308 and automation isolation prerequisites remain separate | Obtain only missing current operational evidence; coordinate host changes outside release windows |
| B9.5 deployment automation | PR299 published disabled proposal; Main authorization workflow is preparation only | Complete/recover the bounded runtime coordinator, shared-lock handoff, isolated credentials/environment, supervised Staging pilot/recovery; then approval-gated Main delivery |
| B9.6 Owner-only Development & Release Center | Future approved roadmap integration, not implemented by this documentation | Consume sanitized knowledge/CI/deployment schemas and session records; preserve exact state/commit provenance and enforce Owner-only server-side authorization |
| Header weather | PR328 merged; PR329 provider switch open | Follow [existing acceptance runbook](https://github.com/adiljaved104-hub/tpz-erp/blob/816af917167674f54b59c2d7fab4e9be8a115c1e/docs/deployment/weather-header-acceptance.md); no provider/key/feature activation implied |
| Accounting / QuickBooks parity | [Accounting B2 design](../accounting/accounting-b2-design.md) and [parity matrix](../accounting/quickbooks-enterprise-2024-functional-parity-matrix-20261116.md) | Preserve separate accounting/financial approvals and accepted posting boundaries |
| Project continuity | Owner approved centralized version-controlled records and permanent AGENTS checkpoint governance | Integrate the protected documentation PRs after operational exclusions; use bounded read-only metadata collection |

## B9.6 integration contract

The future Center should read versioned `github-status.json`, curated decision/release
records, session checkpoints and sanitized deployment artifacts. Store exact SHAs and
source timestamps; show implemented, validated, merged, deployed and Owner-accepted as
separate fields. Unknown/stale evidence must remain visible. Documentation text, a JSON
boolean and a green dashboard are not authorization tokens.

Keep Owner-only private approvals, credentials and sensitive operational details out of
this public repository. B9.6 requires a separate design, permissions review, retention
policy and implementation PR. This work adds no application route, schema or UI.
