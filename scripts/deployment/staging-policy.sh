#!/usr/bin/env bash
# Conservative mechanical scope check. A trusted review must also attest semantics.
set -euo pipefail
[[ $# == 2 && "$1" =~ ^[a-f0-9]{40}$ && "$2" =~ ^[a-f0-9]{40}$ ]]
git merge-base --is-ancestor "$1" "$2"
list=$(mktemp)
trap 'rm -f "$list"' EXIT
git diff --raw --no-renames -z "$1" "$2" > "$list"
count=0
while IFS= read -r -d '' metadata && IFS= read -r -d '' path; do
    # Reject deletion, symlinks, submodules, executable files and type changes.
    read -r old_mode new_mode old_blob new_blob status <<< "$metadata"
    [[ "$new_mode" == 100644 && ( "$status" == A || "$status" == M ) ]] || exit 1
    [[ "$old_mode" == :000000 || "$old_mode" == :100644 ]] || exit 1
    [[ "$path" != *$'\n'* && "$path" != *$'\r'* && "$path" != *..* ]] || exit 1
    lower=${path,,}
    case "$lower" in
        *accounting*|*finance*|*invoice*|*permission*|*access-control*|*accesscontrol*|*auth*|*security*|*safe-t*) exit 1 ;;
    esac
    case "$path" in
        resources/css/*.css|resources/js/*.js|resources/views/*.blade.php|app/Filament/*.php) ;;
        *) printf 'AUTOMATION_SCOPE=REQUIRES_EXPLICIT_APPROVAL\n' >&2; exit 1 ;;
    esac
    count=$((count + 1))
done < "$list"
(( count > 0 ))
printf 'AUTOMATION_SCOPE=ELIGIBLE_FOR_REVIEW\n'
