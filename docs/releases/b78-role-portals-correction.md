# B7.8 role portal correction

This corrects PR356's entry-only implementation. It is a Staging review candidate, not deployment or Main approval.

## Actual routes

- Staff: `/employee`, `/employee/sales-workspace` and existing authorized resource/workspace routes under `/employee/...`.
- Owner/Admin/Manager: `/management`, `/management/sales-workspace` and existing authorized routes under `/management/...`.
- Technician: `/employee` redirects to `/employee/qc-inspections`; `/employee/recorded-renewed-stock-awaiting-qc` and existing QC resource routes remain available according to existing permissions. Sales and other non-QC workspaces remain forbidden for Technicians; this correction does not broaden their role.
- Existing `/portal/employee` and `/portal/management` entries resolve to their corresponding real panel roots.
- `/admin/...` Filament page bookmarks redirect to the user's role panel, preserving route parameters and filters. The destination independently enforces unchanged resource authorization and record scope. Legacy page writes and Livewire snapshots are rejected, not forwarded.

The panels inherit one shared provider and use the same Page, Resource, Livewire, service and policy classes. There are no copied business workflows, schema changes, dependency changes or permission grants. Saved navigation preference keys normalize the portal prefix to the original admin key while generated navigation URLs remain role-scoped. Quotation-to-order/invoice links use the current panel.

## Authentication and exceptions

Role checks run on direct panel requests and persist on Livewire updates alongside Filament authentication, session/security and Technician restrictions. User panel access also rejects the other role's panel. Login, email OTP and management MFA retain the existing implementation; successful entry resolves to the appropriate role panel.

Common authentication/OTP/reset-password endpoints and non-navigation service endpoints (PDFs, evidence, AI, search, notifications and similar existing controllers) retain their established URLs and authorization. These transport/authentication endpoints are not separate workspaces, and no existing controller permission is relaxed. The `/admin` panel stays registered only for login compatibility and guarded page bookmark redirects. Main is not modified.

## Validation and release

Focused tests cover actual rendered Sales pages, both panel roots, generated navigation prefixes, cross-role rejection, guest login redirects, old bookmark filters, legacy writes, legacy snapshot replay, role change and permission denial on HTTP/Livewire, Owner-only overview amounts and Technician QC access. Existing OTP/role and Technician assigned-record workflow tests are retained. Mandatory authentication CI includes the actual workspace suite.

Use the final PR's local results and final-head required CI as evidence. Do not treat earlier PR356 entry-only browser checks as portal separation acceptance. New Owner Staging acceptance must verify actual Employee/Management URLs, navigation, resource scope, QC and login/MFA after a separately authorized Staging release. No Main promotion or deployment is authorized before that acceptance.

Release uses the unchanged existing deployment helper, exact approved Staging SHA, verified deployed baseline, clean release checkout, existing locked dependencies/assets, zero expected migrations and no data-change flag. Do not bypass host identity, SSH, release declaration, maintenance, permissions, HTTP or baseline guards. On failure, keep the receipt/logs and inspect STOPPED_STAGE; do not retry or roll back automatically. If acceptance fails, stop promotion and prepare a reviewed protected code revert; no operational data or schema rollback is required. Preserve audit history, existing login security and employee permissions.
