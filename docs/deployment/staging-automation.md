# Staging delivery implementation and activation runbook

Status: proposed, disabled pending Owner approval. This PR does not install a key, change an SSH/server setting, deploy application code, run VPS tests, or enable delivery. It contains no database changes. H2, H3, PRs #294/#295 and B9.3 are outside its scope.

The current commissioning sequence, approval packet, stop conditions and evidence
matrix are in [the final activation plan](staging-activation-plan.md). This runbook
describes the implementation and failure recovery; the plan does not authorize
any activation action.

## Reviewed architecture

GitHub `adiljaved104-hub/tpz-erp` is authoritative. Developers use separate `codex/`, `feature/` or `fix/` branches and worktrees; changes reach Staging through reviewed PRs. No workflow pushes to Staging or Main. CI runs on ephemeral Ubuntu runners with disposable MySQL 8.4, not on either VPS application.

The existing `Deploy-TpzRelease.ps1` is a Windows/manual transport to `Apply-TpzRelease.sh`. The latter already verifies hostname `srv1952424`, origin, branch, baseline, exact target, MySQL database, pending migrations, `.env` checksum, private root, cache ownership, group membership, clean worktree and fast-forward ancestry. It already retains per-release logs, verifies approved backups, handles maintenance recovery, and repairs application/cache permissions without per-release sudo. Those checks remain the deployment implementation.

| Environment | Existing application | Branch | Database | Automatic delivery |
| --- | --- | --- | --- | --- |
| Staging | `/var/www/tpz-erp-staging` | `staging` | `tpz_erp_staging` | Proposed, off |
| Main/UAT | `/var/www/tpz-erp-uat` | `main` | `tpz_erp_uat` | Never |

