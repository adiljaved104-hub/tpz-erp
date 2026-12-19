# B9.6 / B9.8 issue intelligence

Baseline: protected GitHub Staging `d0ebeba2afcfcf6ae4f1fca632be96ea9821465b`.

## Scope and access

- Automatic detection, bounded health/workflow observations, escalation, verified solutions, explicit AI analysis and the consolidated reference-based Issue Center.
- Existing employee reporting and private screenshots retain their authorization. Management, monitoring settings and global diagnostic evidence remain Owner-only. Explicitly AI-authorized Admins can analyze only reports they already have permission to read; AI permission does not grant global issue access.
- Issue analysis disables ERP tools and excludes screenshots. Existing AI budgets, provider retries and usage accounting apply. Identical evidence reuses prior analysis. No employee or monitoring action invokes AI.
- Health cards identify missing/stale signals as Unknown. Worker activity is evidence of an observed worker loop, not a guarantee that every queue has workers. Integration observations do not establish global integration availability.

## Database and activation

Two new migrations only: `2026_12_18_180000_add_automatic_issue_detection` and `2026_12_18_190000_extend_issue_monitoring_and_assurance`.

The first makes system issue reporters nullable, adds uniquely indexed fingerprints and occurrence counters/times, and creates occurrence evidence. The second adds category/deadline/notification/fix metadata and creates monitoring settings, health history, workflow cursors, verified solutions and AI analysis tables. Existing manual reports, events and private attachment paths are preserved. Neither migration changes operational inventory, orders, purchasing, returns, financial or permission records.

Automatic capture is off by default (`ISSUE_AUTOMATIC_DETECTION`). Monitoring/workflow settings also default off. Enable only during an authorized release after schema and cache checks. Scheduled `issues:monitor` evaluates persisted intervals and locks; no Supervisor operation is required. The web telemetry hook retains only status, duration and observation time in cache.

## Assurance rules

Primary-key batches cycle through records. Each record's related balances are read within a consistent transaction; only monitoring evidence/cursors are written. Rules cover warehouse movement balances, allocation ceilings, reservation quantities, handover totals, warehouse shipment movements, supplier delivery events/obligations, GRN correction-aware receipt totals, recorded invoice failures, manual payment snapshots, completed return disposition totals, QC certificates, repair damage quantities, posted-journal balance and the inactive reporting gate.

Rules deliberately do not infer that every historical order requires an invoice or QC. Missing tables/signals and records exceeding bounded limits produce Unknown, not a healthy certification or a business correction. Historical knowledge solutions are immutable; recurring errors reopen the same issue while retaining resolution events and occurrence evidence.

## Validation and recovery

Focused disposable SQLite tests cover detection, migration preservation, reporting privacy, lifecycle, health uncertainty/locking, read-only stock/accounting checks, cooldown/recipient routing, AI authorization/tool isolation/reuse and Livewire rendering. Mandatory ERP CI includes this suite plus existing operational and MySQL/SQLite migration gates. Reuse its required asset builds; no additional local frontend build is needed for this PR.

Release preparation remains separate: verify live Staging baseline and exact pending migrations; verify database and private-storage backups before rollout. On failure, disable monitoring/capture and revert application code through protected review. Retain additive tables and private evidence; the migrations intentionally refuse destructive down operations. Visual acceptance and implementation screenshots follow separately authorized Staging deployment. No Main or live-server changes are included.
