# B2 — Authorized Renewed Direct Shipment

Isolated Staging foundation: `9ee93e1ca81013566cb3d79d8e0443307946098e`, preserving PR #240. B1 Reports changes are not part of this branch.

## Architecture review and implementation

- `RenewedQcRequirement` determines Renewed quantities requiring QC. It remains unchanged.
- `RenewedQcExceptionSalesService` tracks quantity-scoped provenance from recorded-stock QC bypass releases. It remains unchanged. The existing `qc.release_without_qc` permission is not a shipment permission and does not imply the new capability.
- `RenewedQcDispatchService` normally locks order items, products, assigned devices and inspections through inventory posting and requires QC Dispatch Ship plus current readiness. Normal shipment, device assignment, technician QR scanning and certificates retain their existing behavior.
- New permission: **`web_sales.renewed_direct_ship_without_qc`**, labelled **Renewed Orders — Ship Without QC Assignment / QR Scan**. Non-Owner default is off, including Admin. Explicit Deny works; the existing isolated Technician policy is not broadened. It is advanced access, never automatically enabled by basic Web Sales View/Edit selection.
- New action: **Direct Ship — QC Override**, independently presented in Web Sales details, Sales Workspace quick preview and the existing Mobile order detail/action schema. Confirmation and a 5–2000 character reason are mandatory. Mobile additionally requires accepted `confirmed`; the client never chooses the audit source.
- All actual shipment entry points use `WebSalesService` and `OrderService` fulfillment, not direct stock updates or status changes. Existing preallocated references remain outside business transactions. The new QC exception exists only in the explicitly authorized fulfillment path. Normal `ship()` does not silently consume this permission.
- Web Sales View/Update, ordinary Order Fulfill, current complete responsibility coverage, warehouse/platform eligibility, active reservations, stock, allocations, upgrades and manual supplier-direct prerequisites are still enforced. Supplier-direct shipping retains its separate permission; standalone Quick Receive is not granted.
- Missing/incomplete QC readiness and QR/device assignment may be waived. Known failed/rework inspections and corrupt assigned-device/certificate links cannot. Existing linked devices, certificates and inspection versions must agree and the locked inspection must match the order warehouse; waiving QC readiness cannot waive this location constraint. Related devices/inspections remain locked through fulfillment. Damaged/QC-pending/unavailable stock is never added to saleable inventory by this action; existing inventory service checks still control dispatch.
- Successful shipment writes **`web_sales.renewed_direct_shipped_qc_override`** into the existing append-only ActivityLog inside the fulfillment transaction. Properties include order and fulfillment references/IDs, actor user/employee IDs, item snapshots/quantities, readiness snapshot, reason, UTC timestamp, source (`web`/`mobile`) and idempotency key. A failed transaction commits neither fulfillment, stock changes nor this audit event. A repeated same-key request returns the existing fulfillment without another audit or deduction. Replay must match an existing QC-override audit; a normal shipment cannot be relabelled as a QC override.
- No fake QC inspection/device/certificate/pass/serial records, invoice creation or payment recording is introduced. Allocation holder identities, stock posting, actual COGS and supplier-direct receipt costing use their existing services.

## Validation and remaining Owner UAT

Dedicated non-deploying workflow: `renewed-direct-shipment-qa.yml`, PHP 8.3 and disposable MySQL 8.4 with locked Composer/npm dependencies and a temporary CI key. Existing transactional regressions run first. New shipment regressions deliberately do **not** use RefreshDatabase/outer transactions and keep `reference_sequences.enforce_transaction_guard=true` throughout actual shipping. Concurrent PHP workers use separate real MySQL connections. No destructive database reset commands are used.

Local focused QA: **18 tests / 178 assertions PASS** on PHP 8.3 / MySQL 8.4.3. Covers default-off Staff/Admin, explicit Admin grant/deny, old-permission isolation, normal QC enforcement, current responsibility, supplier-direct permission/cost/stock neutrality, physical damaged stock and released holds, immutable audit, reference safety, rollback after actual stock posting, same-key replay/mode binding, real concurrent workers and actual Filament/Workspace/Mobile submissions. Final security review reproduced an incorrectly accepted synthetic cross-warehouse QC linkage (one failing regression before correction); the guarded version now rejects it without any stock/fulfillment/audit mutation. PHP syntax, Pint, Blade compilation and whitespace checks passed. Dedicated CI additionally validates locked frontend build and selected existing permission, QR/QC, cancellation and manual-sourcing regressions.

Web and Mobile authorization, confirmation, response and shipment mutation are automated-test targets. The native Mobile client source is not in this repository: actual device rendering of the server-driven reason/confirmation fields still requires Owner Mobile UAT. No actual client screenshot or device test is claimed.

Owner should test a permitted Staff account, an ungranted Admin/Staff account, a revoked responsibility, a known failed/rework case, ordinary technician QR dispatch and an eligible manual supplier-direct case. Review the warning, immutable audit, receipt cost, remaining allocation and inventory movements before release.

## Guarded Staging preparation — do not execute before approval

Migrations: **0**. Dependency changes: **0**. Main/UAT and live records remain untouched.

After CI/security review and Owner approval, integrate only this PR into the latest Staging baseline. Recheck the exact integrated SHA and focused QA. Use a clean release checkout at that approved **Staging merge** SHA, not an assumed development SHA. Read-only server preflight must verify the real Staging host/application/database, clean worktree, maintenance status, deployed baseline, backup readiness and zero pending migrations.

From the verified release checkout, using the existing guarded Windows PowerShell helper:

```powershell
& .\scripts\deployment\Deploy-TpzRelease.ps1 `
    -Environment staging `
    -Commit $ApprovedStagingMergeSha `
    -ExpectedBaseline $VerifiedLiveStagingSha `
    -ExpectedMigrations @() `
    -BuildAssets
```

Both variables must be independently verified full 40-character SHAs. Do not supply `-DataChange`, bypass a failed gate, target `uat`, merge Main or deploy automatically. Preserve protected backups/retention and use the existing recovery procedure if deployment health checks fail. There is no authorization here for live responsibility or inventory corrections.
