# Project knowledge tooling

Canonical entry: [project knowledge base](../../docs/project/README.md).

```sh
python3 scripts/project/validate_knowledge.py
python3 -m unittest discover -s scripts/project/tests -v
python3 scripts/project/collect_github_status.py --output docs/project/data/github-status.json
```

The first two commands are offline, dependency-free documentation/collector checks.
They do not boot Laravel, connect a database, build assets or access a VPS.
The third uses the read-only GitHub REST API. An optional `GITHUB_TOKEN` comes only
from the approved process environment; do not paste, persist or print it. Repository
identity and API host are fixed. Redirects are refused. Requests, response size,
pagination and deployment-status history are bounded. Partial metadata remains useful,
but errors/truncation are explicit and collection exits nonzero on endpoint failures.

The collector keeps only PR numbers/branch/commit/state, branch checks, workflow-run
metadata and GitHub deployment-record outcomes. PR titles/bodies, actor details, commit
messages, logs, deployment payloads and private configuration are omitted. A GitHub
success is evidence of that publisher's recorded status; it is not a fresh live probe,
Owner acceptance, authorization or an application operation.

The `Project knowledge` workflow validates relevant PRs, and refreshes a short-lived
snapshot artifact daily, manually and after the named existing workflows complete.
It runs trusted default-branch collection code, has read-only permissions, uses no SSH
or application secrets and makes no commits. A failed collection still publishes its
partial snapshot with errors. Retrieve the latest successful artifact or perform a
focused read when the committed snapshot is stale. Update the committed snapshot only
at meaningful project checkpoints, through normal protected PRs; do not add an auto-commit bot.

B9.6 can consume schema version 1 from `docs/project/data/github-status.json`, the
versioned session registry and existing sanitized `release-status.json` artifacts once
available. Keep private runtime receipts and genuine Owner authorization in the approved
restricted systems. Current API limitations must not be converted into passing states.
