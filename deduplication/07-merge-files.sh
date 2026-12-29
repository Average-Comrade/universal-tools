#!/usr/bin/env bash
set -euo pipefail

if (( $# != 3 )); then
    printf 'Usage: %s RUN_DIRECTORY SITE_ROOT APPROVED_PLAN.tsv\n' "${0##*/}" >&2
    exit 2
fi

tools=$(dirname -- "$(realpath -e -- "${BASH_SOURCE[0]}")")
source "$tools/duplicate_checkpoint.sh"
dedup_step_require "$1/.06-checked-approval" 06-check-plan.sh
dedup_step_open "$1"
dedup_step_site "$2"
dedup_step_approval "$3"
if [[ $(< "$step_run/.06-checked-approval") != "$step_approval_hash" ]]; then
    printf 'The approved plan changed. Run 06-check-plan.sh again.\n' >&2
    exit 1
fi

plan=$step_run/07-approved-plan.tsv
log=$step_run/07-merge-files.log
checkpoint_step "$plan" cat -- "$step_approval"
if [[ $(sha256sum < "$plan") != "$step_approval_hash" ]]; then
    printf 'This merge checkpoint already has a different approved plan.\n' >&2
    exit 1
fi
mkdir -p -- "$step_run/07-recovery"
if checkpoint_step "$log" php "$tools/bitrix_merge_duplicates.php" apply-test \
    "$step_site" "$plan" "$step_run/07-recovery"; then
    cat -- "$log"
else
    cat -- "$log.partial" >&2
    exit 1
fi
