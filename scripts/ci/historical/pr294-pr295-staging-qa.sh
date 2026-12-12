#!/usr/bin/env bash
# Historical feature-release audit only. Not an ERP regression gate.
set -euo pipefail
base=110b8bc18570aa72438c5604631ec7dee6c2e1c9
git merge-base --is-ancestor "$base" HEAD
git diff --check "$base" HEAD
test -z "$(git diff --name-only "$base" HEAD -- composer.json composer.lock package.json package-lock.json app/Services/Accounting app/Services/Responsibilities app/Services/Invoices/TaxInvoiceDocumentService.php resources/views/invoices)"
expected=database/migrations/2026_12_10_120000_add_invoice_customer_trn_to_orders.php
test "$(git diff --name-status "$base" HEAD -- database/migrations)" = "$(printf 'A\t%s' "$expected")"
mapfile -t paths < <(git diff --name-only --diff-filter=ACMR "$base" HEAD -- '*.php')
for path in "${paths[@]}"; do php -l "$path"; done
vendor/bin/pint --test "${paths[@]}"
