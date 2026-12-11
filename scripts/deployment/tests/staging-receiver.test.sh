#!/usr/bin/env bash
set -euo pipefail
receiver=$(cd "$(dirname "$0")/.." && pwd)/Receive-TpzStagingCI.sh
for command in '' id 'bash -s' 'scp -t /var/www/tpz-erp-uat' 'internal-sftp' 'tpz-staging-deploy main' 'tpz-staging-deploy a b ../../.env c'; do
    set +e
    output=$(SSH_ORIGINAL_COMMAND="$command" bash "$receiver" 2>&1)
    status=$?
    set -e
    [[ "$status" == 64 && "$output" == *STAGING_RECEIVER=COMMAND_REJECTED* ]]
done
echo 'PASS receiver rejects shell, SCP/SFTP, Main and malformed arguments before server access'
