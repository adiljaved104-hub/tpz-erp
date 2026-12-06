# TPZ Laravel Pint workflow

The repository already locks Laravel Pint in composer.lock. Use that version, not a globally installed formatter.

## Local development

On Windows, execute `powershell -NoProfile -ExecutionPolicy Bypass -File scripts/quality/Enable-PintHook.ps1` from the repository with locked development dependencies installed. On Linux/macOS, review existing hooks, then `git config core.hooksPath .githooks`. This configuration is local to the clone (and may be shared by linked worktrees).

Format edited files before staging: `php vendor/bin/pint app/Path/File.php`, followed by `php vendor/bin/pint --test app/Path/File.php`. The hook checks staged PHP and refuses partially staged PHP files instead of silently changing unrelated edits. To format committed branch changes locally use `bash scripts/quality/pint-changed.sh --base origin/staging --fix`, review the diff, commit and push. Set TPZ_PHP_BIN or TPZ_PINT_BIN only for a verified local PHP executable / identical locked Pint installation. Blade templates are excluded from this gate; existing Blade checks remain.

## GitHub direct edits

The read-only PR workflow runs locked Pint on changed non-Blade PHP and verifies the formatted result. If the submitted commit needed corrections, it uploads a correction-only patch and fails the gate on that original SHA. Download the artifact, apply it on the exact PR head, verify, commit and push; the new commit triggers CI. The GitHub connector can also apply the artifact or its reviewed equivalent.

Optional fully automatic push: after repository owner review, configure a repository-specific dedicated bot credential (fine-grained token limited to this repository with Contents read/write) as an Actions secret named TPZ_PINT_BOT_TOKEN, then set the repository Actions variable TPZ_PINT_AUTOFIX=true. Never use an owner-wide token or share credentials in chat. Protect main/staging using repository rules that the bot cannot bypass. Enable only in a repository whose same-repository contributors and workflow changes are trusted. The separate bot job checks branch prefixes, same repository, staging target, patch scope, unchanged remote head and normal fast-forward push. It does not execute project code with the token. Disable the variable or revoke the token at any time. Without this opt-in, no automated write is attempted. The normal repository GITHUB_TOKEN is deliberately read-only because automated pushes may suppress or require approval for follow-up workflows. See https://docs.github.com/en/actions/how-tos/write-workflows/choose-when-workflows-run/trigger-a-workflow.

The gate does not replace any existing regression workflow or release approval. Existing CI can start concurrently on an unformatted head; once corrected, the new SHA must pass all relevant checks. Do not declare successful release based on an older SHA. After verifying the gate, the owner can configure it as a required branch-protection status check. No production deployment, database access, dependency upgrades or release changes are part of this automation.
