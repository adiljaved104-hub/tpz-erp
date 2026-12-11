#!/usr/bin/env bash
# Historical feature-release audit only. Not an ERP regression gate.
set -euo pipefail
npm ci
npm run build
base=1d9a47dfc93afd0edbae6d1eeb8c51fb304bb957
# Compare a PR with its actual target baseline, not already-approved
# historical changes from earlier Staging releases.
if [[ "$GITHUB_EVENT_NAME" == "pull_request" ]]; then
  [[ "$PR_BASE_SHA" =~ ^[0-9a-f]{40}$ ]]
  base="$PR_BASE_SHA"
fi
git merge-base --is-ancestor "$base" HEAD
git diff --check "$base"..HEAD
# B6: exact reviewed migration and invoice service paths only; all other boundaries remain enforced.
unexpected="$(git diff --name-only "$base"..HEAD -- database/migrations composer.json composer.lock package.json package-lock.json app/Services/Responsibilities app/Services/Accounting app/Services/Invoices | grep -vFx -e 'app/Services/Invoices/MarketplaceInvoiceLock.php' -e 'app/Services/Invoices/MarketplaceInvoiceMetadata.php' -e 'app/Services/Invoices/MarketplaceOrderInvoiceService.php' -e 'app/Services/Invoices/TaxInvoiceService.php' -e 'database/migrations/2026_12_02_180000_add_marketplace_order_invoice_workflow.php' || true)"
test -z "$unexpected"
if git cat-file -e HEAD:app/Services/Invoices/MarketplaceInvoiceLock.php 2>/dev/null; then git diff --exit-code 6dc0cc981c8906ad07658fae454fc40682a1ba5a HEAD -- app/Services/Invoices/MarketplaceInvoiceLock.php; fi
if git cat-file -e HEAD:app/Services/Invoices/MarketplaceInvoiceMetadata.php 2>/dev/null; then git diff --exit-code 6dc0cc981c8906ad07658fae454fc40682a1ba5a HEAD -- app/Services/Invoices/MarketplaceInvoiceMetadata.php; fi
if git cat-file -e HEAD:app/Services/Invoices/MarketplaceOrderInvoiceService.php 2>/dev/null; then git diff --exit-code 6dc0cc981c8906ad07658fae454fc40682a1ba5a HEAD -- app/Services/Invoices/MarketplaceOrderInvoiceService.php; fi
if git cat-file -e HEAD:app/Services/Invoices/TaxInvoiceService.php 2>/dev/null; then git diff --exit-code 6dc0cc981c8906ad07658fae454fc40682a1ba5a HEAD -- app/Services/Invoices/TaxInvoiceService.php; fi
if git cat-file -e HEAD:database/migrations/2026_12_02_180000_add_marketplace_order_invoice_workflow.php 2>/dev/null; then git diff --exit-code 6dc0cc981c8906ad07658fae454fc40682a1ba5a HEAD -- database/migrations/2026_12_02_180000_add_marketplace_order_invoice_workflow.php; fi
mapfile -t paths < <(git diff --name-only "$base"..HEAD -- '*.php')
for path in "${paths[@]}"; do php -l "$path"; done
vendor/bin/pint --test "${paths[@]}"
