#!/usr/bin/env bash
set -euo pipefail

if (( $# != 2 )); then
    printf 'Usage: %s RUN_DIRECTORY SITE_ROOT\n' "${0##*/}" >&2
    exit 2
fi

tools=$(dirname -- "$(realpath -e -- "${BASH_SOURCE[0]}")")
source "$tools/duplicate_checkpoint.sh"
dedup_step_require "$1/04-keeper-plan.tsv" 04-plan-keepers.sh
dedup_step_open "$1"
dedup_step_site "$2"

output=$step_run/05a-preview-hashes.tsv
checkpoint_step "$output" php "$tools/bitrix_merge_duplicates.php" hash-preview \
    "$step_site" "$step_run/03-lookup-ids.tsv"
awk -F '\t' 'NR>1 {count[$1]++} END {for (status in count) print count[status], status}' "$output"
printf 'Hash preview saved to %s\n' "$output"
