# Active development session registry

The canonical registry is [data/sessions.json](data/sessions.json). Keep one current
checkpoint per session/workstream. An open PR is a coordination signal, not proof that
an agent is running. Seeded cross-session entries are explicitly unconfirmed until their
owning session supplies a checkpoint. Never infer authority or release exclusion from age.

At a meaningful checkpoint record completed work, current task/progress, Owner decision
references, PR numbers/branch/full commits, validation and deployment evidence, blockers,
and next actionable steps. Keep module ownership and overlapping files visible. An exact
validated work commit may precede a documentation-only checkpoint commit; identify both
rather than trying to embed a commit's own future hash inside itself.

Before a new session starts, read the matching entry and existing detailed runbook. Add a
short stable session ID; do not add transcripts, private conversation links or personal data.
When blocked, specify the missing evidence or capability rather than inventing a status.
On handback mark the work completed/paused/blocked and retain the record until its successor
acknowledges it. Update one entry, not every tool result. Commit/push only to the permitted
feature branch or a protected documentation PR; never auto-push Main/Staging.
