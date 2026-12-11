# Permanent Main CI gates

This is a separate infrastructure-only port of the accepted PR #300 architecture.
It starts at Main `d9bdb88f301b91a2076d565efd62f642f2cb8d0b`, not a Staging
merge. Staging #300 is integrated at `c50e0151aece793e0b6ef09c7a26c9357561dc06`.
No Main application, assets, database/migrations, configuration, routes,
dependencies, environment files or deployment helpers change. H2/H3 and B9
application-development changes are excluded. Existing Main performance tests
remain Main tests; no Staging feature tests are imported.

## Required checks

| Context | Contract |
| --- | --- |
| `Release validation` | Exact current target-to-merged-PR delta, immutable existing migrations, exact hashed protected/migration declarations and negative policy tests |
| `Regression gate` | All twelve required regression owners and release validation must succeed; failure, cancellation, skipping and unknown results fail closed |
| `pint-gate` | Existing unchanged locked Pint gate validates the submitted PHP delta |

All three are bound to GitHub Actions app `15368`. There are no PR path filters
on ERP CI and no duplicate protected-branch push run. The merged PR candidate
contains the exact target baseline; full commit SHAs and ancestry are mandatory.
Manual jobs have different names and cannot satisfy required PR contexts with
an arbitrary manual base. Ready-for-review/synchronize events run normal CI;
there is no manual rerun of unchanged successful suites.

## Integrity and security

The validator is the accepted Staging policy, unchanged. It rejects edits,
deletions, renames and mode/type changes to applied migrations, and backdated or
irregular migration additions. New migrations need exact hashes and concrete
upgrade/compatibility/recovery evidence. Protected infrastructure, tests,
authorization, accounting, inventory/order/invoice writers, routes, configuration,
HTTP entry points and dependencies require an exact current declaration.
Missing, extra, stale or altered hashes fail. Credential files and protected
symlinks are rejected. Templates remain templates. A declaration is review
material, never an approval token or automatic-delivery eligibility grant.

Once installed, both the target validator and candidate validator execute.
A candidate cannot relax the target validator merely by editing it. The initial
installation still needs focused review. Existing MySQL/SQLite migrations,
TRN upgrade/old-code/rollback/reapply and the Main historical invoice-data
preservation rehearsal execute in disposable CI schemas only. No server or
live database is accessed. New migration-specific evidence is required for
future database changes; a written plan alone is not proof of execution.

## Regression ownership

| Owner | Retained Main coverage |
| --- | --- |
| inventory / product-picture | Images, import/list photos, full Workspace209, reference concurrency, ownership, responsibilities, order identity/workflow, upgrades, stock transfers, financial privacy, last Owner and frontend picture tests |
| workspaces / b77 | Full Main NativeWorkspaces, adapters, OrderFilament, dashboard/history/KPI MySQL and SQLite suites; no H3 dialog/reference files |
| marketplace-removal / b71 | Full lifecycle and SQLite compatibility |
| responsibility / b1 | B1, Main B2 operational access/execution authorization, order and product visibility, Web Sales permissions/workflows, stock execution/transfer authorization and renewed QC demand guards |
| cancellation | Release/cancellation, supplier provenance/sourcing, non-Owner forms and production reference enforcement |
| product-display | Title/specifications/category/display/search/selectors |
| operational / main-operational-regression | Existing Main renewed shipment/QC, marketplace TRN/authorization, selected Web Sales V2 lifecycle, adjustment/privacy/query budgets on MySQL/SQLite, TRN and Main invoice-data compatibility rehearsals |
| accounting | Foundation, AP, imports, payables UI, navigation and access matrix |
| authentication | Login/OTP UI and security |
| ai-authorization | All existing Main AI settings/authorization/streaming/budget tests, reporting/returns/stock requests, MySQL structure/rollback and blocking npm audit at high severity |
| multi-holder | Complete approval and warehouse-visibility suites |
| stock-requests | Card/foundation regressions |

Duplicate automatic Main inventory, frontend audit, login, request-card and
historical B2 copies become explicit manual replays only after the same meaningful
assertions are owned by required jobs. Other specialized path-triggered workflows
remain intact with their distinct bootstrap/integration coverage. The focused
gate does not claim to run every test in the repository. Historical feature
boundary predicates remain available under `scripts/ci/historical`, explicitly
opted in manually, and cannot stop permanent functional regressions.

Two accepted test-harness repairs are ported: the compact selector still checks
Available/Reserved, Awaiting QC, unavailable state and selected QC quantity 5;
renewed Complete Sale hiding is verified with zero effects, then an eligible New
item reaches the actual unreceived-stock denial. No meaningful assertion is
removed, made advisory or skipped. No application code changes accompany them.
Main-specific AI permission, invoice parity and QC tests are preserved byte for
byte; no Staging replacement versions are copied.

## Single-owner protection and rollout

`adiljaved104-hub` is the sole administrator/contributor, with no collaborators.
Human approval count is zero, Code Owner approval/latest-push-independent approval
are off, and CODEOWNERS routes only to the actual Owner. AI code/security review
is advisory and never described as independent approval. The single-principal
limitation and sensitive-change authority are documented in
[single-owner-governance.md](single-owner-governance.md).

Staging ruleset `29266699` is Active, no bypass, and requires all three app-bound
checks/current-base PRs/resolved conversations/force-push/deletion protection.
After this exact Main candidate passes its checks, activate the same policy on
`refs/heads/main` using [main-ruleset-single-owner.json](main-ruleset-single-owner.json).
Retain the protections during normal PR integration; never merge by admin bypass.
Record actual Main integrated SHA/tree and scope evidence before any release.
CI integration is separate from deployment: every Main deployment requires explicit
Owner approval of the exact release, compatibility, acceptance and recovery plan.

Automatic deployment stays limited to eligible Staging changes in separate
PR #299. Its low-risk exclusions, exact integrated-commit validation/build,
fresh exact-head Owner decision/revocation, restricted environment credentials,
forced-command receiver, server lock and recovery/health safeguards remain.
No receipt may broaden eligibility or authorize Main automation. No delivery
workflow, credential, enablement variable, server or visibility change is included
in this Main CI port. PR #299 commissioning remains separately approved work.
