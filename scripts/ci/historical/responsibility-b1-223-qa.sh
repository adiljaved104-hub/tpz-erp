#!/usr/bin/env bash
# Historical feature-release audit only. Not an ERP regression gate.
set -euo pipefail
npm ci
npm run build
base=4cf37d1d9f75d966635e3635cb5edf55d52d3fc0
git diff --check "$base"..HEAD
test -z "$(git diff --name-only "$base"..HEAD -- composer.json composer.lock package.json package-lock.json)"
# PR #233 adds only this approved reservation metadata migration; all other schema changes remain blocked.
# The old B1 pin also predates the stamp migration already in approved Staging; require its exact unchanged contents.
git diff --exit-code 8f813906a5771f02f15bfe11a943c700e292c994 HEAD -- database/migrations/2026_11_29_180000_add_tax_invoice_stamp_settings.php
# Freeze the complete migration tree from verified Staging, including previously reviewed migrations.
# Reject every new migration, edit, deletion or rename; do not exempt filenames.
migration_base=4a5603d764e469027019b1c8e250d29cdb04a954
git diff --exit-code "$migration_base" HEAD -- database/migrations
if git cat-file -e HEAD:database/migrations/2026_12_02_180000_add_marketplace_order_invoice_workflow.php 2>/dev/null; then git diff --exit-code 6dc0cc981c8906ad07658fae454fc40682a1ba5a HEAD -- database/migrations/2026_12_02_180000_add_marketplace_order_invoice_workflow.php; fi
mapfile -t paths < <(git diff --name-only "$base"..HEAD -- '*.php')
for path in "${paths[@]}"; do php -l "$path"; done
vendor/bin/pint --test "${paths[@]}"
