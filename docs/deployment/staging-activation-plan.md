# Final Staging automation activation plan

Status: prepared for Owner review; **not authorized or executed**. Preparing or
accepting this plan does not merge #299, install credentials or a receiver, change
GitHub/server configuration, enable either flag, deploy code, or authorize Main.
There are no schema changes in #299 and no VPS test-suite execution in this plan.

## Reviewed checkpoint and reconciliation

**Current reconciled target:** protected Staging
`e0a6f712c1229094435cbcbdb4c75c43c90aa3a7` (#309). The Owner explicitly approved
normal integration into #299, preserving accepted #305 operational/schema changes,
#306 H3 source and #309 security lockfile. The sole declaration conflict is resolved;
#299's own protected scope remains the same 13 infrastructure files. Application,
resources, schema, dependency locks and maintained CI match this target unchanged.
Fresh mandatory checks on the resulting PR head replace the older-target checkpoint.

Branch integration does not establish the live deployment state. Independently
verify live HEAD, pending migrations and installed framework/vendor compatibility
before any separately approved commissioning. The UI helper deliberately rejects
Composer lockfile changes and cannot deploy #309 by removing that guard; a reviewed
dependency-aware release/recovery procedure is separate from #299. A pending #305
migration likewise requires its own approved schema release. Automatic UI delivery
must never perform dependency or schema catch-up. No rollout is authorized here.

Earlier review evidence below records the prior #300 checkpoint, not the current
runtime state or approval to commission credentials, a server or automation.

This review fetched GitHub Staging at
`c50e0151aece793e0b6ef09c7a26c9357561dc06` (merged #300) and preserved the
already-published #299 reconciliation at
`4831c01496c86e2a0f74af936a3a99475cc5f41e` through a clean fast-forward.
The activation-document revision following that checkpoint has its own PR head;
use the final reviewed head, never this historical SHA, for the approval packet.
Current Staging must be fetched again if another change integrates.

The #299 delta against that original target contains only deployment infrastructure,
its tests/declaration and governance/runbook documentation. Application,
resources, migrations, dependency locks and #300's ERP CI, reusable suites,
validator, CODEOWNERS and Pint workflow are unchanged. Inherited H3/operational
code is not promoted or altered by this assignment.

| Responsibility | Authority after reconciliation | Required evidence |
| --- | --- | --- |
| PR release boundaries | #300 target **and** candidate release validators | Exact current target, immutable existing migrations, current protected-file hashes |
| PR regressions | #300 ERP CI's twelve reusable owners and `Regression gate` | Every dependency successful; no empty-suite, skipped-job or historical-boundary bypass |
| Submitted PHP formatting | Existing `pint-gate` | Submitted commit itself passes locked Pint |
| Deployment guard regressions | #299 fast `scope` job | Authorization, eligibility, maintenance/cache, receiver, assets and real Linux lock tests |
| Integrated application validation | #299 `validate`, eligible **Staging pushes only** | Exact integrated SHA, disposable MySQL, Blade, scoped regression, one verified Vite build |
| Release authorization | Genuine exact-head sole-Owner receipt, rechecked after queueing | Explicit single-owner governance; no claim of independent approval |
| VPS release | Restricted receiver and existing guarded helper | Fixed Staging identity, exact baseline/target, zero migrations, lock, caches/permissions, application/HTTP/assets health |

No duplicate pre-merge delivery database/build job remains. Exact post-merge
validation cannot be replaced by success on an older PR SHA. Historical audits
remain explicit opt-ins under #300. This plan does not change their assertions,
required contexts, rulesets, account plan or repository visibility.

## Approval packet and decision boundaries

Prepare one concrete packet containing: final #299 head and current Staging
baseline; the complete current delta and release declaration; hosted required
checks and guard evidence; installed-file SHA-256 values derived from GitHub
blobs; proposed forced-key restrictions/environment settings; independently
verified host fingerprint; intended first low-risk PR, recovery PR strategy,
exclusive release window and operator; evidence location and acceptance owner.
Never put a private key, passphrase, `.env`, database dump or employee data there.

Owner decisions must distinguish:

1. Acceptance and normal protected integration of the exact #299 implementation.
2. Permission for the exact Staging bootstrap release, root-owned receiver/helper
   installation, dedicated restricted key and GitHub environment configuration.
3. Permission for a bounded commissioning release/recovery window, then enablement
   of the two flags. Full unattended use follows successful recorded acceptance.

The current instruction authorizes review and preparation only. Do not create
an authorization marker, change a variable, or infer these decisions from green
checks, an existing workstation key, a hashed declaration or a previous release.

## Phase 1: protected integration, with delivery disabled

After decision 1, re-read GitHub Staging and the final #299 head. Require the normal
current-base PR path, resolved threads and exact `Release validation`, `Regression
gate` and `pint-gate` contexts bound to GitHub Actions app `15368`; verify effective
rules rather than relying on a stored ID. #300 records Staging ruleset `29266699`,
zero human PR approvals and no bypass, with force-push/deletion restrictions.
CODEOWNERS routes to the real Owner; it is not independent human approval.

Integrate normally and retain the actual resulting Staging SHA/tree and checks.
Keep `TPZ_STAGING_AUTODEPLOY` and `TPZ_STAGING_GOVERNANCE` absent/disabled. The
infrastructure release is deliberately ineligible for automatic delivery even
with an Owner receipt. No Main integration or release belongs to this window.

## Phase 2: reconcile live baseline and guarded helper versions

Under decision 2, perform read-only identity/preflight checks first. The last
reported live Staging SHA here was `e46f1b7e`; it is not proof of today's state.
Record live hostname, real application path, branch/origin, clean tracked and
untracked state, actual HEAD, MySQL database identity, migration ledger/pending
count, maintenance state, permissions and current HTTP health. Protect `.env`;
report identity checks without its values or credentials.

If live HEAD differs from the intended GitHub baseline, stop automatic delivery.
Review the **whole** forward delta and use a separately approved existing manual
release with the actual live HEAD as expected baseline. Do not substitute a wider
baseline into an old Actions run or silently migrate/backfill. Require zero
pending migrations for the eventual automatic UI release. Build assets only if
the reviewed delta needs them; use locked CI/local inputs, never install packages
on the VPS. UI-only helper behavior does not require a new database backup per
release; preserve existing backup/recovery evidence and approve any broader
data/storage backup operation separately.

Record hashes of the GitHub-reviewed `Apply-TpzRelease.sh` used by the manual
operator and the installed automatic copy. All Staging operators must adopt the
same reviewed lock-capable helper before commissioning. Older helpers do not
participate in the lock; a shared filename alone does not serialize them. Pause
other releases, migrations and browser write tests for the agreed window.

## Phase 3: install restricted access without enabling delivery

Under decision 2, an administrator installs the reviewed receiver/helper in
`/usr/local/lib/tpz-staging-automation/` from the recorded GitHub commit, with
root ownership and no deploy-account write permission on files or parent paths.
Verify every parent is an actual trusted directory, not a symlink. Keep release
evidence outside the webroot under the existing private deployment directory.
Install no application source by hand on the VPS and grant no new sudo capability
to CI. Record helper/receiver hashes, ownership and modes without secret content.

Create a distinct Actions-to-Staging key; do not reuse the workstation or Main
key. Its authorized-key entry must force the reviewed receiver and restrict PTY,
forwarding, agent forwarding, user rc, shell and SCP/SFTP access. The receiver
accepts only its exact Staging command and bounded checksum-verified archive;
it has no Main or arbitrary command mode. Inspect effective OpenSSH behavior.
The existing deploy account's shared-host privileges remain a documented trust
boundary; the forced key is not OS isolation from a compromised sole Owner.

Configure `staging-automation` for branch `staging` only, with environment-scoped
`STAGING_SSH_KEY` and independently verified Ed25519 `STAGING_KNOWN_HOSTS`.
Keep server-to-GitHub read access separate, read-only for this repository and
strictly host-verified. No visibility transition is included. Check the actual
GitHub plan and environment capabilities before approval; do not silently remove
an unavailable protection. A commissioning environment reviewer, if used, must
allow the sole Owner to authorize their own triggered deployment; describe it as
Owner authorization, not two-person control.

Both enablement flags stay disabled through installation. Confirm that no queued
deployment can receive the new secret unexpectedly. Check SSH restrictions and
failure exits under the approved commissioning procedure without changing
application records or operational source files.

## Phase 4: bounded commissioning and acceptance

Use a reviewed, mechanically eligible presentation-only PR. Its exact head needs
the genuine Owner's first-line receipt
`[staging-owner-authorized] head=<40-character PR head SHA>`. This permission
does not override the path exclusions. CI/deployment/security changes, tests,
services, migrations, dependencies, accounting and other excluded changes use
their separately approved path. The assistant must never invent an Owner receipt.

Before decision 3 takes effect, record an evidence matrix:

| Check | Where to prove it | Required result |
| --- | --- | --- |
| Missing/stale/bot/App/ambiguous Owner decision and revocation | Credential-free authorization fixtures; approved receipt readback | Denied; current genuine exact-head decision only |
| Forbidden path/new migration/dependency/permission change | Disposable CI policy fixtures and actual first PR diff | Denied; no scope expansion |
| Wrong server/DB/baseline, dirty tree, already-active maintenance | Disposable deployment fixtures plus read-only live identity/state preflight | Refusal before mutation; no fault injection by editing VPS source or `.env` |
| Concurrent deployments and failure recovery | Real Linux `flock` fixture; coordinated installed-helper inspection | Second process denied, lock released on exit, no legacy helper active |
| Shell/SCP/SFTP/Main, wrong host trust, corrupt/oversized archive | Fixture/restricted-transport commissioning tests before application mutation | Refused; no general shell or host-key bypass |
| Target/assets provenance | Same-run integrated-SHA tests/build/artifact, manifest checks and archive digest | Exact target, all manifest files present, legitimate empty Vite JS allowed |
| Successful first release | Approved Staging window | Zero migrations, clean exact HEAD, permissions/cache/maintenance checks, login and `/up` 200, DB health and every referenced asset 200 |
| Browser acceptance and forward recovery | Owner/user browser acceptance, then a reviewed recovery PR/window | Correct UI; recovered compatible application/assets through GitHub; no DB restore/reset |

Existing automated tests cover the named policy, maintenance/cache, receiver
command, asset and Linux-lock scenarios; they are not evidence that all installed
transport refusal cases or a live recovery have been commissioned. Capture each
uncovered case before unattended use. Never run PHPUnit, destructive suites,
down migrations, data-write tests or deliberate application-breaking edits on an
operational VPS. Exercise destructive/refusal faults in disposable fixtures.

For the explicitly bounded window only, set
`TPZ_STAGING_GOVERNANCE=single-owner-v1` and, **last**,
`TPZ_STAGING_AUTODEPLOY=owner-approved-v1` after all prerequisites pass. Leave the
agreed Owner commissioning gate in place. Integrate the first UI PR normally;
the push's `before` SHA must equal live HEAD. Watch credential-free validation,
authorization and the queued decision recheck, then the guarded receiver. Record
run/artifact/receipt IDs, previous/target SHAs, server `RELEASE_EVIDENCE` and
health/browser results. No red/skipped check is described as a release.

Only a subsequent explicit Owner acceptance of this evidence permits removal of
an agreed temporary commissioning gate and continued unattended low-risk use.
Retain the permanent required checks, exact-head Owner receipts, path exclusions,
integrated build/tests, restricted key and server guards throughout.

## Stop, recovery and drift rules

Any identity, baseline, declaration, scope, receipt, required-check or helper-hash
mismatch stops the process. New Staging commits or pending migrations require a
fresh review; do not widen the automatic range. A missed/ineligible/failed release
uses the separately approved manual reconciliation path before another automatic
release. Coordinate an exclusive window again after any competing release.

To stop commissioning, disable the enablement flag and cancel pending/queued runs
and environment approvals; inspect already-authorized jobs as well. A variable
change alone is not proof that an already queued/running job has stopped. Let an
active guarded deployment reach a safe recorded outcome, or use its explicit
failure procedure. Revoke the dedicated key if compromised. Never delete the
lock file or blindly terminate a helper during application mutation.

Use the [failure and forward-recovery runbook](staging-automation.md) for any
partially applied release. Read actual HEAD/cache/assets/maintenance state first.
A recovery commit preserves GitHub ancestry and schema compatibility, gets its
own checks and Owner authorization, and uses the actual live baseline. No automatic
database restore, old-assets-only rollback, detached checkout or force reset.

This review does not read back live secrets/variables, environment settings,
effective rulesets, server state or SSH configuration. Those are explicitly
outstanding commissioning evidence. No credential, flag, server setting,
repository visibility, Staging release or Main release is changed by this plan.

## December 13 commissioning continuation — delivery remains disabled

Main PR316 was reported successfully deployed at `261eac185dad3b5f8642a3a9d441c345d7fdc8cb`,
HTTP200, three workers running, default lease2100; Staging was unchanged. PR319 is
already protected-integrated at `47de4300fb54b4956eaef2b61b31cb04677bff5a` and takes
priority through its separately guarded manual release. No dependency/migration
catch-up is needed between its accepted live Staging baseline and release tree.
Keep the accepted dependency freeze and the reservation regression exclusion.
Owner Sales Workspace browser acceptance precedes protected Main UI promotion.

This revision reconciles #299 with PR319, preserving all application/assets,
schema and four dependency files byte-for-byte. It does not commission anything.

The earlier shared-`tpzadmin` forced-key proposal is insufficient for the required
OS/runtime isolation. The receiver now requires `tpz-staging-deploy`, actual denial
of Main traversal/read/write, and a root-controlled `commissioned.json`. Its
`proofs` must contain every field in `commissioning-check.py`, all true, and its
`installed_sha256` must match the installed receiver, apply helper, commissioning
checker and `Runtime-TpzStaging.py`. Do not create this receipt merely to get past
the gate. B9.4 must install/review the bounded runtime coordinator, prove helper,
worker/FPM identity, permissions, source/origin, shared-lock participation and
recovery compatibility, and record Owner activation approval. No account, ACL,
sudo, FPM, credential or environment changes are executed by this revision.

The runtime coordinator is an outstanding commissioning dependency, not a bundled
or installed implementation here. Reuse the successfully executed supervised
controller's PHP `-r`, private FastCGI required-capability/OPcache verification,
all-connection drain, scheduler exclusion, configuration/runtime backups and
failure holds when porting it; do not loosen checks or rerun unrelated suites.
Never grant CI general sudo or use the old shared Owner identity to pass isolation.
`TPZ_STAGING_COMMISSIONING=isolated-runtime-v1` is an additional activation latch;
leave it and both existing enablement/governance flags disabled until acceptance. The receiver
now invokes only the fixed installed runtime coordinator through bounded noninteractive
sudo; that coordinator is not supplied or commissioned here. A root-owned helper
file alone cannot substitute for per-release worker/producer/health orchestration.
Prove that the dedicated identity has no other sudo operation, and that the
coordinator refuses Main and arbitrary paths/commands. Preserve an active Main
reservation through its approved end even after the deploy process releases locks.

`release-status.json` is a versioned, sanitized GitHub artifact for future B9.6:
commit/baseline, run identity, gate results, deployment outcome, no automatic retry,
and browser acceptance tracked separately. It contains no raw command output,
credentials, database data or absolute server paths. B9.6 UI/storage is separate
application development, not introduced by this infrastructure PR.

The new Main workflow is **authorization preparation only**, has no SSH/deployment
steps or secrets, and is off unless explicitly enabled. Genuine first-line Owner
receipts use `[main-owner-authorized] target=<sha> baseline=<sha> start=<ISO8601> end=<ISO8601>`;
replace `authorized` with `revoked` to revoke. Latest genuine exact-range decision
wins. Bot/App decisions, stale refs, unprotected/unmerged Main and inactive/unbounded
windows are denied. Urgent releases need no midnight wait. A separate infrastructure-
only protected Main PR, restricted Main receiver/identity, scoped runtime coordinator,
environment gate, supervised pilot/recovery evidence and Owner activation approval
remain prerequisites for actual Main automation. No deployment is implied by an
authorization artifact, a skipped job, green checks or either feature flag.


## December 14: UI releases accepted; automation is the immediate priority

Owner supplied the final supervised Main PR320 deployment result: PASS at
`65bd3b7e9fe197d5efbb789aec1abe43bce95e0a`, HTTP 200, three Main workers,
default queue lease 2100 and Staging unchanged. Owner separately approved the
Main Sales Workspace UI. Operational acceptance is complete. This statement
uses the supplied operator result; no duplicate live probe is claimed.
Staging PR321 is accepted at `3b16c79b06ad015efb25460f9373e83ec2658980`.
PR299 is reconciled normally onto that Staging baseline; all application,
resources, schema and dependency files remain identical to accepted Staging.

The intended operating path remains GitHub-hosted delivery through dedicated
restricted SSH credentials and the root-controlled coordinator. The Owner's
Windows computer is not part of that steady-state path. Reuse PR320/PR321's
successful runtime, private FPM, queue drain, code/assets/cache recovery and
checksum evidence rather than repeating source assessments or builds.

The immediate implementation work is the missing installed Staging runtime
coordinator, using the successfully executed PR321 scheduler completion wait
(65-second reload allowance, 10-second quiet interval, bounded natural completion)
and both shared locks. Resolve lock ownership/handoff explicitly: the current
CI apply helper acquires staging.lock, so a coordinator holding an independent
open description of the same lock must not invoke it unchanged and deadlock.
The coordinator and helper must share a verified inherited lock descriptor or
have one reviewed lock owner, while preserving exclusion with manual/Main
operators. Do not remove or replace lock files to solve this.

Keep receiving identity and application/runtime identity isolated from Main;
never port the shared Owner identity into CI or grant general sudo. Install
only the exact reviewed root-owned coordinator/receiver/helper with dedicated
noninteractive credentials and accepted security/isolation proof. The existing
commissioning checker intentionally refuses activation until that code,
installation, supervised pilot and failure/recovery acceptance are present.
The supplied Main PASS is not proof that these automation prerequisites exist.

After the Staging pilot and recovery are accepted, prepare protected Main
runtime delivery with genuine exact-commit/baseline/window Owner authorization.
The current Main workflow is authorization-only and cannot deploy Main; do not
represent it as Windows-independent Main deployment. Do not activate either
pipeline or populate commissioning receipts to get past unfinished work.