Both applications share the documented host. These identities come from repository scripts; this review has not logged into or audited live server configuration. The Owner-approved branch reconciliation now targets protected Staging `e0a6f712c1229094435cbcbdb4c75c43c90aa3a7` (#309), preserving accepted #300 governance, #305 operational/schema changes and #306 H3 source unchanged. This integrates code into the PR branch only; dependency-aware security rollout and any pending schema release remain separately approved procedures. The last operational coordination notice here reported live Staging at `e41cc78459281f3189542d6136d73143fd87e7c2`; that is historical evidence, not a live readback. GitHub and the VPS must be checked independently at commissioning. No baseline is hardcoded into the automatic pipeline.

## Delivery contract

PR #300's permanent `Release validation`, `Regression gate` and `pint-gate` own pre-merge validation. `staging-delivery.yml` adds only fast deployment guard tests and scope classification on PRs. After an eligible Staging push, it runs changed-file Pint/syntax, Blade compilation, focused navigation/permission/financial-privacy and affected dashboard regression, and one Vite build against that exact integrated commit. These two stages protect different commits. Build output is retained as a same-run immutable Actions artifact and verified again before upload. No dependency versions change; only locked dependencies are installed in disposable CI. No dependencies or test frameworks are installed on the VPS.

The Owner confirmed that `adiljaved104-hub` is the sole administrator/contributor,
with zero collaborators. The original non-author review rule is explicitly
replaced; it is not silently bypassed. No independent human approval is claimed.
See [single-owner governance](../ci/single-owner-governance.md).

Automatic delivery requires both `TPZ_STAGING_AUTODEPLOY=owner-approved-v1` and
`TPZ_STAGING_GOVERNANCE=single-owner-v1` after separately approved commissioning.
Neither variable is set here. Missing/legacy governance configuration fails closed.
The current protected Staging tip, a complete forward range of at most 100
commits and merged same-repository Staging PR coverage remain mandatory.

For each covered PR, the actual repository Owner must issue a genuine comment
whose first line is `[staging-owner-authorized] head=<exact 40-character PR head>`.
The latest corresponding `[staging-owner-revoked] head=<SHA>` blocks delivery.
Only a User matching the personal repository Owner with OWNER association may
issue it; bot identities and App-issued comments do not authorize delivery.
Missing, stale, quoted, ambiguous or invalid decisions fail closed. Old
`[staging-low-risk]` markers, GitHub self-approvals and AI reviews are not receipts.
The decision is rechecked inside the serialized delivery job before the step
receives SSH credentials. A queued release cannot rely on a decision revoked
before that recheck.

The Owner attests that the exact head changes only eligible presentation,
forms/layouts, navigation or read-only behavior with unchanged authority, has
appropriate functional/security evidence and no prohibited operational effect.
A path classifier cannot prove PHP/Blade/JavaScript semantics. Sensitive
infrastructure, security, database, accounting and Main releases need explicit
Owner authorization and the separately guarded release path. An Owner receipt
never broadens automatic eligibility. This model lacks independent two-person
control and cannot defend against a compromised sole administrator or a tool
acting with that identity; the limitation is explicit, not disguised as review.

The initial path allowance covers ordinary non-executable files under `resources/css`, `resources/js`, `resources/views` and `app/Filament`. New/modified migrations, services, policies, routes, dependencies, workflows, deployment scripts and tests are excluded, as are deletion, symlink and file-mode changes. Read-only service optimizations and unsupported modules use the existing explicit release path until a separately reviewed mapping/coverage extension is approved. The implementation PR itself is excluded. A green scope job with `eligible=false` means infrastructure checks passed; it does not establish application regression success or release eligibility.

GitHub concurrency serializes deployment jobs without cancellation. A nonblocking `flock` on the existing deployment evidence directory additionally serializes all updated manual/automatic helpers for each environment. The lock is acquired before checking the server baseline and remains held through cache generation and health checks. Never delete a lock file: that can create a different inode and bypass an active lock. Old copies of the manual helper do not acquire this new lock; coordinated adoption of the updated helper is an activation prerequisite.

The expected baseline is the push event's `before` SHA. The server must match it exactly. CI never discovers a different baseline and silently widens the release. If a release was excluded, failed, or superseded, stop and reconcile it through the approved manual path. A newer Staging tip causes an older queued run to stop safely. This conservative policy trades unattended catch-up for explicit baseline integrity.

## Credentials and installation: Owner approval required

The proposed CI key must be distinct from the existing workstation key. Store it only as `STAGING_SSH_KEY` in the protected GitHub `staging-automation` environment. Store the independently verified Ed25519 known-hosts entry as `STAGING_KNOWN_HOSTS` there. Do not bootstrap trust with live `ssh-keyscan`, disable host checking, reuse Main credentials, print key material, or grant sudo to CI. Workflow tokens have only contents read and, in the authorization/recheck jobs, pull-request and issue-comment read. Secret-bearing jobs run only after successful merged-Staging validation and risk classification. All third-party actions are pinned to inspected full commit SHAs.

After separate explicit approval, an administrator must install the reviewed `Receive-TpzStagingCI.sh` and `Apply-TpzRelease.sh` outside the webroot under `/usr/local/lib/tpz-staging-automation/`, owned by root and not writable by `tpzadmin`, including all parent directories. Install from the reviewed GitHub commit and record checksums/version. The receiver requires this exact helper location and refuses an account-writable helper. This installation is a server/security configuration change and is not performed by this PR.

Authorize the dedicated public key for the existing deploy account using an SSH forced command pointing at that administrator-owned receiver and the `restrict` option (no PTY, forwarding, agent forwarding, user rc or arbitrary shell). Review the actual OpenSSH configuration and `authorized_keys` ownership. Do not give the CI key unrestricted SSH/SCP/SFTP. Its only accepted command is `tpz-staging-deploy <target> <baseline> <unique-asset-name> <sha256>`; stdin contains a bounded, checksum-verified frontend archive. The receiver fixes the Staging path/database and invokes the existing guarded helper with zero migrations and `data_change=false`. Archive link/device entries and unsafe paths are rejected before extraction. Runtime writes are limited to existing deployment evidence/assets and the normal guarded Staging release operations. The account's existing application privileges remain a trust boundary; this PR does not claim OS isolation between applications on a shared host.

Configure environment branch restrictions for `staging` only after explicit
Owner approval. Preserve required PRs/checks, current-baseline validation,
conversation resolution, no force/direct pushes and no branch deletion. The
single-owner Staging ruleset requires zero human PR approvals and no independent
last-pusher/Code Owner approval; CODEOWNERS routes to the real Owner only.
Focused AI-assisted code/security review is evidence, not independent approval.
An additional Owner environment approval during commissioning, where supported
by the plan, must permit the sole Owner to review their own triggered deployment
and must be labelled as Owner authorization. Do not claim two-person control.
Do not silently remove a required commissioning control if a private repository
plan lacks it: stop and agree an explicit supported Owner-authorization design.
No environment, credential or server changes are performed here. No
`workflow_run` or privileged PR-trigger checkout is used.

Before removing the temporary commissioning approval gate, demonstrate on Staging under an explicit activation approval: forbidden-command rejection, wrong host key rejection, lock contention, baseline mismatch, clean worktree enforcement, wrong DB rejection, an exact-head Owner-authorized UI release, asset and HTTP health, a deliberate recoverable failure, and GitHub forward recovery. Confirm helper parity for manual deployments. Then set the enablement variable last. Disable immediately by removing/changing that variable; this stops future authorization, but an already running deployment must be allowed to complete or handled through the failure procedure. Revoke the dedicated key separately if compromised. No activation steps have been executed here.

## Success, history and acceptance

The helper retains a protected release directory under `/home/tpzadmin/.tpz-deployments`, with `release`, `result`, previous frontend build when replaced, autoload/cache/fetch/health logs and existing migration/backup evidence. Logs report previous/target SHAs, failure stage, exit code and maintenance recovery. GitHub environment deployment history and run summaries show validation, authorization, delivery and skipped/failed states; a skipped deployment is explicitly not a release. Raw server logs stay outside the webroot; do not attach backups, `.env` or employee data to CI artifacts.

Success requires exact HEAD, clean worktree, unchanged `.env`, permission checks, inactive maintenance, login HTTP 200, `/up` HTTP 200, read-only boot/database identity/`SELECT 1`, and HTTP 200 for every referenced built frontend asset. The runner repeats external login and `/up` probes. Browser acceptance is a separate Owner/user step after deployment; automation does not claim visual acceptance. Main remains a separately prepared, explicitly Owner-approved release.

## Failure recovery

1. Stop subsequent delivery and read the run summary/`STOPPED_STAGE`, release `result`, current HEAD, worktree status, maintenance state and retained logs. Do not blindly rerun, reset, install packages, edit application source on the VPS, or run PHPUnit there.
2. Lock busy (exit 75), wrong identity, dirty tree, stale target or baseline mismatch should stop before application mutation. Wait for the active operator and re-check identities; never delete the lock. Failed receiver uploads are cleaned up; installed archive evidence stays with the helper once consumed.
3. For a UI-only failure the existing helper attempts to leave maintenance mode; this is availability recovery, not a rollback or proof of health. Inspect actual code/cache/asset state before exposing or retrying. Schema/data releases preserve the existing stricter behavior and may require maintenance to remain active.
4. If Git fast-forward succeeded but asset/cache/HTTP verification failed, record that actual SHA as the next expected baseline. Diagnose using read-only checks and retained evidence; prepare a tested recovery commit through GitHub. CI's old `before` value must not be replaced ad hoc to force a rerun.
5. If a manually approved migration release failed, use its existing verified backup and migration-specific recovery plan with explicit Owner approval. Never automatically restore a database or run down migrations.

## Rollback through GitHub

Use a forward recovery PR that reverts the faulty application change while preserving current branch ancestry and schema compatibility. For an ordinary commit, use `git revert <bad-commit>` on an isolated branch; for a merge, review the correct mainline parent before `git revert -m 1 <merge>`. Submit and validate that PR normally, explicitly inspect the recovered behavior and unchanged authorization, and integrate it into Staging. Build assets from the recovery commit; the existing helper fast-forwards from actual live HEAD to it. A qualifying recovery PR still needs a current exact-head Owner authorization; anything outside that policy needs separate Owner approval.

Retain `previous-build` for diagnosis and emergency evidence. Do not restore only old assets against newer PHP, check out a detached old commit, force the branch backwards, run `reset --hard`, or restore a DB as a UI rollback. The preserved fast-forward guard is intentional. For a broken site where the live tree cannot pass preflight, keep maintenance/operator control and request an explicit recovery plan rather than bypassing guards. Test forward recovery during commissioning before unattended use.

## Sustainable CI strategy

The initial review found 67 workflows and overlapping historical Staging PR
triggers. PR #300 has now implemented the permanent ownership map in
[required-gates.md](../ci/required-gates.md): ERP CI calls twelve maintained
regression owners and its final required gate rejects any skipped, cancelled or
failed dependency. Historical frozen-boundary predicates remain available through
explicit manual audits; they are not permanent release prerequisites. Specialized
integration workflows retained by #300 still supply their distinct coverage.

PR #299 inherits the reviewed #300 CI implementation unchanged. The accepted #305
operational-suite extension is preserved unchanged in the current reconciliation. It neither restores
retired automatic triggers nor introduces another pre-merge database/build pass.
The fast delivery guards remain separate, and the eligible post-merge build/tests
remain mandatory because the integrated SHA differs from the submitted PR head.
No older PR artifact or manual check name can unlock delivery. Refer to #300's
coverage table before any future deduplication; do not introduce selective suite
skipping, another historical migration exception or a periodic schedule here.

Further cost improvements require measured overlap and preserved assertions,
with stable required contexts and no protection gap. Reuse a result only when
commit/tree, target baseline, environment and test contract match. Prefer cached
locked downloads and same-run assets; rerun only when inputs change or a diagnosed
failure requires it. Sensitive operational and Main releases retain their separate
approval and validation contracts.

## Validation evidence and limits

| Local check | Result |
| --- | --- |
| Existing maintenance failure/recovery scenarios | 7 passed |
| Existing cache ownership/group/mode failure scenarios | 12 passed |
| Single-owner authorization/commit/branch rejection scenarios | 34 passed locally; includes all retained range/identity guards |
| Vite manifest/file validation scenarios | 5 passed |
| UI scope and forbidden-path fixtures, symlink/deletion/SHA rejection | Passed |
| Receiver arbitrary command/SCP/SFTP/Main rejection | Passed |
| Bash syntax, workflow YAML parse, Git whitespace check | Passed |
| Embedded PHP syntax and repository-locked Pint v1.30.3 format plus `--test` | Passed |

Local tests exercise existing maintenance/cache failure handling, the new path policy, exact-head Owner authorization/revocation and locking order. Real `flock` contention runs on Linux CI; Git Bash lacks `flock`. The pipeline remains disabled, so live credential/receiver/deployment commissioning and browser acceptance are intentionally pending Owner approval. The draft PR's Actions run supplies Linux guard evidence without receiving deployment secrets. No VPS PHPUnit, database test suite, deployment, credentials activation or server configuration change was performed by this assignment.

## Consolidated CI and visibility coordination

The reconciled branch incorporates #300's actual Staging integration through a
normal merge, keeping H3.1 intact and declaring this PR's own protected
infrastructure delta. Require the permanent `Release validation`, `Regression gate` and
`pint-gate` contexts (GitHub Actions app 15368) for PR acceptance. Only after those
gates are live may the overlapping delivery PR application suite be removed;
keep guard tests and the exact integrated Staging push validation/build. Do not
use the informational report job, old PR results or manual check names to unlock
credentials. The classifier and server safeguards remain unchanged.

B9.4 must review any separately approved public-to-private transition before it
happens. The personal repository needs GitHub Pro-or-better for private branch
rules/environments. Public standard runners are free; private compute/storage
uses the account allowance and possible paid usage. GitHub Pro/Team private
environments do not provide all public-only reviewer/wait controls. Verify the
plan, preserved effective rules, Owner receipt enforcement, budget and private
repository access for every runner, integration and server fetch. Keep the
server-to-GitHub read credential separate from the Actions-to-server forced
command key. No visibility or credential change is performed by this proposal.

## Reconciliation after PR #300

PR #300 is integrated at `c50e0151aece793e0b6ef09c7a26c9357561dc06`.
The active Staging ruleset is `29266699`, with no bypass and all three permanent
CI contexts. Eligible PRs use those current merged-candidate regression gates;
the delivery workflow runs only fast guard/scope checks on PRs. It does not repeat
its database/build/regression pass before merging. After an eligible Staging push,
`validate` still tests/builds the exact integrated commit once, before Owner
receipt verification and any secret-bearing job. An older PR result is never a
substitute for that integrated-commit evidence. Failed/empty tests cannot pass.

Main CI/protection is a separate infrastructure-only proposal in #303, based on
Main's own code; it does not enable automatic Main deployment. Every Main release
requires explicit Owner approval of the exact release and recovery scope. This
workflow listens only to Staging, and its forced receiver rejects Main. No
commissioning flag, credential, environment or server setting is activated here.
