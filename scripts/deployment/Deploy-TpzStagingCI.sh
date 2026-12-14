#!/usr/bin/env bash
# Runs only on an ephemeral GitHub runner AFTER the credential-free gate.
set -Eeuo pipefail
umask 077
[[ "${GITHUB_REF:-}" == refs/heads/staging && "${GITHUB_EVENT_NAME:-}" == push ]]
[[ "${TPZ_STAGING_AUTODEPLOY:-}" == owner-approved-v1 ]]
[[ "$TARGET" =~ ^[a-f0-9]{40}$ && "$BASELINE" =~ ^[a-f0-9]{40}$ ]]
[[ "$(git rev-parse HEAD)" == "$TARGET" && -z "$(git status --porcelain)" ]]
bash scripts/deployment/staging-policy.sh "$BASELINE" "$TARGET"
[[ -s public/build/manifest.json ]]
node scripts/deployment/verify-assets.cjs
temp=$(mktemp -d)
trap 'rm -rf -- "$temp"' EXIT
printf '%s\n' "$STAGING_SSH_KEY" > "$temp/key"
printf '%s\n' "$STAGING_KNOWN_HOSTS" > "$temp/known_hosts"
unset STAGING_SSH_KEY STAGING_KNOWN_HOSTS
ssh_opts=(-i "$temp/key" -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=$temp/known_hosts" -o HostKeyAlgorithms=ssh-ed25519 -o ConnectTimeout=20 -o ServerAliveInterval=15 -o ServerAliveCountMax=4)
asset="tpz-staging-${GITHUB_RUN_ID}-${GITHUB_RUN_ATTEMPT}-assets.tar.gz"
[[ "$asset" =~ ^tpz-staging-[0-9]+-[0-9]+-assets\.tar\.gz$ ]]
tar -czf "$temp/$asset" -C public build
hash=$(sha256sum "$temp/$asset" | cut -d ' ' -f 1)
# The key's forced command accepts only this grammar and archive bytes. The
# administrator-owned installed helper is updated only through Owner approval.
ssh "${ssh_opts[@]}" -T tpz-staging-deploy@187.53.133.85 \
    "tpz-staging-deploy $TARGET $BASELINE $asset $hash" < "$temp/$asset"
for endpoint in admin/login up; do
    [[ "$(curl --proto '=https' --silent --show-error --max-time 30 --output /dev/null --write-out '%{http_code}' "https://staging.tpzerp.cloud/$endpoint")" == 200 ]]
done
