#!/usr/bin/env bash
set -euo pipefail
policy=$(cd "$(dirname "$0")/.." && pwd)/staging-policy.sh
fixture=$(mktemp -d)
trap 'rm -rf -- "$fixture"' EXIT
cd "$fixture"
git init -q
git config user.name Fixture
git config user.email fixture@example.invalid
git config core.autocrlf false
git config core.filemode true
git -c core.hooksPath=/dev/null commit -qm baseline --allow-empty
baseline=$(git rev-parse HEAD)
blob=$(printf 'fixture\n' | git hash-object -w --stdin)
check() {
    local path=$1 expected=$2 actual=deny
    # Build the index directly: Windows cannot create newline/symlink fixtures.
    git update-index --add --cacheinfo "100644,$blob,$path"
    git -c core.hooksPath=/dev/null commit -qm fixture
    if bash "$policy" "$baseline" "$(git rev-parse HEAD)" >/dev/null 2>&1; then actual=allow; fi
    [[ "$actual" == "$expected" ]] || { echo "FAIL $path: $actual"; exit 1; }
    baseline=$(git rev-parse HEAD)
    printf 'PASS scope %s (%s)\n' "$path" "$expected"
}
check resources/views/filament/pages/dashboard.blade.php allow
check resources/css/filament/admin/theme.css allow
check app/Filament/Pages/Overview.php allow
check app/Services/Inventory/Posting.php deny
check app/Policies/ProductPolicy.php deny
check database/migrations/2026_01_01_000000_fixture.php deny
check .github/workflows/fixture.yml deny
check scripts/deployment/staging-policy.sh deny
check composer.lock deny
check package-lock.json deny
check routes/web.php deny
check resources/views/invoices/invoice.blade.php deny
check app/Filament/Pages/Finance/Accounting.php deny
check app/Filament/Pages/AccessControl.php deny
check resources/views/filament/auth/login.blade.php deny
check tests/Feature/FixtureTest.php deny
check .env deny
if [[ "$(uname -s)" != MINGW* ]]; then
    check 'resources/views/odd
name.blade.php' deny
else
    echo 'SKIP newline path fixture (Windows Git rejects the path itself)'
fi
git update-index --add --cacheinfo "120000,$blob,resources/js/link.js"
git -c core.hooksPath=/dev/null commit -qm symlink
if bash "$policy" "$baseline" "$(git rev-parse HEAD)"; then exit 1; fi
baseline=$(git rev-parse HEAD)
git rm --cached -q resources/css/filament/admin/theme.css
git -c core.hooksPath=/dev/null commit -qm deletion
if bash "$policy" "$baseline" "$(git rev-parse HEAD)"; then exit 1; fi
if bash "$policy" HEAD HEAD; then exit 1; fi
echo 'PASS symlink, deletion and invalid SHA rejected'
