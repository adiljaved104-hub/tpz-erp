#!/usr/bin/env bash
# Historical feature-release audit only. Not an ERP regression gate.
set -euo pipefail
base=a471ee0820ab2ffe2a4599ce1c409bf5b4c90c87
git merge-base --is-ancestor "$base" HEAD
git diff --check "$base" HEAD
test -z "$(git diff --name-only "$base" HEAD -- database/migrations composer.json composer.lock package.json package-lock.json app/Services/Responsibilities app/Services/Invoices resources/views/invoices)"
mapfile -t paths < <(git diff --name-only --diff-filter=ACMR "$base" HEAD -- '*.php')
for path in "${paths[@]}"; do php -l "$path"; done
vendor/bin/pint --test "${paths[@]}"
