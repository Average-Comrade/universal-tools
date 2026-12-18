#!/usr/bin/env bash
# List the N largest regular files in a directory tree (default: 20).
set -euo pipefail
export LC_ALL=C

usage() {
    printf 'Usage: %s DIRECTORY [COUNT]\n' "${0##*/}"
}

if [[ $# == 1 && ( $1 == -h || $1 == --help ) ]]; then
    usage
    exit 0
fi
if [[ $# -lt 1 || $# -gt 2 ]]; then
    usage >&2
    exit 2
fi
limit=${2-20}
if [[ ! $limit =~ ^[1-9][0-9]*$ ]]; then
    printf 'COUNT must be a positive whole number.\n' >&2
    exit 2
fi

directory=$(realpath -e -- "$1")
if [[ ! -d $directory ]]; then
    printf 'Expected a directory: %s\n' "$directory" >&2
    exit 1
fi

# Keep a sorted list of just the largest entries seen so far.
find -P "$directory" -ignore_readdir_race -type f -printf '%s\t%p\0' |
    awk -v limit="$limit" '
        BEGIN { RS = ORS = "\0" }
        {
            size = substr($0, 1, index($0, "\t") - 1) + 0
            if (count == limit && size <= sizes[count]) next
            if (count < limit) count++
            i = count
            while (i > 1 && size > sizes[i - 1]) {
                sizes[i] = sizes[i - 1]
                records[i] = records[i - 1]
                i--
            }
            sizes[i] = size
            records[i] = $0
        }
        END { for (i = 1; i <= count; i++) print records[i] }
    ' |
    numfmt --zero-terminated --delimiter=$'\t' --field=1 --to=iec-i --suffix=B |
    while IFS= read -r -d '' record; do
        printf '%9s  %q\n' "${record%%$'\t'*}" "${record#*$'\t'}"
    done
