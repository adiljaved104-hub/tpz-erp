# Release history, known issues and pending improvements

## Release ledger

This compact ledger links immutable evidence instead of copying logs. Missing runtime
or acceptance evidence remains unconfirmed. Initial GitHub reconciliation: 14 December 2026.

| Work / PR | Protected integration | Validation / runtime / Owner evidence |
| --- | --- | --- |
| CI governance PR300 / PR303 | [PR300](https://github.com/adiljaved104-hub/tpz-erp/pull/300), [PR303](https://github.com/adiljaved104-hub/tpz-erp/pull/303) | CI-only integration; not application deployment. See [required gates](../ci/required-gates.md) |
| Main operational PR316 | `261eac185dad3b5f8642a3a9d441c345d7fdc8cb` | Recorded Owner-supplied deployment PASS; later Main release preserves these corrections |
| Staging PR319 | `47de4300fb54b4956eaef2b61b31cb04677bff5a` | Accepted code/assets evidence precedes PR321; dependency deferral is release-specific, not permission for upgrades |
| Staging PR321 | `3b16c79b06ad015efb25460f9373e83ec2658980` | Initial scheduler race failed held; verified baseline recovery, corrected bounded scheduler wait, successful deployment and final Owner browser acceptance recorded in continuity session |
| Main PR320 | `65bd3b7e9fe197d5efbb789aec1abe43bce95e0a` | Validated head `24141de7b8a819856a8c73418c14b4217467153e`; ERP [49138482459](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/49138482459) reused. Protected integration succeeded after configured ready-event gates. Operator PASS, HTTP 200, three workers, lease 2100, unchanged Staging; Owner accepted. [Operational closure](https://github.com/adiljaved104-hub/tpz-erp/pull/320) |
| Staging PR323 | `ff3404433e888a9f5c1d558021ef63e489a2fb23` | Merged marketplace stock requests; later runtime/acceptance evidence not collected here |
| Main PR324 | `53c71b6c8782f0e544c139c60438ef4cab0d7186` | GitHub merged; live deployment/acceptance not inferred |
| Staging PR328 | `f8180cc72277717c26eeaff8c411aa82b832c5fb` | GitHub merged office-weather implementation; defaults/feature/provider activation and browser acceptance remain separate |
| Staging operational integration PR327 / PR322 / PR325 | `816af917167674f54b59c2d7fab4e9be8a115c1e` | GitHub merge records link the integration; candidate `da2914ee58cd192cd72443e61d01ed9434918363`, ERP [49281717432](https://github.com/adiljaved104-hub/tpz-erp/actions/runs/49281717432) PASS. Initial PR322 head `b01731fe6f38fe4d4a93ddc33950bdcf0f854759` passed 71 tests/482 assertions; later integrated fixture corrections belong to newer evidence. Current runtime remains unconfirmed here |

For each new release add environment, full validated/candidate/merged/deployed SHAs,
CI/artifact source, outcome and time, recovery result if used, and separate Owner
acceptance. Link detailed existing release notes; never attach credentials or raw backups.

## Known issues / next improvements

| Item | Published evidence / boundary | Next action |
| --- | --- | --- |
| Unattended deployment missing runtime/commissioning | PR299 remains disabled; Main workflow is authorization-only | Recover/check existing unpublished runtime work before duplicating it; finish scoped coordinator and lock handoff, isolated credentials/environment and supervised pilot/recovery |
| Reservation consolidation/recovery | PR310/311/318 is held/excluded | Separate operational review and exact approved correction; do not import into unrelated promotion |
| Damaged and historical after-sales scope | PR322/325 integrated through PR327 on Staging | Use final integrated CI and actual runtime evidence; do not assume the initial PR head is the deployed result |
| Responsibility Handover Wizard | Separate Inventory session owns it | Obtain that session's checkpoint/branch before implementation; DevOps must not duplicate it |
| Weather provider transition | PR329 is open; provider/API credentials and activation are separate | Coordinate with the active weather/release session and existing acceptance runbook |
| Old open/superseded PRs | Open PR metadata alone does not establish active work | Confirm with owning session before closing, merging or recreating; retain historical evidence |
| B9.6 Development & Release Center | Roadmap only | Define Owner-only consumption of sanitized schemas after deployment automation stabilizes |
| Current live state not fully captured | GitHub metadata cannot prove a VPS release or current service health | Reuse the latest approved operator receipt; request only missing evidence when an action depends on it |
