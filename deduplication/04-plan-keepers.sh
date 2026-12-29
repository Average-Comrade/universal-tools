#!/usr/bin/env bash
set -euo pipefail

if (( $# != 2 )); then
    printf 'Usage: %s RUN_DIRECTORY SITE_ROOT\n' "${0##*/}" >&2
    exit 2
fi

tools=$(dirname -- "$(realpath -e -- "${BASH_SOURCE[0]}")")
source "$tools/duplicate_checkpoint.sh"
dedup_step_require "$1/03-lookup-ids.tsv" 03-lookup-ids.php
dedup_step_open "$1"
dedup_step_site "$2"

output=$step_run/04-keeper-plan.tsv
if [[ -f $step_run/05b-registered-hashes.tsv ]]; then
    output=$step_run/04-keeper-plan-after-hashes.tsv
fi
checkpoint_step "$output" php "$tools/bitrix_merge_duplicates.php" plan \
    "$step_site" "$step_run/03-lookup-ids.tsv"
awk -F '\t' 'NR>1 { count[$1 " | " $10]++ } END {for (row in count) print count[row], row}' "$output"
printf 'Keeper plan saved to %s\n' "$output"
