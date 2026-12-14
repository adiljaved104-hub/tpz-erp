# Permanent ERP CI and release-boundary audit checks

PR #300 is integrated into Staging at
`c50e0151aece793e0b6ef09c7a26c9357561dc06`. This document records its permanent
CI contract and historical review evidence. It does not authorize an application
release, server change or deployment automation. PR #299 commissioning is covered
by the [activation plan](../deployment/staging-activation-plan.md). The Owner-approved #299 branch reconciliation targets current protected Staging
`e0a6f712c1229094435cbcbdb4c75c43c90aa3a7` (#309), preserving accepted #305
operational coverage/schema and #306 source unchanged. Branch integration is not
a deployment or commissioning authorization.

## Why the old checks recur

PR #294 proposed QC/TRN and custody changes; #296 reconciled them with the
Staging performance work and was approved/deployed at `9184fc98439d2dea79cf6f41512b6d512849bf62`.
PR #298 promoted the accepted operational code to Main at
`d9bdb88f301b91a2076d565efd62f642f2cb8d0b`. Their discussions record the separate
Owner acknowledgements of historical boundary failures. These acknowledgements
were release-specific, not permanent waivers.

PR #297 at `060f0ceb79009831e7996a5f85731a00c90c91d2` has no migration delta
against current Staging. B9.4A still compares to `110b8bc1`, and Product Picture,
Stock Final Polish and Stock Product-Level compare to November feature bases.
They reject already accepted TRN/writer changes before PHP tests run. Repeatedly
adding filenames to these old allowlists cannot provide a sustainable gate.

## Gate contract

| Required check name | Purpose |
| --- | --- |
| `Release validation` (workflow ERP CI) | Exact target-to-merged-candidate delta, immutable existing migrations, explicit hashed migration/protected-file declaration and negative policy tests |
| `Regression gate` (workflow ERP CI) | Fail closed unless release validation and **every** called regression workflow succeeds; skipped/cancelled/failed dependencies are rejected |
| `pint-gate` (workflow TPZ Pint formatting gate) | Existing locked formatter gate on the submitted commit, including its correction/retry safeguards |

The orchestrator has no PR path filters and covers PRs targeting **both** Staging
and Main. It checks out GitHub's merged PR candidate, so target changes are tested
with the PR. PR and manual base SHAs enter shell through environment variables.
Manual checks use distinct job names and cannot satisfy the required PR contexts
by supplying an arbitrary manual base. Validation requires exact full SHAs and target ancestry; it never silently falls
back to an old feature base. Manual validation requires an explicit target SHA.
There is one PR event execution, no duplicate protected-branch push execution,
and new commits cancel obsolete runs for that PR.

Release validation and regressions run independently. A validation failure still
blocks the final gate, while actual regression results remain available. Existing
PHPUnit invocations in the reusable suites fail on an empty test selection.
Existing meaningful functional/security assertions are retained. Two stale UI test harness expectations were aligned with the current compact selector and the deliberate renewed-item Complete Sale hiding rule; stock neutrality, QC quantity, no-order creation and unreceived-stock denial remain asserted.

## Current release validation and protected paths

`scripts/ci/validate_release.py` rejects edits, deletion, renames, type/mode
changes to existing migrations, even with a declaration. New migrations must be
regular timestamped PHP additions after the target migration history. Each needs
an exact SHA-256 plus upgrade, compatibility and recovery evidence references in
`.github/release-validation.json`. The disposable suites migrate MySQL 8.4 and
SQLite; the existing nullable TRN upgrade/old-code/targeted rollback/reapply
rehearsals remain in the operational workflow. New migration-specific data
preservation/upgrade evidence must accompany future schema releases; a plan in
the declaration is review material, not proof that a rehearsal passed.

Protected changes (CI, tests, deployment/quality hooks, accounting, authorization,
responsibility, inventory/order/invoice writers, policies, middleware, HTTP
controllers/providers, configuration, routes, invoice templates and dependency files) need
an exact current declaration: kind, Git status and SHA-256, plus release reason,
validation and recovery explanation. Missing, stale, additional or changed hashes
fail. Protected deletions require an explicit `D`/null declaration. Environment
credential files and protected symlinks are rejected. Existing `.env.example` and
`.env.production.example` are templates, not production credentials.

Once this policy exists in the target, CI executes **the target's validator** as
well as the candidate's validator, so changing the candidate validator cannot
relax the current target policy. The initial introduction necessarily requires
review of this new policy and the declaration. A release declaration is not
Owner approval. Protected source changes still require normal code/security
review and explicit deployment approval. CI cannot establish human approval by
reading a JSON field. No runtime authorization or integrity check is replaced.

The current declaration covers only this CI patch. Do not hand-edit hashes to
make an unexpected change green. Review the complete current delta and its
reason, regenerate exact entries, and re-review the changed commit. Do not carry
old entries forward into an unrelated release.

## Regression ownership and deduplication

Historical workflows keep their original feature pushes/manual reproduction.
Canonical workflows are also callable by ERP CI. Original frozen-boundary shell
predicates are stored under `scripts/ci/historical/` and run only when a manual
canonical workflow explicitly requests `historical_boundary=true`. These are
feature-release audit checks, not permanent ERP regression prerequisites.

| Historical coverage | Permanent owner | Preserved coverage / consolidation |
| --- | --- | --- |
| Product Picture, Stock Product-Level, Stock Final Polish, Main image integration, Main ZIP/photo import | `inventory` / product-picture | Union of images/import/list photos, full Workspace209, order identity/workflow, employee ownership, responsibilities, upgrades, stock transfers and real MySQL reference/concurrency tests. Frontend picture tests retained. Added financial privacy and last-Owner checks. Three Staging copies become one. |
| B7.4, B7.7, combined workspace runtime | `workspaces` / b77 | Full dashboard, histories, adapters, NativeWorkspaces and OrderFilament; B7.4 SQLite added to existing SQLite group. Product selectors/display are owned by product-display. H3 dialog/reference tests explicitly Staging-only because Main does not contain H3. No file-existence-based silent skipping. |
| B9.4A budgets, #296 adjustment scope, shipment and TRN | `operational` / pr294-pr295 | MySQL and SQLite bounded queries/adjustments; full renewed shipment QC; invoice metadata/authorization; existing selected Web Sales V2 lifecycle and TRN compatibility rehearsals. Full WebSalesWorkflow moved to responsibility; employee ownership moved to inventory. Old before/after baseline benchmark remains an explicit B9.4A manual replay, not a recurring regression run. |
| B7.1 removal lifecycle | `marketplace-removal` | Full MySQL lifecycle plus SQLite migration/lifecycle compatibility |
| Responsibility B1 | `responsibility` | Full operational access, order permissions, product visibility, WebSalesWorkflow and dashboard permissions; full Workspace209 owner already covers the old filtered case |
| Web Sales cancellation | `cancellation` | Cancellation/release, sourcing/provenance, non-Owner form submissions and production reference enforcement |
| Product Display hotfix and B7.4 selectors | `product-display` | Full title/specification/category/display/search/selector suites |
| Accounting B2 and duplicate B7.7 accounting foundation | `accounting` | Foundation, AP, import preview, payables UI, navigation and access matrix retained |
| Login and OTP UI (Staging/Main) | `authentication` | Existing login/OTP security and UI suite |
| AI assistant | `ai-authorization` | Existing AI authorization and reporting/return/stock-request regressions retained |
| Multi-holder and Main inventory visibility | `multi-holder` | Full approval tests plus warehouse visibility (includes the old employee-holder filter) |
| Stock cards and Main request cards | `stock-requests` | Existing card/foundation regressions retained |

NativeWorkspaces full-file execution covers the old filtered navigation/image
submission tests. The responsibility workflow's old filtered Workspace209
command is removed because inventory runs the complete file. Main-only historical
release/ZIP/login/card workflows are included as manual replays, so importing
this infrastructure does not add another automatic copy. Existing specialized
path-triggered workflows (e.g. Phase2C, Phase3 and Phase7D) are left intact; some
intentional overlap remains for their distinct integration/bootstrap checks.
Do not claim all repository tests are run: the permanent gate is the preserved
focused regression contract above, supplemented by those existing workflows.

## Single-owner review and integration sequence

The Owner confirmed that `adiljaved104-hub` is the sole administrator/contributor
with zero collaborators. The unavailable non-author approval prerequisite is
explicitly replaced by [single-owner-governance.md](single-owner-governance.md).
AI-assisted review is advisory, never an independent human approval.

Staging ruleset `29266699` is recorded as Active for exactly `refs/heads/staging`, with
no bypass actors; mandatory PRs, all three app-bound required checks, current-base
validation, conversation resolution, force-push and deletion protection remain.
Human approval count is zero; Code Owner/last-pusher-independent approval are off.
CODEOWNERS names the real Owner for routing only. Sensitive infrastructure,
security, database, accounting and Main release changes still require explicit
Owner authorization of their exact candidate/scope. Do not invent approvals.

PR #300's authorized normal integration and resulting SHA are recorded above.
Future infrastructure changes require their own exact delta/declaration and
normal current-candidate checks. Re-read effective rules at commissioning rather
than treating a recorded ruleset ID as proof of current enforcement. Main receives
only separately approved infrastructure files and validation; Staging/H3 history
must not be imported as an application promotion.

The reconciled #299 proposal explicitly replaces its unusable non-author
classifier with the single-owner exact-head authorization/revocation policy.
Its low-risk exclusions, exact integrated-commit validation/build, restricted
credentials and all server safeguards remain. No credential, server, visibility
or Main deployment activation is included in this governance change.

## Hosted discovery and UI harness maintenance

The first merged-candidate run `48707161000` reached actual PHP suites instead
of historical boundaries. Inventory (including concurrency), responsibility,
product display, marketplace lifecycle, stock cards, authentication, AI security,
operational QC/TRN/adjustments and both migration rehearsals executed. It exposed:

- The newly expanded full OrderFilament suite still expected the old verbose
  option label. It now verifies the current Available/Reserved label, Awaiting QC
  and unavailable marker. The selected form still must display **QC Pending: 5**;
  all inventory, movement, reservation and QC demand assertions remain.
- The old unreceived-stock form test tried to invoke Complete Sale on a renewed
  item, where current accepted code deliberately hides it. The test now first
  asserts renewed Complete Sale is absent with zero order/stock effects, then
  uses a new-condition item to reach and assert the actual unreceived-stock
  rejection. This preserves both security boundaries; no application code changes.
- An accidentally expanded fixed-file Pint list included an untouched historical
  test. Its original list was restored; the unchanged submitted-delta Pint gate
  covers all PHP changed by this PR, including the two harness repairs.

These are test harness corrections accompanying the CI migration. No failing
functional test was excluded, marked advisory or made non-blocking.

## Coordination with disabled Staging delivery PR #299

PR #299 owns
`.github/workflows/staging-delivery.yml`, the low-risk deployment classifier,
risk-authorization policy, restricted receiver and server locking. The original non-author prerequisite is superseded by the explicit single-owner policy. PR #300 does not
change that authorization implementation, credentials or activation variable. A hashed
release declaration here must **never** make a schema/accounting/security change
eligible for automatic low-risk delivery there.

The reconciled #299 branch incorporates integrated #300 without changing ERP CI,
its called suites, the target validator, CODEOWNERS or Pint. Its redundant
pre-merge application pass has been removed; the table above owns that coverage.
Preserve #299's exact integrated
Staging commit validation, verified asset build/provenance, fresh exact-head Owner authorization,
excluded-path policy and deployment guard tests. A successful older PR check is
not a substitute for its exact integrated commit validation. Reuse an asset or
suite result only when its commit/tree, target baseline, environment and test
contract match; otherwise run the necessary integrated check once. Avoid adding
another full regression pass merely to duplicate a job name. PR #299 integration
and server commissioning still require their own Owner decisions; #300's
integration is already recorded above.

## Historical checkpoint before PR #300 integration

Staging advanced during review to `e46f1b7e6c3725b53fdae4dd65f3739eb78f1281`
via approved H3.1 PR #302. This CI branch incorporates that target through a
normal merge, preserving its application, assets, deployment preparation and
strengthened H3 runtime tests byte-for-byte. The three TRN guard pins from #302
are retained in the manual historical inventory audits; permanent migration
validation uses the current target and forbids editing its existing TRN migration.
The PR's own delta remains CI infrastructure, documentation and the two described
UI test harness repairs. No H3 implementation or release is performed here.
