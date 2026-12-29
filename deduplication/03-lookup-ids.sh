#!/usr/bin/env bash
set -euo pipefail

if (( $# < 2 )); then
    printf 'Usage: %s RUN_DIRECTORY DATABASE [MYSQL_OPTIONS...]\n' "${0##*/}" >&2
    exit 2
fi

tools=$(dirname -- "$(realpath -e -- "${BASH_SOURCE[0]}")")
source "$tools/duplicate_checkpoint.sh"
dedup_step_require "$1/02-export-paths.tsv" 02-export-paths.sh
dedup_step_open "$1"
database=$2
shift 2

bash "$tools/lookup_duplicate_bitrix_ids.sh" --checkpoint "$step_run/.03-lookup" \
    "$database" "$step_run/02-export-paths.tsv" "$@"
checkpoint_step "$step_run/03-lookup-ids.tsv" cat -- "$step_run/.03-lookup/output.tsv"
printf 'IDs saved to %s/03-lookup-ids.tsv\n' "$step_run"
