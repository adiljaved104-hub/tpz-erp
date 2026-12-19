# Main Health Center deployment and controlled activation — 19 December 2026

## Authorized scope and deployed baseline

PR354 merged and deployed at `748c0c98a2d517b81f6ea8dae2f9b269fecd5610`; reviewed candidate `ea5193c1b3abe556cb9826c67f8c35846ce2fdcd`. Staging remained `93eeaee0e1df6046a8854bf8554ef13b70f7b23a` during release and activation. Weather is owned by another session and is outside this report and this session's changes.

Protected ready-for-review ERP CI `50443800559` and Pint `50443799918` passed. Exact two migrations applied: `2026_12_18_180000_add_automatic_issue_detection` (batch71) and `2026_12_18_190000_extend_issue_monitoring_and_assurance` (batch72). No pending migrations. The single consolidated Main asset build was reused; its JavaScript matches prior Main and excludes Weather. No additional application build or unchanged test suite was run for activation.

## Deployment and recovery receipts

Fresh preflight `9ed3b8b5991b41b5883a1256e1457e69`; combined database/private-storage backup `7f090f886d4b4d91a883188f8da5bd6c`; canonical backup revalidation `248c4ca7aaff49b499217aa557ae5f95`; successful deployment `9f9a009f14f44266b02f6e2b4e38725e`.

Backup directory `2026-12-19_043138`: database66,052,285bytes, storage196,356,980bytes; manifest SHA256 `0000695fec8269f2f2ca5b63e390c43c1fe32b08f2efbb5f6b2f4f7deb2934d2`. Root-private source/runtime recovery archives and their checksums remain bound in canonical receipts. No duplicate backup, rollback, seed, failed-job retry or operational correction was performed.

Deployment verified maintenance inactive and `/up` / `/admin/login` HTTP200. All three exact Main workers were gracefully reloaded and executed fresh probes. Capture, monitoring, workflow and issue notifications were initially disabled, as authorized. Main AI baseline:9usage rows, USD0.003805,28,159input/1,977output tokens,0issue analyses.

## Main Owner browser acceptance

The Owner session opened Issue Management, System Health, Monitoring & Alerts, Knowledge Base and Settings successfully. Issue/Knowledge Base empty states reflected actual Main data; Staging UAT content was not copied. Health showed actual HTTP/database/scheduler/worker/storage/checksum-backed backup observations; failed-job warnings remained visible. Unsupported integration observations were Unknown and the security check explicitly disclaimed complete certification. Settings displayed the accepted numeric thresholds and Owner-inbox-only delivery. Browser error log was empty. Actual Main screenshots were retained in the Owner acceptance artifact package.

## Controlled activation

The Owner had already enabled health and read-only workflow settings through the existing UI. These accepted values were preserved: interval5minutes, DB1,000ms, disk80/95%, heartbeat15minutes, cooldown60minutes, deadline48hours, batch100, Owner in-app only. The accepted values were later saved once as typed integers through the existing Owner service after a real Carbon deadline failure was diagnosed; no numeric limit or delivery mode changed.

Activation receipt `4e62efbd0e234444a660efecf4dcfa91` PASS, completed19December09:50:05PKT. Exactly `ISSUE_AUTOMATIC_DETECTION=true` was changed through the guarded release configuration. The existing cross-environment locks, exact Main/Staging/database/schema/worker fences and stop marker were honored. Previous environment and cached configuration remain root-private in `/var/lib/tpz-main-activation354/4e62efbd0e234444a660efecf4dcfa91`; no credential contents were exported. An initial local Windows module-path error occurred before SSH or Main mutation; the child Windows PowerShell native module path was corrected and offline-validated before successful execution.

All three Main workers then received graceful TERM and returned RUNNING with fresh execution evidence: default709987→711304; return-evidence-labels709999→711316; uploads710012→711329. No forced kill, broad restart, socket/sudoers/Supervisor security change. Effective cached capturetrue and all three queue connections bound to `tpz_erp_uat`; Staging configuration remained unchanged. Audit event `issue.main_capture_activated` records the change. AI accounting was identical before and after activation.

