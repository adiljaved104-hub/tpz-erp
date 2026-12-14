# Current project status

Initial reconciliation: 14 December 2026. Use the snapshot's `observed_at` for the exact
GitHub collection time. Treat this page as dated evidence, then refresh GitHub metadata
when resuming relevant work. A GitHub head must never be substituted for a live baseline.

| Environment | GitHub protected head observed | Last confirmed runtime/acceptance evidence available to this session | Current live state |
| --- | --- | --- | --- |
| Main | `53c71b6c8782f0e544c139c60438ef4cab0d7186` — PR324 integration | PR320 operator PASS at `65bd3b7e9fe197d5efbb789aec1abe43bce95e0a`; HTTP 200, three Main workers, default lease 2100, Staging unchanged; Owner accepted Sales UI | Later runtime commit and current service state not independently confirmed here |
| Staging | `816af917167674f54b59c2d7fab4e9be8a115c1e` — operational integration PR327/322/325 | PR321 deployment and browser acceptance at `3b16c79b06ad015efb25460f9373e83ec2658980` precede the later integrations | Later runtime commit, migrations, provider activation and current service state require the latest operator result |

These are the latest complete operator/Owner results present in this continuity session,
not a claim that the environments are still at those older commits. Other sessions may
have newer evidence. Add it with the exact target, time, source and acceptance scope;
do not rerun an unchanged release simply to populate this page.

## Work currently requiring coordination

- Deployment automation: PR299 is a disabled, unmerged proposal. Current published head
  `cebf069330b19d993d3ec2f66ec5af405a70ac91` was reconciled to PR321. Newer Staging
  integration must be reconciled before protected integration. The installed runtime,
  isolated identities/credentials, pilot and recovery/activation evidence remain unconfirmed.
- PR322 was accepted for isolated Staging integration preparation and is now reported
  merged by GitHub through `816af917167674f54b59c2d7fab4e9be8a115c1e`. Its earlier
  PR description's draft/unmerged wording is historical; runtime delivery is separate.
- PR329 WeatherAPI Free is open at `d40bcd6a6f9e9415c27a6639e1fb61c59f07dadd`.
  CI success does not establish provider licensing approval, secret installation or activation.
- Reservation recovery/consolidation PR310/311/318 remains excluded from routine promotion.
- Employee Responsibility Handover Wizard belongs to the separate Inventory session.

## Authority and release exclusions

Read the active session checkpoint and existing release coordinator before moving a
protected ref or changing a server. An active exact-commit release may depend on a stable
Main/Staging tip even when a proposed PR changes only documentation. This change needs
no VPS deployment and must wait for conflicting release windows to hand back before merge.
Owner authorizations stay limited to their exact action, commit, baseline and window.

## Updating runtime evidence

Record environment, full target and baseline SHAs, result, observation time/timezone,
maintenance/worker/scheduler outcome if supplied, evidence source and separate Owner
acceptance. A known older result stays in the release ledger. Missing receipt, stale
metadata, inaccessible deployment APIs and skipped workflows remain explicitly unknown.
