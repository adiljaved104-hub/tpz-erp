# Install the repository-managed hook once per clone/worktree.
$ErrorActionPreference = 'Stop'
$root = git rev-parse --show-toplevel
if ($LASTEXITCODE -ne 0) { throw 'Not a Git repository.' }
Set-Location $root
$current = git config --get core.hooksPath
if ($LASTEXITCODE -eq 0 -and $current -ne '.githooks') {
    throw "Existing custom hooks path: $current. Review and integrate it before installation."
}
if (-not (Test-Path 'vendor/bin/pint')) {
    throw 'Locked Pint is missing. Install the repository''s locked development dependencies.'
}
git config core.hooksPath .githooks
if ($LASTEXITCODE -ne 0) { throw 'Hook setup failed.' }
Write-Output 'PINT_PRE_COMMIT=ENABLED'
