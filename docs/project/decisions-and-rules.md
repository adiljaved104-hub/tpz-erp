# Approved business rules and Owner decisions

## Canonical business references

Do not create another parallel specification. Read the approved source for the work:

| Rules | Existing authority |
| --- | --- |
| AED, one physical warehouse, SKU/title identity, inventory/costing/privacy invariants | [PROJECT_CONTEXT.md](../../PROJECT_CONTEXT.md#approved-business-context) |
| Services/Actions, immutable postings, shared entry-point authorization | [SYSTEM_ARCHITECTURE.md](../../SYSTEM_ARCHITECTURE.md) |
| Migrations, precision, constraints, concurrency and retention | [DATABASE_STANDARDS.md](../../DATABASE_STANDARDS.md) |
| Original phase-limited module specifications and decisions | [MODULE_SPECIFICATIONS.md](../../MODULE_SPECIFICATIONS.md) — historical planning baseline, not current delivery status |
| Responsibility versus custody and source execution | [Responsibility B2](../issue-223-responsibility-b2.md) and [stock-request design](../deployment/stock-request-marketplace-orders.md) |
| Marketplace automatic invoices and payment/duplicate controls | [B6 invoice reference](../B6-MARKETPLACE-INVOICES.md) and [operational reconciliation](../deployment/main-operational-hotfix-reconciliation-20261211.md) |
| Existing release and formatting governance | [required gates](../ci/required-gates.md), [single-owner governance](../ci/single-owner-governance.md), [Pint workflow](../TPZ-PINT-WORKFLOW.md) |

Preserve these cross-module constraints: no negative stock; stock changes go through
approved transactional services; allocations and physical balances are distinct;
responsibility visibility does not transfer custody; financial data stays Owner-scoped;
issued/posted history is immutable; matching permissions remain necessary. New module
approvals do not silently authorize migrations, grants, integrations or deployment.

## Decision ledger

| ID / recorded date | Owner decision and bounded scope | Evidence / consequence |
| --- | --- | --- |
| GOV-CONTINUITY-20261214 | Approve a central repository knowledge base, permanent checkpoint governance on Main/Staging, practical GitHub collection and future B9.6 integration | Owner instruction in this continuity session; captured by the protected documentation PRs. No VPS or deployment activation authority |
| GOV-EFFICIENCY-20261212 | Reuse valid successful evidence; focused changes and mandatory gates remain required | Existing AGENTS policy and PR312/313; avoid duplicate suites/builds/assessments |
| GOV-RELEASE-PROTECTION | PRs, required CI, conversation resolution, no force-push/deletion bypass; single actual Owner, no fabricated independent review | [Governance record](../ci/single-owner-governance.md); exact current rules must be checked before integration |
| REL-MAIN320 | Owner approved exact Main PR320 release and later Sales Workspace browser acceptance | [PR320](https://github.com/adiljaved104-hub/tpz-erp/pull/320); [release ledger](releases-and-issues.md). Earlier window is not reusable |
| SCOPE-DAMAGE322 | Accept isolated Damaged Inventory correction for protected Staging preparation; preserve evidence; exclude broader Handover Wizard from DevOps | [PR322](https://github.com/adiljaved104-hub/tpz-erp/pull/322), Inventory session owns broader work; no actual employee/custody transfer authorized |
| AUTO-PR299 | Prioritize Windows-independent Staging and approval-gated Main deployment using existing safeguards | [PR299](https://github.com/adiljaved104-hub/tpz-erp/pull/299); remain disabled until code, isolation, installation and pilot/recovery/activation gates are accepted |

A ledger row is a record of a decision, not an executable grant. Add the actual PR,
commit, action, environment, limits, window and evidence when available. Record missing
details as unknown. Supersede decisions with a new linked row; do not erase the earlier
scope or convert a historical exception into a permanent waiver.
