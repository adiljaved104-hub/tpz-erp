# Health Center: PR351–353 operational acceptance and Main promotion

Main remains a14fd40f5846c728dc4a0ffebb59f499e05d3c9a. Staging is93eeaee0e1df6046a8854bf8554ef13b70f7b23a. This document authorizes no Main merge, deployment, migration, AI call or monitoring activation.

## Verified release and recovery evidence

PR353 deployment receipt5c0b0d571f59460bb31adcd5e4ee6b83 PASS. Original backup receipt46ccfdf5622a453d9293c87c462bef0d PASS, retained through readiness continuation; database and private storage verified, manifest SHA2561e87da28e37b59aa21073dccf24d406eea1b4f8167509cd892820cae5a8c4dc4. Backup directory2026-12-18_163234: database SQL3525912 bytes, storage ZIP799970499 bytes. Root runtime/source recovery archive hashes bound in canonical receipts; verified by operator before deployment. Zero Staging migrations. Maintenance INACTIVE and /up,/admin/login HTTP200.

Graceful TERM reloads, no forced kill: default worker609889→624499; return-evidence-labels609878→624511; uploads609884→624528. All three replacement workers executed fresh diagnostic probes at18Dec21:41:36PKT. Effective cached capture=true; post-reload bootstrap and replacement process identities verified. Supervisor/sudoers/socket permissions unchanged; Main workers untouched.

Final-head ERP CI50339303533 and Pint50339299940 passed after ready-for-review. Readiness operator corrected to wait for new run IDs after draft transition and latest workflow-specific check suites, then clean protected mergeability. Saved canonical preflight/backup reused within original one-hour validity. No protection bypass or repeated application build.

## Live observations,19Dec00:20PKT

Health/workflow/capture remain enabled, interval5minutes, batch100, heartbeat15minutes, DB1000ms, disk80/95%, cooldown60minutes, deadline48hours. Owner in-app only. Consecutive scheduled observations continued beyond two hours after release. At19:17UTC: DB1ms, scheduler healthy, all3 queue execution probes healthy, disk38%, checksum-backed backup Healthy. HTTP sample expired at19:12UTC and correctly became Unknown; this is absence of a recent sample, not proof of outage. Latest prior observed HTTP200 at19:07UTC. Integrations remain Unknown; sign-in-lockout check is explicitly not a complete security assessment.

Supplier-direct fulfillment78 (SO-2026-000117/order101) passes the corrected positive provenance rule. Its historical issue ISS-000005 remains open with4 occurrences, last16:33:10UTC before deployment; no fresh false-positive occurrence. Do not delete diagnostic history. Genuine historical inventory22/TPZ-000020 remains open: current7/0/1 vs movement297 snapshot7/1/1, stale model reserved snapshot during transfer13 dispatch. No stock correction. Failed job1 remains retained, historical return-video temporary-file permission failure; no retry. Automatic issues deduplicate: failed-job issue3 occurrence40; inventory issue4 occurrence19. Empty/incomplete batches retain warning and outstanding issue links; clean Sales scans report0new findings while historical open evidence remains visible.

Only acceptance notifications found: Owner1 daily summary and controlled issue6 overdue alert, mobile pushfalse. Earlier escalation repeated immediately sent0. No acceptance alert to employee/external recipient. AI baseline and final unchanged:40usage rows, USD0.282955,105344 input/8837output tokens,0issue analyses. Automatic monitoring/reporting paths do not call AI; no paid request made. This is code-path/accounting evidence, not independent provider network auditing.

Prior accepted live lifecycle evidence reused: actual Owner browser report6/private attachment2/technical report download; employee UAT1 service-level confirmation→reopen→resolve→confirm; verified Knowledge Base solution1 retrieved; Owner versus Admin/employee private evidence isolation passed. Private screenshot response now explicitly private/no-store, regression passed. Real-account service checks are not claimed as separate employee/Admin browser sessions.

## Browser acceptance limit

Final browser session is signed out at Staging login. Owner sign-in is required before authenticated mobile/dark-mode acceptance. Do not use Main credentials, alter accounts or impersonate an employee. Existing PR352 screenshots document accepted UI direction; they are not new PR353 mobile/dark evidence. No final visual acceptance claimed. No redesign or additional feature work.

## Consolidated Main delta and migration scope

Candidate is based on current Main, with selective PR351,352,353 merge deltas, not a wholesale Staging merge. Main AI Assistant ManageSettings authorization retained; import-only conflict combines Main authorization and approved availability/accounting services. Main workflows/functions and unrelated Weather, inventory, finance, navigation, CSS/JS and dependencies preserved. Only CI addition is issue-intelligence callable gate and its required dependency. Existing Main-specific AI permission regression passed 11 tests / 46 assertions and validates reconciliation; mandatory new-candidate CI remains required.

Exactly two immutable approved migrations, after Main18Dec120000 baseline:
-2026_12_18_180000_add_automatic_issue_detection: nullable system reporter; source/fingerprint/occurrence fields and issue_occurrences.
-2026_12_18_190000_extend_issue_monitoring_and_assurance: category/deadline/escalation/fix fields and monitor settings, health observations, cursors, verified solutions, on-demand analysis evidence tables.

No operational record rewriting/backfill or destructive down. Existing manual issue IDs/UUIDs, events and private evidence remain. Reuse accepted additive compatibility tests; exact hashes and live Main pending-set comparison recorded in private preparation package. No Main migration executed.

## Main release/recovery preparation

Main environmentuat, database tpz_erp_uat, maintenance inactive and capturefalse verified read-only. Current Main asset manifest SHA2569ec930d43e6b938bc4d9c385dcb8adf758025e080c853a42a5e00221042783b2. PR351–353 contain no CSS/JS/dependency delta; preserve Main assets, do not deploy the Staging archive containing Weather assets. Check required view utilities against Main CSS; build only if an actual gap is proven. This asset compatibility gate remains open.

Preparation package under storage/app/release-preparation/health-center-main contains exact migration hashes, receipt copies, live evidence, unchanged guarded deployment helper, read-only preparation validator and recovery plan. It deliberately exposes no executable Main release mode before separate authorization. Before later authorized release: refresh exact protected Main head/candidate/CI, maintenance, DB/pending migrations and exact Main workers; take verified Main database+private storage backup and root runtime/source archives; acquire both environment locks; normal protected merge with exact-tree comparison; existing guarded helper applies only named migrations. Initial Main capture/monitoring/workflow disabled, alerts disabled; later controlled activation separately reviewed. Preserve Main AI credentials/budgets, never copy credentials between environments. After schema starts, no automatic SQL restore/down; stop, retain evidence and use reviewed compatible application-only recovery. Full database restore requires explicit incident approval.

Main readiness is CONDITIONAL: authenticated mobile/dark acceptance, exact-head consolidated CI, frontend utility compatibility, final guarded operator binding/Owner authorization and time-sensitive backups/preflight are outstanding. Main merge/deployment remain prohibited pending separate Owner authorization.

Weather PR340 remains independent: accepted14Dec migrations predate Main18Dec baseline and protected policy forbids backdated additions/edits to deployed migrations. Forward-only migration plus explicit cross-environment history reconciliation requires separate data-integrity review; preserve original Staging encrypted settings and both header hooks. No Weather changes included here.
