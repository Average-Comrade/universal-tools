#!/usr/bin/env bash
# Summarize the duplicate scan's saved hashes without reading the uploaded files.
set -euo pipefail
export LC_ALL=C

usage() {
    printf 'Usage: %s DIRECTORY\n' "${0##*/}"
    printf 'Write a preliminary report from the duplicate scan checkpoint beside this script.\n'
}

case "${1:-}" in
    -h|--help) usage; exit 0 ;;
    --) shift ;;
esac
if [[ $# != 1 || -z ${1:-} ]]; then
    usage >&2
    exit 2
fi

script_path=$(realpath -e -- "${BASH_SOURCE[0]}")
script_directory=${script_path%/*}
target=$(realpath -e -- "$1")
if [[ ! -d $target ]]; then
    printf 'Expected a directory: %s\n' "$target" >&2
    exit 1
fi

# Use the same checkpoint name as duplicate_file_counts.sh.
target_hash=$(printf '%s' "$target" | sha256sum)
journal=$script_directory/.duplicate-scan-${target_hash%% *}/hashes.tsv
if [[ ! -f $journal || -L $journal || ! -r $journal ]]; then
    printf 'No readable duplicate checkpoint at %s\n' "$journal" >&2
    exit 1
fi

sort_scratch=$script_directory/.sort-tmp
if [[ ! -e $sort_scratch && ! -L $sort_scratch ]]; then
    (umask 077; mkdir -- "$sort_scratch") || [[ -d $sort_scratch ]]
fi
if [[ ! -d $sort_scratch || -L $sort_scratch || ! -O $sort_scratch || ! -w $sort_scratch || ! -x $sort_scratch ]]; then
    printf 'Cannot use scratch directory: %s\n' "$sort_scratch" >&2
    exit 1
fi
sort_options=(-T "$sort_scratch" -S 64M --parallel=1 -t $'\t')

# Read a fixed prefix so an active scan can keep appending while we summarize.
journal_size=$(stat -c '%s' -- "$journal")
snapshot_time=$(date -Is)
results=$(
    head -c "$journal_size" -- "$journal" |
    awk -F '\t' '
        NF == 4 && $1 ~ /^[0-9]+$/ && $2 ~ /^[0-9]+:[0-9]+$/ &&
        $3 ~ /^-?[0-9]+\.[0-9]+:-?[0-9]+\.[0-9]+$/ &&
        length($4) == 64 && $4 ~ /^[0-9a-f]+$/
    ' |
    sort "${sort_options[@]}" --stable -k2,2 |
    awk -F '\t' '
        # Keep the last complete hash per device/inode in journal order.
        $2 != inode {
            if (inode != "") print record
            inode = $2
        }
        { record = $1 "\t" $4 }
        END { if (inode != "") print record }
    ' |
    sort "${sort_options[@]}" -k1,1 -k2,2 |
    awk -F '\t' '
        function finish_group( redundant) {
            if (count < 2) return
            redundant = (count - 1) * size
            extra_copies += count - 1
            extra_bytes += redundant
            printf "%.0f\t%.0f\t%s\t%s\n", count, redundant, size, digest
        }
        $0 != previous {
            finish_group()
            size = $1
            digest = $2
            previous = $0
            count = 0
        }
        { count++ }
        END {
            finish_group()
            printf "0\t%.0f\t%.0f\t%.0f\n", NR, extra_copies, extra_bytes
        }
    ' |
    sort "${sort_options[@]}" -k1,1nr -k2,2nr -k4,4 |
    awk -F '\t' 'NR <= 100 || $1 == 0'
)

# The reserved zero row sorts after all real duplicate groups.
IFS=$'\t' read -r totals_marker files copies bytes <<< "${results##*$'\n'}"
[[ $totals_marker == 0 ]]
human=$(numfmt --to=iec-i --suffix=B -- "$bytes")
name=${target##*/}
report=$(mktemp --suffix=.txt -- "$script_directory/${name:-root}.preliminary.XXXXXX")
{
    printf 'Preliminary duplicate report for %q\n' "$target"
    printf 'Checkpoint snapshot: %s\n' "$snapshot_time"
    printf 'Distinct files with saved hashes: %s\n' "$files"
    printf 'Extra copies in checkpoint: %s\n' "$copies"
    printf 'Redundant space in checkpoint: %s (%s bytes)\n' "$human" "$bytes"
    printf '\nThe checkpoint can include files changed or removed since an earlier scan.\n'
    printf 'File paths are unavailable in the checkpoint.\n'
    if [[ $results == *$'\n'* ]]; then
        printf '\nTop 100 duplicate groups by copy count\n'
        printf 'Copies\tRedundant bytes\tBytes per file\tSHA-256\n'
        printf '%s\n' "${results%$'\n'*}"
    fi
} > "$report"
printf 'Preliminary report saved to %s\n' "$report"
