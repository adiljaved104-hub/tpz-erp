# TPZ ERP project knowledge base

Start here when joining or resuming the project. This is the central continuity index;
existing detailed specifications remain authoritative for their subjects. Roadmaps,
green CI, documentation and status fields do not grant deployment or configuration authority.

## Resume in this order

1. Read [AGENTS.md](../../AGENTS.md), [current status](status.md) and the [session registry](sessions.md).
2. Find the relevant workstream in the [master roadmap](roadmap.md), then its existing detailed reference.
3. Read [decisions and business rules](decisions-and-rules.md), [release/issue ledger](releases-and-issues.md) and the latest applicable handover.
4. Follow [handover and recovery](handover.md). Confirm the exact branch, commit and release exclusions before changing shared work.

## One home for each subject

| Subject | Canonical entry |
| --- | --- |
| Roadmap, development progress, B9.6 | [roadmap.md](roadmap.md) |
| GitHub versus runtime status | [status.md](status.md) and [generated GitHub snapshot](data/github-status.json) |
| Approved business invariants and Owner decisions | [decisions-and-rules.md](decisions-and-rules.md) |
| Releases, known issues and pending improvements | [releases-and-issues.md](releases-and-issues.md) |
| Current sessions, completed work, blockers and next actions | [sessions.md](sessions.md) and [registry data](data/sessions.json) |
| Session handover and interrupted-work recovery | [handover.md](handover.md) |
| Architecture and technical decisions | [architecture-decisions.md](architecture-decisions.md) |
| Collection and documentation checks | [tooling](../../scripts/project/README.md) |

## Evidence states

Record these independently, per environment and exact commit:

- **Planned:** approved scope or proposal exists; work has not been shown complete.
- **Implemented:** source exists on a named branch/commit; identify local-only work explicitly.
- **Validated:** named checks passed on an exact candidate/tree, with evidence links and limitations.
- **Merged:** GitHub confirms protected integration and its actual merge SHA.
- **Deployed:** a sanitized release/operator result identifies the actual live commit and outcome.
- **Owner-accepted:** a separate Owner acknowledgement identifies what was accepted and its scope.

A later failed check, superseding commit or newer release is a new fact. Preserve the earlier
record and append the new result. Distinguish code recovery, database recovery and browser acceptance.
Never infer missing evidence or manufacture a timestamp, approval, active session or live state.

## Maintenance cost and security

Update only affected records at meaningful checkpoints. Link exact PRs, commits, CI runs and
existing runbooks instead of copying transcripts or every tool result. The collector makes
read-only snapshots; it never commits them, deploys, grants approval or changes flags.

The repository was public at initialization. Keep this knowledge base safe for that audience:
no credentials, private keys, customer/employee records, confidential screenshots, raw logs,
production configuration, signed download URLs or private chat transcripts. Keep sensitive
operator evidence in its approved restricted destination and record only a sanitized reference.
