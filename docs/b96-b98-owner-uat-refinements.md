# B9.6 / B9.8 Owner UAT refinement

Target: protected Staging `68956faf079e0effc042d621ce008e50b98b9b7d`. Main remains `a14fd40f5846c728dc4a0ffebb59f499e05d3c9a`.

## Scope and data changes

Compact reference-led Overview, separate issue detail workspace, readable `ISS-000001` references, private report slide-over, health/history, charts and six-stage workflow. Existing integer IDs, UUIDs, URLs and attachment authorization remain intact. No migrations, dependency changes or operational-record corrections. Monitoring settings use the existing JSON row. New usage statuses use the existing string column; audit records retain original reservations.

## Confirmed AI diagnosis

Read-only Staging evidence on 18 December 2026: enabled OpenAI Responses provider, configured identifier `gpt-6-luna`, server key present, active Owner authorized, budgets USD 2/day and 30/month. Sanitized provider logs show HTTP **401** at 11:05:31, 11:05:44 and 11:09:58. This establishes credential rejection, not missing authorization, an ERP budget failure, provider quota or provider HTTP 429. It does not establish whether the configured model is accessible with a valid credential.

The full-page 429 came from the existing application `throttle:3,60` / issue-analysis limit after unsuccessful attempts. Usage rows 37/38/39, messages 74/76/78, each retained USD 0.053600 with zero reported tokens: USD 0.160800 of held exposure, not confirmed spend. No paid verification was performed.

The shared ERP AI service now distinguishes definitive rejection from uncertain transport/stream failures; uncertain usage remains reserved. Audit evidence records the original hold before release. No inference is silently resubmitted. Issue analysis keeps three accepted/uncertain requests per hour, burst limits, report/user locks and unchanged budgets; definitive zero-token rejections release the issue-specific paid slot. Cached results remain reusable. Provider/model choice is fixed to the reservation. Four actions stay on demand and cannot execute ERP reporting tools or access screenshots.

Settings separate token-based estimates, held amounts, total budget exposure and reported tokens. Unavailability/cooldown appears inline; loading and disabled controls prevent duplicate clicks. A replacement **Staging** credential must be configured through the approved operator process; never copy Main credentials. One final paid request requires explicit Owner approval.

## Guarded Staging continuation after protected integration

Do not activate the old PR351 implementation before this refinement is deployed: suppression and per-queue probes belong to this release. Reuse the existing guarded deployment tooling and PR346 Retry1 privileged operator method, including interactive `sudo -v`; never change socket permissions or sudoers. Record exact approved candidate, current live baseline, clean checkout, mandatory CI, maintenance state, HTTP health, exact zero-pending-migration scope, backup checksum receipts and Main identity. Reuse applicable backup evidence; recheck freshness and integrity before release. Deploy the single already-built frontend artifact, not another build. Stop on any failed guard.

1. Deploy with capture, monitoring and workflow assurance disabled. Verify maintenance inactive, HTTP 200, zero pending migrations and the exact Supervisor worker identities below. Do not restart healthy workers unnecessarily.
2. As active Owner, save the existing Issue Center settings: interval **5** minutes; DB **1,000** ms; disk warning/critical **80/95**%; heartbeat **15** minutes; cooldown **60** minutes; deadline **48** hours; batch **100**; delivery **Disabled — safe UAT**. Enable system monitoring only; leave workflow and capture off. This enables independent safe HTTP observations.
3. Visit Staging, then inspect at least two five-minute observation cycles. Require actual database, scheduler and each queue probe evidence. Missing/stale observations stay Unknown; do not present them as healthy. Storage, checksum-backed backup and supported marketplace/security observations must have their stated scope and timestamps. Queue probes are tiny diagnostic jobs, three per interval at most, and never alter business records.
4. Enable read-only workflow assurance through the Owner settings after reviewing health. Preserve the bounded existing inventory, sales, purchasing, returns, QC, repairs, finance and security checks. Inspect recorded evidence; never manufacture broken operational records.
5. Enable `ISSUE_AUTOMATIC_DETECTION` only through the approved Staging release/configuration procedure, preserving prior settings for recovery. Keep delivery disabled. Run `php artisan issues:staging-probe <unique-lowercase-marker>` once. It verifies one clearly marked diagnostic/two occurrences without service disruption. Do not claim an unchanged usage-row count alone proves absence of concurrent legitimate Owner requests: review scoped audit/provider logs as well.
6. Reuse UAT issue #1 for report/private attachment, assignment/deadline, resolution, employee confirmation/reopen, technical download and verified knowledge retrieval. Use separate active employee/Admin/Owner sessions and check denied access to other employees' evidence. Never impersonate or alter real employees for tests. No paid AI is required.
7. If original incident logs remain available, first run `php artisan issues:reconcile-ai-rejections --owner=1` (dry run). Only after all exact identity/log/row/message guards pass, apply once with `--apply`. It transactionally releases only the three proven holds and appends evidence hashes/original amounts to audit. Missing/rotated evidence is a stop condition; do not clear unproven holds. This command is restricted to `/var/www/tpz-erp-staging` and `tpz_erp_staging`.
8. Capture actual deployed Overview/detail/report/health/settings screens in light, dark and narrow layouts for Owner acceptance. No replacement mockups or claimed screenshots from undeployed code.

Verified PR351 receipt `4ed8110e75214492905b78496d2e1f9d` records these workers RUNNING after deployment (revalidate current identities/health at release):

- `tpz-erp-staging-worker:tpz-erp-staging-worker_00`: database, default/notifications, UID 1000, timeout 120, lease 2100.
- `tpz-erp-staging-return-evidence-labels`: return_evidence_labels, return-evidence-labels, UID 33, timeout 1800, lease 2100.
- `tpz-erp-staging-return-evidence-uploads`: return_evidence_uploads, return-evidence-uploads, UID 33, timeout 600, lease 900.

## Stop and recovery

On guard/health/permission/accounting failure, stop activation; disable workflow and monitoring in Owner settings and restore the prior capture flag through the approved procedure. Suppress issue notifications. Preserve diagnostic/evidence/audit records and receipts. Revert application code only through protected Staging integration if necessary; do not roll back deployed migrations, delete evidence or rewrite usage history. Main remains untouched. Screenshots and practical monitoring acceptance remain pending until the reviewed refinement is deployed; final live AI verification additionally needs a valid Staging credential and explicit one-request approval.
