#!/usr/bin/env bash
set -euo pipefail

if (( $# != 3 )); then
    printf 'Usage: %s RUN_DIRECTORY SITE_ROOT APPROVED_PLAN.tsv\n' "${0##*/}" >&2
    exit 2
fi

tools=$(dirname -- "$(realpath -e -- "${BASH_SOURCE[0]}")")
source "$tools/duplicate_checkpoint.sh"
dedup_step_require "$1/04-keeper-plan.tsv" 04-plan-keepers.sh
dedup_step_open "$1"
dedup_step_site "$2"
dedup_step_approval "$3"

log=$(mktemp -- "$step_run/.06-check.XXXXXX")
if php "$tools/bitrix_merge_duplicates.php" check-test "$step_site" "$step_approval" > "$log" 2>&1; then
    if [[ $(sha256sum < "$step_approval") != "$step_approval_hash" ]]; then
        mv -T -- "$log" "$step_run/06-check-failed.log"
        printf 'The approval file changed during the check. Run the check again.\n' >&2
        exit 1
    fi
    mv -T -- "$log" "$step_run/06-check-plan.log"
    marker=$(mktemp -- "$step_run/.06-check-hash.XXXXXX")
    printf '%s\n' "$step_approval_hash" > "$marker"
    mv -T -- "$marker" "$step_run/.06-checked-approval"
    cat -- "$step_run/06-check-plan.log"
else
    mv -T -- "$log" "$step_run/06-check-failed.log"
    cat -- "$step_run/06-check-failed.log" >&2
    exit 1
fi
