#!/usr/bin/env bash
# Historical feature-release audit only. Not an ERP regression gate.
set -euo pipefail
npm ci
npm run build
node --test tests/Frontend/product-detail-picture.test.mjs
git diff --check 9a2a150bb8c1523f9607d131bcda6c950a1dca1f..HEAD
migration_delta="$(git diff 9a2a150bb8c1523f9607d131bcda6c950a1dca1f..HEAD --name-only -- database/migrations composer.lock)"
grep -Fxq "database/migrations/2026_11_29_120000_create_product_images_table.php" <<< "$migration_delta"
# PR #233: exact approved additive reservation metadata exception; no wildcard or dependency exception.
# B6: allow only the reviewed additive marketplace invoice migration.
# B7: exact Owner-approved nullable metadata migration; pin accepted contents.
# B7.1: exact approved append-only Marketplace Removal quantity-event table.
# PR #296: exact inherited nullable TRN migration, pinned to accepted Staging.
git diff --exit-code 9184fc98439d2dea79cf6f41512b6d512849bf62 HEAD -- database/migrations/2026_12_10_120000_add_invoice_customer_trn_to_orders.php
unexpected="$(printf '%s\n' "$migration_delta" | grep -vFx -e "database/migrations/2026_11_29_120000_create_product_images_table.php" -e "database/migrations/2026_11_29_180000_add_tax_invoice_stamp_settings.php" -e "database/migrations/2026_11_30_180000_add_manual_reservation_order_metadata.php" -e "database/migrations/2026_12_02_180000_add_marketplace_order_invoice_workflow.php" -e "database/migrations/2026_12_02_230000_add_operational_display_metadata_to_products.php" -e "database/migrations/2026_12_03_120000_create_marketplace_return_removal_quantity_events_table.php" -e "database/migrations/2026_12_10_120000_add_invoice_customer_trn_to_orders.php" || true)"
test -z "$unexpected"
if git cat-file -e HEAD:database/migrations/2026_12_02_230000_add_operational_display_metadata_to_products.php 2>/dev/null; then git diff --exit-code a37572dbd84f47147ab12b3354afa3d87dc40558 HEAD -- database/migrations/2026_12_02_230000_add_operational_display_metadata_to_products.php; fi
if git cat-file -e HEAD:database/migrations/2026_12_02_180000_add_marketplace_order_invoice_workflow.php 2>/dev/null; then git diff --exit-code 6dc0cc981c8906ad07658fae454fc40682a1ba5a HEAD -- database/migrations/2026_12_02_180000_add_marketplace_order_invoice_workflow.php; fi
mapfile -t paths < <(git diff 9a2a150bb8c1523f9607d131bcda6c950a1dca1f..HEAD --name-only -- '*.php')
if (( ${#paths[@]} > 0 )); then
  for path in "${paths[@]}"; do php -l "$path"; done
  vendor/bin/pint --test "${paths[@]}"
fi
