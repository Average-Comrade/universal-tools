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
if [[ -e $output || -L $output ]]; then
    if [[ ! -f $output || -L $output || ! -O $output ]]; then
        printf 'Unexpected checkpoint file: %s\n' "$output" >&2
        exit 1
    fi
    printf 'Reusing %s\n' "${output##*/}" >&2
else
    partial=$output.partial
    if [[ -e $partial || -L $partial ]]; then
        if [[ ! -f $partial || -L $partial || ! -O $partial || $(stat -c '%h' -- "$partial") != 1 ]]; then
            printf 'Unexpected partial checkpoint file: %s\n' "$partial" >&2
            exit 1
        fi
    fi
    printf 'Building %s\n' "${output##*/}" >&2
    php "$tools/bitrix_merge_duplicates.php" plan-resume "$step_site" "$step_run/03-lookup-ids.tsv" "$partial"
    mv -T -- "$partial" "$output"
fi
awk -F '\t' 'NR>1 { count[$1 " | " $10]++ } END {for (row in count) print count[row], row}' "$output"
printf 'Keeper plan saved to %s\n' "$output"
