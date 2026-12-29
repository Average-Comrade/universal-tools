#!/usr/bin/env bash
set -euo pipefail

if (( $# < 2 )); then
    printf 'Usage: %s RUN_DIRECTORY UPLOAD_DIRECTORY [--max-files COUNT] [--scan-journal FILE]\n' "${0##*/}" >&2
    exit 2
fi

tools=$(dirname -- "$(realpath -e -- "${BASH_SOURCE[0]}")")
source "$tools/duplicate_checkpoint.sh"
upload=$(realpath -e -- "$2")
scan_key=$(printf '%s' "$upload" | sha256sum)
scan_name=.duplicate-scan-${scan_key%% *}
limit=()
journal=''
run=$1
shift 2
while (( $# )); do
    case $1 in
        --max-files)
            [[ ${2:-} =~ ^[1-9][0-9]{0,8}$ ]] || { printf '--max-files expects a positive integer.\n' >&2; exit 2; }
            limit=(--max-files "$2")
            shift 2
            ;;
        --scan-journal)
            [[ -f ${2:-} ]] || { printf '--scan-journal expects a readable hashes.tsv file.\n' >&2; exit 2; }
            journal=$(realpath -e -- "$2")
            shift 2
            ;;
        *) printf 'Unknown export option: %s\n' "$1" >&2; exit 2 ;;
    esac
done

if [[ -z $journal ]]; then
    for parent in "$tools" "${upload%/*}"; do
        candidate=$parent/$scan_name/hashes.tsv
        if [[ -f $candidate && ! -L $candidate && -r $candidate ]]; then
            journal=$candidate
            break
        fi
    done
fi
if [[ -z $journal ]]; then
    printf 'No saved scan for %s. Pass --scan-journal with the original hashes.tsv path.\n' "$upload" >&2
    exit 1
fi

dedup_step_open "$run"
printf 'Using scan journal %s\n' "$journal"
bash "$tools/export_duplicate_paths.sh" --checkpoint "$step_run/.02-export" \
    --scan-journal "$journal" "${limit[@]}" "$upload" "$upload"
checkpoint_step "$step_run/02-export-paths.tsv" cat -- "$step_run/.02-export/manifest.tsv"
printf 'Paths saved to %s/02-export-paths.tsv\n' "$step_run"
