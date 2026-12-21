# Focused B7.8 Main promotion

## Recipient-scoped notification correction

The final review found that task, warning and notice/announcement email actions inherited the sender's current Filament panel. Dispatchers now explicitly pass the recipient's role panel to the existing Resource URL generator. Recipient selection, channels, notification payloads, deduplication, queue-time authorization and record permissions are unchanged. Managers can send Staff tasks into Employee; Staff completion alerts send Management approvers into Management. Each HR recipient's own panel is used independently in mixed audiences. The recipient must still pass existing direct-URL permissions and scopes.

New focused notification regressions are included in mandatory authentication CI and exercise generated mail actions against actual portal pages, sender panel preservation, cross-portal403, unrelated-record denial and revoked task assignment. Existing task and HR notification compatibility tests are reused with focused reruns; no frontend, schema or dependency change is introduced. The Owner authorized this correction after the protected review stop. Resolve the finding only after verification, recheck final-head CI/reviews, preserve the historical stopped receipts, and refresh expired operational evidence before promotion/deployment.

Verified GitHub and deployed Main baseline: `8a6291b0bf3c6356f6992f5e08532a027faac128`.
Owner-accepted deployed Staging: `7cf3b2ce67a936c442c13be88c2ff6aa03988ea1`.
Acceptance provenance is recorded in `b78-owner-staging-acceptance.md`.

Apply only the combined PR356/PR357 delta from Staging baseline `93eeaee0e1df6046a8854bf8554ef13b70f7b23a`, excluding its historical release declaration. Do not merge Staging history. Main's Weather, Health Center, prior operational fixes, permissions and business workflows remain its own. No B9.1–B9.3 work, migrations, dependency changes, environment/settings changes or operational data corrections.

## Routes and compatibility

Staff: `/employee`, `/employee/sales-workspace`. Technician: Employee panel with the existing QC-only restriction and own-record scope; Sales remains forbidden. Owner/Admin/Manager: `/management`, `/management/sales-workspace`. Authorized workspace links stay in their panel. Existing `/admin` page bookmarks redirect to the actor's canonical panel with query parameters preserved, then normal permissions apply. Legacy writes/snapshots and cross-panel requests are forbidden. Common authentication/controller endpoints remain shared; login/OTP/management MFA retain existing policies.

Main's Weather and Issue-report topbar hooks are inherited by both panels. Weather administration and Health sections remain Owner-only; Technician retains QC plus the existing issue-reporting exception, with Health and Weather administration forbidden. The focused Main compatibility test checks actual page responses, scoped issue-report links, retained Weather hook, zero provider requests, and the same role denials. Existing Weather, Health, financial, record-scope, QC and business evidence is reused alongside mandatory current-base ERP/Pint.

No tracked frontend inputs, views, lockfiles or asset source change. Existing deployed Main assets are compatible; never copy Staging assets. The mandatory workspace CI retains its normal build and Main provenance artifact, with no extra local build.

## Protected release and recovery review

This PR is draft. No Main merge or deployment is authorized. After review, reverify fresh Main/GitHub/live baselines, required checks, exact protected merge parents and tree identity with the tested candidate. Any baseline advance invalidates the prepared binding until reconciled and reviewed. Candidate SHA is not a protected Main release SHA.

Before any separately authorized release, coordinate the exclusive window and external producers. Retain both existing host locks, DO_NOT_DEPLOY and environment-isolation/completion fences. Use the established Main supervised controls: preserve scheduler bytes, pause only Main scheduling and the three identified Main workers, bound the drain and stop rather than kill active work. Preserve Main Weather/Health configuration, credentials, current private evidence and queue configuration.

Retain one fresh verified paired recovery set covering database/private storage, baseline code, environment, runtime/autoload/caches, Main assets and scheduler; retain private checksums/receipts without logging credentials. Zero new migrations are expected, and no database restore or failed-job replay is automatic. Never reuse the expired PR340 runtime plan or its release pins. The generic Staging wrapper alone is insufficient to establish these Main operational safeguards.

After separately authorized release, verify exact code/assets, FPM readability, both portal logins and management MFA, HTTP health, maintenance inactive, permissions, restored scheduler and three workers with fresh probes, unchanged Weather/Health profile and Staging fence. Owner Main browser acceptance is separate. On failure, retain the stopped-stage evidence and current maintenance state for Owner review; prepare a protected code recovery rather than automatic retry/rollback, SQL restore, permission changes or release-guard weakening.
