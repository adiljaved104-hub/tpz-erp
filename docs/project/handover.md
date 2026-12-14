# Session handover and recovery

## Resume checklist

1. Read AGENTS, the central index, status, decisions, matching registry entry and module reference.
2. Verify repository/branch/full HEAD and working tree. Preserve existing uncommitted work;
   use an isolated feature worktree for another scope. Resolve conflicting session ownership
   before changing shared files, protected refs, release helpers or infrastructure.
3. Read exact PR state and current checks. Reuse successful evidence only while commit/tree,
   base, environment, dependency set and test contract remain applicable. Do not repeat closed
   work or revive excluded regressions from an old handover.
4. Separate GitHub head from actual deployed SHA. If deployment is in scope, require its exact
   authorization, baseline/window, exclusions, live state and accepted recovery evidence.
5. Execute the next recorded action and update only the affected checkpoint/ledger facts.

## Checkpoint template

```text
Session ID / module owner / observed time and timezone:
Scope and explicit exclusions:
Completed work (implemented / validated / merged / deployed / Owner-accepted separately):
Current task and progress:
Owner-approved decision IDs, scope and remaining authorization requirements:
Repository / PR numbers / branch / full starting and work commits:
Validation (exact candidate/tree, check names/run URLs, PASS/FAIL/PENDING, limitations):
Deployment (environment, actual live commit/outcome/time/source) or NOT PERFORMED:
Recovery/maintenance/worker/scheduler evidence when relevant:
Remaining blockers and conflicting sessions/release windows:
Next actionable steps and handback owner:
```

## Interrupted or lost workspace

A local-only file or temporary checkout is not durable project memory. Before a long pause,
context exhaustion, session transfer or environment change, checkpoint valuable authorized
work on its isolated branch and record its full commit/PR, tests and unresolved work. Do not
commit secrets or run a push merely because a checkpoint is requested; preserve existing
branch/approval rules. Record an unsynced checkpoint honestly if a connector or push fails.

After interruption, use the protected repository record and owning PR first. Compare their
latest heads with the recorded checkpoint. Recover an existing proposal before recreating it.
A stale registry, missing artifact or unknown external session is a reason for a focused
read/clarification, not permission to reset branches, discard changes or repeat deployments.

## Release recovery

Use [existing deployment procedures](../../scripts/deployment/README.md) and
[backup/disaster recovery](../BACKUP_RESTORE_DISASTER_RECOVERY.md). Preserve failed-state
and backup evidence. Check actual commit, maintenance, scheduler, worker and lock states;
never infer them from a preflight PASS. Keep scoped failure holds until the applicable
recovery is proven. No automatic DB restore, force-kill, global service restart or blind
Deploy retry is authorized here. Owner browser acceptance and operational closure remain
separate from CI and HTTP health. Documentation changes require no VPS deployment.
