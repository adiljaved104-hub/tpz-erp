#!/usr/bin/env bash
# Historical feature-release audit only. Not an ERP regression gate.
set -euo pipefail
git fetch origin staging
base=$(git rev-parse origin/staging)
expected=database/migrations/2026_12_03_120000_create_marketplace_return_removal_quantity_events_table.php
migrations=$(git diff --name-status "$base" HEAD -- database/migrations)
# After PR #255 merged, follow-up PRs have no migration delta. Any
# non-empty delta must still be exactly the Owner-approved addition.
test -z "$migrations" || test "$migrations" = "$(printf 'A\t%s' "$expected")"
test -z "$(git diff --name-only "$base" HEAD -- composer.json composer.lock package.json package-lock.json)"
test -z "$(git diff --name-only "$base" HEAD -- app/Services/Accounting app/Services/Invoices app/Services/Orders/OrderService.php routes/api.php)"
mapfile -t paths < <(git diff --name-only --diff-filter=ACMR "$base" HEAD -- '*.php')
if ((${#paths[@]} > 0)); then
  for path in "${paths[@]}"; do php -l "$path"; done
  vendor/bin/pint --test "${paths[@]}"
else
  echo 'No changed PHP files to lint.'
fi
