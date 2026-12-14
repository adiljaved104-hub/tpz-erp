#!/usr/bin/env bash
# Executable contention test: runs on Linux CI; never touches a VPS or database.
set -euo pipefail
script=$(cd "$(dirname "$0")/.." && pwd)/Apply-TpzRelease.sh
lock_line=$(grep -n '^flock -n 9 ' "$script" | cut -d : -f 1)
baseline_line=$(grep -n '^\[\[ "$(git rev-parse HEAD)" == "$baseline" \]\]' "$script" | head -n 1 | cut -d : -f 1)
(( lock_line < baseline_line ))
if ! command -v flock >/dev/null; then
    echo 'SKIP real flock contention (requires Linux); ordering verified'
    exit 0
fi
temp=$(mktemp -d)
trap 'rm -rf -- "$temp"' EXIT
exec 9>>"$temp/staging.lock"
flock -n 9
set +e
# Close inherited FD before opening the same inode independently.
bash -c 'exec 9>&-; exec 8>>"$1"; flock -n -E 75 8' _ "$temp/staging.lock"
status=$?
set -e
[[ "$status" == 75 ]]
exec 9>&-
bash -c 'exec 8>>"$1"; flock -n -E 75 8' _ "$temp/staging.lock"
echo 'PASS lock contention, failure code and release'
