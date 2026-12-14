# Architecture and technical decision index

The existing [SYSTEM_ARCHITECTURE.md](../../SYSTEM_ARCHITECTURE.md),
[DATABASE_STANDARDS.md](../../DATABASE_STANDARDS.md) and
[MODULE_SPECIFICATIONS.md](../../MODULE_SPECIFICATIONS.md) retain their detailed authority.
Use [module coverage](../b7/module-completion-matrix.md), [mobile sync](../MOBILE_PLATFORM_SYNC.md),
[accounting design](../accounting/accounting-b2-design.md) and
[CI governance](../ci/required-gates.md) instead of copying their designs here.

## ADR-KM-001 — indexed source plus separate evidence states

Accepted for this continuity implementation by the Owner instruction of 14 December 2026.
Keep detailed specifications in their established homes and a central index for current
roadmap/status/decisions/releases/sessions. Record implementation, validation, integration,
runtime delivery and Owner acceptance independently. This preserves older accepted evidence
without presenting historical planning pages or GitHub branch tips as live runtime facts.

## ADR-KM-002 — bounded read-only metadata collection

Use standard-library tooling and GitHub's read-only API with explicit output allowlists.
Collect branch/PR/CI/commit/deployment metadata; omit bodies, titles, authors, emails, logs,
configuration, credentials and opaque deployment payloads. Refuse redirects when sending
an ephemeral API token. Missing permission or truncated history must be explicit.

A bounded daily/event/manual workflow publishes a short-lived snapshot artifact. It never
writes a branch, changes a release decision or contacts a VPS. Commit an updated sanitized
snapshot only at a meaningful approved checkpoint. This keeps routine automation independent
of the Owner's Windows computer without creating continuous documentation-only commits.

## ADR-KM-003 — B9.6 consumes evidence without inheriting authority

Reserve versioned metadata/session schemas for the future Owner-only Development & Release
Center. Authorization, private operational evidence and secrets remain in approved restricted
systems. The future Center must enforce Owner-only access server-side and retain source,
commit and timestamp provenance. No B9.6 application/schema implementation is included here.

For a new technical decision, append ID/date, concrete problem, approved choice, evidence,
tradeoff, scope and supersession link. Do not retrofit unapproved architecture as settled fact.
