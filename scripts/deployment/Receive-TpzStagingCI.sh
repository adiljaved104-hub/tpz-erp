#!/usr/bin/env bash
# Proposed forced-command receiver. Install ONLY after explicit Owner approval.
# This file and Apply-TpzRelease.sh must be administrator-owned and not writable
# by the SSH account. authorized_keys must force this command and restrict key use.
set -Eeuo pipefail
umask 077
export PATH=/usr/local/bin:/usr/bin:/bin
command=${SSH_ORIGINAL_COMMAND:-}
if [[ ! "$command" =~ ^tpz-staging-deploy\ ([a-f0-9]{40})\ ([a-f0-9]{40})\ (tpz-staging-[0-9]+-[0-9]+-assets\.tar\.gz)\ ([a-f0-9]{64})$ ]]; then
    printf 'STAGING_RECEIVER=COMMAND_REJECTED\n' >&2
    exit 64
fi
target=${BASH_REMATCH[1]}
baseline=${BASH_REMATCH[2]}
asset=${BASH_REMATCH[3]}
hash=${BASH_REMATCH[4]}
[[ "$(hostname -s)" == srv1952424 ]]
root=/home/tpzadmin/.tpz-deployments
[[ -d "$root" && ! -L "$root" && "$(realpath "$root")" == "$root" ]]
helper=/usr/local/lib/tpz-staging-automation/Apply-TpzRelease.sh
[[ -f "$helper" && ! -L "$helper" && "$(stat -c %U "$helper")" == root ]]
[[ ! -w "$helper" && ! -w "$(dirname "$helper")" ]]
# An isolated OS identity and installed acceptance evidence are prerequisites,
# independently of GitHub flags. Never treat the shared Owner account as isolated.
/usr/bin/python3 /usr/local/lib/tpz-staging-automation/commissioning-check.py
upload=
cleanup() { [[ -z "$upload" ]] || rm -f -- "$upload"; }
trap cleanup EXIT
# An unpredictable staging file avoids collisions and stale failed uploads.
upload=$(mktemp "$root/incoming-XXXXXXXX")
timeout 120 head -c 104857601 > "$upload"
(( $(stat -c %s "$upload") > 0 && $(stat -c %s "$upload") <= 104857600 ))
[[ "$(sha256sum "$upload" | cut -d ' ' -f 1)" == "$hash" ]]
[[ ! -e "$root/$asset" && ! -L "$root/$asset" ]]
# Atomic no-clobber hard link, then remove the temporary name.
ln -- "$upload" "$root/$asset"
rm -f -- "$upload"
upload=$root/$asset
# The installed bounded coordinator must acquire shared locks, validate runtime,
# drain all scoped workers, exclude producers, verify recovery/health and hold on
# failure. It runs Laravel/helper work as the isolated unprivileged Staging user.
# No generic shell, arbitrary sudo or direct Main helper call is accepted here.
sudo -n -- /usr/local/lib/tpz-staging-automation/Runtime-TpzStaging.py "$target" "$baseline" "$asset" "$hash"
