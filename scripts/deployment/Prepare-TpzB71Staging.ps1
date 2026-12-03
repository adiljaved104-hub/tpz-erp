# Staging only. Default is read-only VPS preflight. Use -Deploy only after Owner approval.
[CmdletBinding()]
param(
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{40}$')][string] $ApprovedStagingCommit,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{40}$')][string] $ReviewedCandidate,
    [string] $Repository = 'C:\laragon\www\tpz-erp',
    [switch] $Deploy
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$baseline = '64a33b1ecedd1a4e7c756c252161249744fa35b1'
$migration = '2026_12_03_120000_create_marketplace_return_removal_quantity_events'
$ssh = Join-Path $env:WINDIR 'System32\OpenSSH\ssh.exe'
$key = Join-Path $env:USERPROFILE '.ssh\tpz_erp_vps_2026'
$stage = 'read-only-preflight'

function Git-Checked([string[]] $Arguments) {
    $result = & git.exe @Arguments
    if ($LASTEXITCODE -ne 0) { throw 'Git verification failed. No automatic retry.' }
    return $result
}
function Invoke-Staging([string] $Source) {
    $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($Source.Replace("`r`n", "`n")))
    & $ssh -i $key -o BatchMode=yes -o StrictHostKeyChecking=yes -o IdentitiesOnly=yes -o ConnectTimeout=20 -T `
        tpzadmin@187.53.133.85 "echo $encoded | base64 -d | bash -s"
    if ($LASTEXITCODE -ne 0) { throw 'Staging verification stopped. Do not automatically redeploy or roll back.' }
}
function Server-Preflight([string] $Expected) {
    $source = @'
set -euo pipefail
[[ "$(hostname -s)" == srv1952424 ]]
cd /var/www/tpz-erp-staging
[[ "$(pwd -P)" == /var/www/tpz-erp-staging ]]
[[ "$(git remote get-url origin)" == *adiljaved104-hub/tpz-erp* ]]
[[ "$(git rev-parse HEAD)" == '__EXPECTED__' ]]
[[ -z "$(git status --porcelain --untracked-files=normal)" ]]
[[ ! -f storage/framework/down ]]
php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'tpz_erp_staging' || $app->isDownForMaintenance()) { exit(1); }
$applied = Illuminate\Support\Facades\DB::table('migrations')->pluck('migration')->all();
$available = array_map(fn ($path) => basename($path, '.php'), glob('database/migrations/*.php'));
if (array_diff($available, $applied) !== []) { exit(1); }
echo "SERVER_IDENTITY=PASS\nDATABASE_IDENTITY=PASS\nWORKTREE_STATUS=CLEAN\nMAINTENANCE_STATUS=INACTIVE\nPENDING_MIGRATIONS=0\n";
PHP
'@
    Invoke-Staging ($source.Replace('__EXPECTED__', $Expected))
}

try {
    $repo = (Resolve-Path -LiteralPath $Repository).Path
    $origin = (Git-Checked -Arguments @('-C', $repo, 'remote', 'get-url', 'origin')).Trim()
    if ($origin -notmatch '^(https://github\.com/|git@github\.com:|ssh://git@github\.com/)adiljaved104-hub/tpz-erp(\.git)?/?$') { throw 'Unexpected repository.' }
    $remote = @(Git-Checked -Arguments @('-C', $repo, 'ls-remote', '--exit-code', 'origin', 'refs/heads/staging'))
    if ($remote.Count -ne 1 -or $remote[0] -ne "$ApprovedStagingCommit`trefs/heads/staging") { throw 'GitHub Staging does not match the approved Staging commit.' }
    $null = Git-Checked -Arguments @('-C', $repo, 'merge-base', '--is-ancestor', $baseline, $ApprovedStagingCommit)
    $null = Git-Checked -Arguments @('-C', $repo, 'merge-base', '--is-ancestor', $ReviewedCandidate, $ApprovedStagingCommit)
    $migrationChanges = @(Git-Checked -Arguments @('-C', $repo, 'diff', '--name-status', $baseline, $ApprovedStagingCommit, '--', 'database/migrations'))
    if ($migrationChanges.Count -ne 1 -or $migrationChanges[0] -ne "A`tdatabase/migrations/$migration.php") { throw 'Expected exactly the Owner-approved additive quantity-event migration.' }
    $dependencyChanges = @(Git-Checked -Arguments @('-C', $repo, 'diff', '--name-only', $baseline, $ApprovedStagingCommit, '--', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json'))
    if ($dependencyChanges.Count -ne 0) { throw 'Dependency changes are outside the approved candidate.' }
    $eventModel = (Git-Checked -Arguments @('-C', $repo, 'show', "${ApprovedStagingCommit}:app/Models/MarketplaceReturnRemovalQuantityEvent.php")) -join [Environment]::NewLine
    if ($eventModel -notmatch 'quantity events are immutable') { throw 'Append-only event protection is missing.' }
    Server-Preflight $baseline
    Write-Host 'READ_ONLY_STAGING_PREFLIGHT=PASS'
    if (-not $Deploy) { Write-Host 'DEPLOYMENT=NOT_REQUESTED'; return }

    $stage = 'guarded-release-helper'
    & (Join-Path $repo 'scripts\deployment\Deploy-TpzRelease.ps1') -Environment staging -Commit $ApprovedStagingCommit `
        -ExpectedBaseline $baseline -ExpectedMigrations @($migration) -DataChange -BuildAssets
    if ($LASTEXITCODE -ne 0) { throw 'The guarded release helper reported failure. Do not retry or roll back automatically.' }
    $stage = 'read-only-post-deployment-verification'
    Server-Preflight $ApprovedStagingCommit
    Write-Host "B71_STAGING_DEPLOYMENT=VERIFIED`nDEPLOYED_COMMIT=$ApprovedStagingCommit`nMIGRATIONS_EXECUTED=1"
} catch {
    Write-Host "B71_RELEASE=STOPPED`nSTOPPED_STAGE=$stage"
    Write-Warning 'Do not automatically redeploy, restore or roll back. Inspect the exact observed release and migration state first.'
    throw
}
