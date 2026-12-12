#!/usr/bin/env bash
# Historical feature-release audit only. Not an ERP regression gate.
set -euo pipefail
base="${PR_BASE_SHA:-5e06d43a46b9ac40dee34459e3c76818d1ceea55}"
[[ "$base" =~ ^[a-f0-9]{40}$ ]]
git merge-base --is-ancestor "$base" HEAD
git diff --check "$base" HEAD
test -z "$(git diff --name-only "$base" HEAD -- database/migrations composer.json composer.lock package.json package-lock.json app/Services/Accounting app/Services/Invoices app/Services/Orders app/Services/Purchases app/Services/StockTransfers app/Services/Inventory/InventoryAllocationService.php app/Services/Returns resources/views/invoices)"
mapfile -t paths < <(git diff --name-only --diff-filter=ACMR "$base" HEAD -- '*.php')
if (( ${#paths[@]} )); then
  for path in "${paths[@]}"; do php -l "$path"; done
  vendor/bin/pint --test "${paths[@]}"
fi
