#!/usr/bin/env bash
# Format only existing PHP files changed against a specified base or staged in Git.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
mode=check
scope=
base=
while (( $# )); do
    case "$1" in
        --check) mode=check; shift ;;
        --fix) mode=fix; shift ;;
        --staged) scope=staged; shift ;;
        --base) [[ $# -ge 2 ]] || exit 2; scope=base; base="$2"; shift 2 ;;
        *) echo "Usage: bash scripts/quality/pint-changed.sh (--staged | --base REF) [--check | --fix]" >&2; exit 2 ;;
    esac
done
[[ -n "$scope" ]] || { echo "Select --staged or --base REF." >&2; exit 2; }
list=$(mktemp)
trap 'rm -f "$list"' EXIT
if [[ "$scope" == staged ]]; then
    [[ "$mode" == check ]] || { echo "Format before staging; the hook never modifies the index." >&2; exit 2; }
    git diff --cached --name-only -z --diff-filter=ACMR -- '*.php' > "$list"
else
    resolved=$(git rev-parse --verify "$base^{commit}")
    merge_base=$(git merge-base "$resolved" HEAD)
    git diff --name-only -z --diff-filter=ACMR "$merge_base" HEAD -- '*.php' > "$list"
fi
files=()
while IFS= read -r -d '' path; do
    [[ "$path" != *.blade.php ]] || continue
    [[ -f "$path" && ! -L "$path" ]] || { echo "Unsafe or missing PHP path: $path" >&2; exit 1; }
    if [[ "$scope" == staged ]] && ! git diff --quiet -- "$path"; then
        echo "Partially staged PHP file: $path. Stage all intended changes or commit separately." >&2
        exit 1
    fi
    files+=("./$path")
done < "$list"
if (( ${#files[@]} == 0 )); then
    echo "PINT_CHANGED=NO_PHP_FILES"
    exit 0
fi
php_bin="${TPZ_PHP_BIN:-php}"
pint_bin="${TPZ_PINT_BIN:-vendor/bin/pint}"
[[ -f "$pint_bin" ]] || { echo "Locked Pint missing. Install the repository's locked development dependencies." >&2; exit 1; }
if [[ "$mode" == fix ]]; then
    "$php_bin" "$pint_bin" "${files[@]}"
fi
"$php_bin" "$pint_bin" --test "${files[@]}"
echo "PINT_CHANGED=PASS"
