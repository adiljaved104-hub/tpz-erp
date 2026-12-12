# Single-owner ERP governance

Owner-confirmed model: `adiljaved104-hub` is the sole administrator/contributor;
there are no collaborators or independent human reviewers. This supersedes the
previous proposed non-author approval prerequisite for PRs #300 and #299.
No independent approval is claimed or fabricated. CODEOWNERS routes all changes
to the actual Owner; it does not create segregation of duties.

## Enforced Staging rules

Ruleset `staging`, ID `29266699`, targets exactly `refs/heads/staging`, is Active,
and has no bypass actors (including no administrator or automation exception).
Require a pull request, current-base status checks and resolved review threads.
Block force pushes and branch deletion. Retain these exact contexts from GitHub
Actions, app/integration ID `15368`:

| Context | Workflow |
| --- | --- |
| `Release validation` | ERP CI |
| `Regression gate` | ERP CI |
| `pint-gate` | TPZ Pint formatting gate |

Required human approvals: **0**. Code Owner approval and approval by someone
other than the latest pusher: **off**, because those actors do not exist.
Dismissing stale approvals remains configured but supplies no independent review.
Do not add a bypass, relax required tests or disable a failing gate to merge.
Main requires its own reviewed CI-only installation; no Main change is made here.

## Owner authorization and AI review

Routine changes still travel through a PR, the exact current-target validator,
all required regression owners, Pint and conversation resolution. Seek focused
AI-assisted code/security review when available and preserve findings/outcomes;
AI review is advisory evidence, never an independent human approval. Unavailable
AI quota is recorded explicitly, not described as a successful review.

Infrastructure, security, database/migration, accounting and Main deployment
changes need explicit Owner authorization of the concrete change and release
scope. Record the exact candidate, target baseline, relevant evidence, recovery
plan and the Owner's actual decision in the PR/release history. A green gate,
manifest hash, AI comment, CODEOWNERS entry or administrative ability is not that
authorization. The assistant must not invent/post an authorization marker without
an actual Owner decision. A prepared or accepted implementation is not permission
to activate credentials, alter a server, change visibility or deploy Main.

No existing migration may be edited/deleted/renamed. New migration declarations
need exact hashes and upgrade/compatibility/recovery evidence; a written plan is
not executed evidence. Existing protected-file controls and all meaningful
functional, security, inventory and accounting assertions remain intact.

## Explicit replacement of #299's independent-review policy

The old `TPZ_STAGING_RISK_REVIEWERS` / non-author `[staging-low-risk]` rule is
unusable with one Owner. The revised proposal requires an explicit
`TPZ_STAGING_GOVERNANCE=single-owner-v1` commissioning decision and a genuine
Owner-issued exact-head PR comment. This variable is not set by this task.

Receipt first line:

```
[staging-owner-authorized] head=<40-character PR head SHA>
```

Revocation first line:

```
[staging-owner-revoked] head=<same exact PR head SHA>
```

Only the personal repository Owner's User identity and OWNER association qualify;
bot/App-issued receipts, other users, stale heads, missing/ambiguous decisions
and a latest revocation fail closed. Reviews/AI comments/old markers do not
substitute for this receipt. Source comments are rechecked immediately before
delivery, after queued authorization. The policy permits an Owner-authored PR,
explicitly as Owner authorization, not self-issued independent review.

All existing low-risk path exclusions remain: even an Owner receipt cannot
make migration, security, accounting, service, CI or deployment changes eligible
for automatic delivery. Those changes use separately approved guarded release
procedures. Current protected Staging tip, complete reviewed forward range,
merged same-repository PR coverage, exact integrated-commit tests/assets,
restricted environment credentials, forced-command receiver, server lock,
identity/baseline/database checks, recovery and health safeguards remain required.
Automatic delivery and credentials stay disabled pending separate commissioning.

## Limitation

One principal controls code, authorization and administration. This cannot
provide independent human review, two-person control, or protection against a
compromised/hostile sole Owner or a tool acting with that identity. App binding
prevents arbitrary external status writers but cannot distinguish malicious
workflows run by the same GitHub Actions app. Protected CI changes therefore
need real Owner authorization and careful AI/security review; the limitation is
accepted and documented, not hidden as a green review. Revisit the model when a
real collaborator becomes available; never add a fictitious reviewer.

## Integration order

1. Retain the Active Staging rule and all three required checks throughout.
2. Review the revised #300 candidate and declaration. The earlier acceptance of
   `ab6c28a1` remains evidence for its unchanged implementation, not a claim that
   added governance files have the same SHA. Use normal PR checks, no admin bypass.
3. After explicit Owner authorization of the revised candidate, integrate #300
   normally and record actual resulting Staging SHA/tree. Do not deploy it to Main.
4. Hand that actual SHA to B9.3 Session 4 for #297 reconciliation, retaining all
   new performance/security assertions and separating historical benchmarks.
5. Reconcile #299 against that integrated CI architecture. Its eligible PR
   regression duplication can be removed only once replacement required gates
   are live; keep exact integrated Staging validation/build and guard tests.
6. Commission only after separate Owner approval of receiver installation,
   credential setup, exact first release/window, and recovery/acceptance evidence.

Repository visibility remains public. Any private transition needs separate
Owner approval, verified GitHub Pro-or-better protection/environment support,
actions budget and authenticated deployment access, coordinated with B9.4.

## Verified Staging CI integration

PR #300 was normally merged into protected Staging at
`c50e0151aece793e0b6ef09c7a26c9357561dc06`; Session 4 was notified on #297.
Ruleset `29266699` replaces the absent earlier ID with the identical authorized
policy. #299 now inherits this CI architecture through a normal merge. Only its
redundant pre-merge eligible-PR regression pass is removed; exact integrated
Staging validation and every authorization/server guard remain. Main CI is
separate PR #303; every Main deployment still requires explicit Owner approval.