## Reconciled operational acceptance and exact blocker

Read-only verification at19December14:40:42PKT confirmed Main still `748c0c98a2d517b81f6ea8dae2f9b269fecd5610`, capture/health/workflow enabled, and the accepted5/100/15profile with Owner-inbox-only delivery. There were55post-normalization application health observations. The latest three were HTTP200 at14:29:04,14:34:04 and14:39:04PKT; all three worker probes were fresh at14:39:06PKT. These prove health sampling continuity, **not full successful monitoring-command completion**.

The first complete escalation attempt failed because HTML numeric values were stored as strings and Carbon `addHours` requires a number. The live accepted profile was normalized through `IssueMonitoringSettings::update` at09:56:35PKT; audit `issue.monitor_profile_normalized` records the same values with correct types. A local review patch now normalizes legacy reads and validated writes. No deployed source change has been made.

The subsequent exact blocker is the current daily log `/var/www/tpz-erp-uat/storage/logs/laravel-2026-12-19.log`, owned bywww-data UID/GID33 with mode0644, which the scheduler user cannot append. Resolving the new `issue.summary` rule uses its existing safe catalog defaults and logs a warning for an unpersisted rule row. The append failure raises `UnexpectedValueException` through `NotificationRuleService.php:46` → `CriticalAlertDispatcher.php:26` → `IssueEscalation.php:46`, so scheduled escalation does not complete. At14:40PKT, scheduler failure issues remained open with289occurrences; no issue notification had been delivered since normalization. **Owner-only delivery and notification deduplication are not practically accepted yet.** No failed job was retried and no operational record was corrected.

A narrowly scoped privileged current-log repair was proposed but its execution request was rejected because automatic approval review exhausted its allowance. That command was not executed; no repair script or permission change resulted. During the resumed work, all Main verification was read only. Main settings, permissions, jobs and deployment were left unchanged.

The local source patch also sets the daily Monolog permission to0660 for future log creation/rotation. This removes world-read access and allows the existing trusted application group to append. It does not repair the already-existing Main file owned by another user; that one-file privileged action still needs separate approval. No recursive chmod, Supervisor/socket/sudoers or notification rule changes are included.

## AI accounting attribution

Activation baseline was9usage rows/USD0.003805/28,159input/1,977output tokens/0issue analyses. At read-only resume this was11rows/USD0.004179/28,477input/2,661output tokens/2analyses. Every new usage row links by message ID to an explicit on-demand analysis requested by active Owner user1: `analyze`, message20, USD0.000218; `root_cause`, message22, USD0.000156. These two Owner requests account for the entire USD0.000374 increase. No unmatched automatic usage was found, and this session made no AI request. Monitoring/reporting still have no AI invocation path. An unchanged total-usage claim would be incorrect.

## Focused local validation and remaining approval

The source review patch changes only typed monitoring settings and the daily logging permission, plus focused regressions and this documentation. Three disposable SQLite type/deadline/validation tests passed19assertions. The new log-rotation regression passed3assertions on Windows and additionally asserts the actual POSIX0660mode in Linux CI. Existing successful unrelated suites and frontend assets are reused; no frontend build, package upgrade or schema migration is needed.

Separately approved Main actions are still required: (1) repair only the exact current daily log to0660 while preserving verified owner/group and file identity, and (2) protected integration and guarded deployment of the persistent settings/logging fix after review and mandatory CI. Then verify at least three complete successful scheduled cycles, actual Owner inbox delivery and deduplication, unchanged operational records and AI attribution. Do not mark full operational acceptance complete before that evidence exists. The patch is prepared for review only and has not been deployed.

## Recovery and limits

Do not automatically correct workflow findings or retry historical failed jobs. Investigate affected records before any separate remediation. Preserve diagnostic history and private evidence. Missing/stale or unsupported observations stay Unknown; bounded workflow checks are not full-system or security certification. If activation fails acceptance, stop further activation, preserve receipts and use a separately reviewed configuration recovery; never restore SQL or roll back evidence migrations automatically. Paid AI remains deferred and automatic monitoring/reporting must invoke no AI API.
