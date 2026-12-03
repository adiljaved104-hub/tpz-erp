# STAGING ONLY. Run -Deploy only after Owner approves final B7 disposition fix.
# Pass the final reviewed PR #252 SHA, not superseded 5f42e699 or 52d744b6.
# Default execution performs read-only VPS preflight, never deployment.
[CmdletBinding()]
param(
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{40}$')][string] $ApprovedStagingCommit,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{40}$')][string] $ReviewedCandidate,
    [string] $Repository = 'C:\laragon\www\tpz-erp',
    [string] $PhpExe = 'C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe',
    [string] $ComposerPath = 'C:\laragon\bin\composer\composer.phar',
    [switch] $Deploy
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$baseline = 'e8c76b6687ec45629914b1af0208f59adb2f905c'
$migration = '2026_12_02_230000_add_operational_display_metadata_to_products'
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
echo "SERVER_IDENTITY=PASS\nDATABASE_IDENTITY=PASS\nWORKTREE_STATUS=CLEAN\nMAINTENANCE_STATUS=INACTIVE\n";
echo "PENDING_MIGRATIONS=0\n";
PHP
'@
    Invoke-Staging ($source.Replace('__EXPECTED__', $Expected))
}

try {
    if ($ReviewedCandidate -in @('5f42e699993379915f43afbdc65a1a973938e14c', '52d744b63d835b245ff357a044cc370e9aacfe79')) {
        throw 'Superseded B7 candidate: QC and disposition posting-key corrections are required. Use the final Owner-reviewed PR #252 SHA.'
    }
    $repo = (Resolve-Path -LiteralPath $Repository).Path
    $origin = (Git-Checked -Arguments @('-C', $repo, 'remote', 'get-url', 'origin')).Trim()
    if ($origin -notmatch '^(https://github\.com/|git@github\.com:|ssh://git@github\.com/)adiljaved104-hub/tpz-erp(\.git)?/?$') { throw 'Unexpected repository.' }
    $remote = @(Git-Checked -Arguments @('-C', $repo, 'ls-remote', '--exit-code', 'origin', 'refs/heads/staging'))
    if ($remote.Count -ne 1 -or $remote[0] -ne "$ApprovedStagingCommit`trefs/heads/staging") { throw 'GitHub Staging is not the approved commit.' }
    Server-Preflight $baseline
    Write-Host 'READ_ONLY_PREFLIGHT=PASS'
    if (-not $Deploy) { Write-Host 'DEPLOYMENT=NOT_REQUESTED'; return }

    $stage = 'isolated-release-checkout'
    $null = Git-Checked -Arguments @('-C', $repo, 'fetch', '--no-tags', 'origin', 'refs/heads/staging')
    $null = Git-Checked -Arguments @('-C', $repo, 'merge-base', '--is-ancestor', $baseline, $ApprovedStagingCommit)
    $null = Git-Checked -Arguments @('-C', $repo, 'merge-base', '--is-ancestor', $ReviewedCandidate, $ApprovedStagingCommit)
    $null = Git-Checked -Arguments @('-C', $repo, 'merge-base', '--is-ancestor', '52d744b63d835b245ff357a044cc370e9aacfe79', $ReviewedCandidate)
    $qcSource = (Git-Checked -Arguments @('-C', $repo, 'show', "${ReviewedCandidate}:app/Services/Returns/MarketplaceReturnService.php")) -join [Environment]::NewLine
    if ($qcSource -notmatch 'function pendingRemovalQcQuantity') { throw 'Required Marketplace Removal QC correction is absent.' }
    if ($qcSource -notmatch 'function dispositionPostingKeys' -or $qcSource -notmatch 'Uuid::uuid5') { throw 'Required backward-compatible disposition posting-key correction is absent.' }
    $approvedTree = (Git-Checked -Arguments @('-C', $repo, 'rev-parse', "${ApprovedStagingCommit}^{tree}")).Trim()
    $reviewedTree = (Git-Checked -Arguments @('-C', $repo, 'rev-parse', "${ReviewedCandidate}^{tree}")).Trim()
    if ($approvedTree -ne $reviewedTree) { throw 'Staging tree differs from the Owner-reviewed B7 candidate.' }
    $schema = @(Git-Checked -Arguments @('-C', $repo, 'diff', '--name-status', $baseline, $ApprovedStagingCommit, '--', 'database/migrations'))
    if ($schema.Count -ne 1 -or $schema[0] -ne "A`tdatabase/migrations/$migration.php") { throw 'Expected exactly one approved additive B7 migration.' }
    $dependencies = @(Git-Checked -Arguments @('-C', $repo, 'diff', '--name-only', $baseline, $ApprovedStagingCommit, '--', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json'))
    if ($dependencies.Count -ne 0) { throw 'Unexpected dependency changes.' }
    $release = Join-Path ([IO.Path]::GetTempPath()) ('tpz-b7-staging-' + [guid]::NewGuid().ToString('N'))
    $null = Git-Checked -Arguments @('-C', $repo, 'worktree', 'add', '--detach', $release, $ApprovedStagingCommit)
    Write-Host "ISOLATED_WORKTREE=VERIFIED`nRELEASE_CHECKOUT=$release"

    $stage = 'locked-dependencies'
    foreach ($path in @($PhpExe, $ComposerPath)) { if (-not (Test-Path -LiteralPath $path -PathType Leaf)) { throw 'Existing Laragon PHP or Composer is unavailable.' } }
    $env:Path = (Split-Path -Parent $PhpExe) + ';' + $env:Path
    Push-Location -LiteralPath $release
    try {
        & $PhpExe $ComposerPath install --no-interaction --prefer-dist --no-progress --no-scripts
        if ($LASTEXITCODE -ne 0) { throw 'Locked Composer installation failed.' }
        foreach ($path in @('vendor\autoload.php', 'vendor\filament\filament\resources\css\theme.css')) {
            if (-not (Test-Path -LiteralPath $path -PathType Leaf) -or (Get-Item -LiteralPath $path).Length -eq 0) { throw "Required dependency absent: $path" }
        }
        Write-Host "COMPOSER_DEPENDENCIES=PASS`nFILAMENT_THEME_CSS=VERIFIED"
        & npm.cmd ci --no-audit --no-fund
        if ($LASTEXITCODE -ne 0) { throw 'Locked npm installation failed.' }
    } finally { Pop-Location }
    if (@(Git-Checked -Arguments @('-C', $release, 'status', '--porcelain', '--untracked-files=normal')).Count -ne 0) { throw 'Release checkout is not clean.' }

    $stage = 'fresh-full-backup'
    Server-Preflight $baseline
    Invoke-Staging @'
set -euo pipefail
cd /var/www/tpz-erp-staging
backup_output=$(php artisan erp:backup --retention-dry-run --no-interaction)
printf '%s\n' "$backup_output"
backup=$(printf '%s\n' "$backup_output" | sed -n 's/^Location: //p' | head -n 1)
[[ -n "$backup" && -d "$backup" && ! -L "$backup" ]]
backup=$(realpath "$backup")
[[ "$backup" == /var/www/tpz-erp-staging/storage/app/backups/* ]]
php artisan erp:restore "$backup" --verify-only --no-interaction
printf 'FULL_PREDEPLOYMENT_BACKUP=VERIFIED\nBACKUP_LOCATION=%s\n' "$backup"
'@
    $stage = 'existing-guarded-helper'
    & (Join-Path $release 'scripts\deployment\Deploy-TpzRelease.ps1') -Environment staging -Commit $ApprovedStagingCommit `
        -ExpectedBaseline $baseline -ExpectedMigrations @($migration) -DataChange -BuildAssets
    # Helper throws on any failed gate; never retry or automatically roll back.
    $stage = 'read-only-final-verification'
    Server-Preflight $ApprovedStagingCommit
    Invoke-Staging @'
set -euo pipefail
cd /var/www/tpz-erp-staging
assets=$(php <<'PHP'
<?php
$root = realpath('public/build');
$manifest = json_decode(file_get_contents('public/build/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
foreach (['resources/css/app.css', 'resources/js/app.js', 'resources/css/filament/admin/theme.css'] as $entry) { if (!isset($manifest[$entry]['file'])) { exit(1); } }
$files = [];
foreach ($manifest as $entry) { foreach (array_merge([$entry['file']], $entry['css'] ?? [], $entry['assets'] ?? []) as $file) { $files[$file] = true; } }
foreach (array_keys($files) as $file) {
    if (!preg_match('~^[A-Za-z0-9_./-]+$~D', $file)) { exit(1); }
    $path = realpath($root.'/'.$file);
    if (!$path || !str_starts_with($path, $root.'/') || !is_file($path) || !is_readable($path)) { exit(1); }
    // Intentionally empty JS is valid in the approved Vite build.
    if (filesize($path) === 0 && pathinfo($file, PATHINFO_EXTENSION) !== 'js') { exit(1); }
    echo $file.PHP_EOL;
}
PHP
)
[[ -n "$assets" ]]
while IFS= read -r asset; do
  [[ "$(curl --max-time 30 -sS -o /dev/null -w '%{http_code}' "https://staging.tpzerp.cloud/build/$asset")" == 200 ]]
done <<< "$assets"
[[ "$(curl --max-time 30 -sS -o /dev/null -w '%{http_code}' https://staging.tpzerp.cloud/admin/login)" == 200 ]]
[[ "$(curl --max-time 30 -sS -o /dev/null -w '%{http_code}' https://staging.tpzerp.cloud/up)" == 200 ]]
php artisan migrate:status --no-interaction
printf 'ASSETS=PASS\nLOGIN_HTTP_STATUS=200\nAPPLICATION_HEALTH=PASS\n'
'@
    Write-Host "B7_STAGING_DEPLOYMENT=VERIFIED`nDEPLOYED_COMMIT=$ApprovedStagingCommit`nMIGRATIONS_EXECUTED=1`nFINAL_HEALTH=PASS"
} catch {
    Write-Host "B7_RELEASE=STOPPED`nSTOPPED_STAGE=$stage"
    Write-Warning 'Do not automatically redeploy, restore a database or roll back after verification-only failure. Inspect the helper result and actual deployed SHA first. Retain the release checkout and backups. Use the existing release recovery runbook; additive metadata rollback does not require deleting its columns.'
    throw
}
