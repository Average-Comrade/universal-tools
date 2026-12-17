#!/usr/bin/env bash
# Count regular files and report their allocated bytes by MIME type.

set -euo pipefail
export LC_ALL=C

declare -a batch_paths=() batch_blocks=()
declare -A bytes_by_type=() files_by_type=()

usage() {
    printf 'Usage: %s DIRECTORY\n' "${0##*/}"
    printf 'Show file counts and allocated bytes by MIME type on one filesystem.\n'
}

classify_batch() {
    local detected index mime
    local -a types

    if ! detected=$(file -E -h -b --mime-type -- "${batch_paths[@]}"); then
        return 1
    fi
    mapfile -t types <<< "$detected"
    if (( ${#types[@]} != ${#batch_paths[@]} )); then
        printf 'file returned an unexpected number of MIME types.\n' >&2
        return 1
    fi

    for index in "${!types[@]}"; do
        mime=${types[index]}
        if [[ $mime != ?*/?* ]]; then
            printf 'Unexpected MIME type for %q.\n' "${batch_paths[index]}" >&2
            return 1
        fi
        bytes_by_type["$mime"]=$(( ${bytes_by_type[$mime]:-0} + batch_blocks[index] * 512 ))
        files_by_type["$mime"]=$(( ${files_by_type[$mime]:-0} + 1 ))
    done
    batch_paths=()
    batch_blocks=()
}

summarize() {
    local -A seen_links=()
    local entry file_blocks link_count inode mime

    while IFS= read -r -d '' entry; do
        IFS=' ' read -r file_blocks link_count inode <<< "${entry%%$'\t'*}"
        if (( link_count > 1 )); then
            if [[ ${seen_links[$inode]+seen} ]]; then
                continue
            fi
            seen_links["$inode"]=1
        fi

        batch_paths+=("${entry#*$'\t'}")
        batch_blocks+=("$file_blocks")
        if (( ${#batch_paths[@]} == 32 )); then
            classify_batch || return 1
        fi
    done

    if [[ ${batch_paths[0]+pending} ]]; then
        classify_batch || return 1
    fi
    for mime in "${!bytes_by_type[@]}"; do
        printf '%s\t%s\t%s\t%s\n' "${bytes_by_type[$mime]}" "${bytes_by_type[$mime]}" \
            "${files_by_type[$mime]}" "$mime"
    done
}

case "${1:-}" in
    -h|--help) usage; exit 0 ;;
    --) shift ;;
esac
if [[ $# != 1 || -z ${1:-} ]]; then
    usage >&2
    exit 2
fi
if ! command -v file >/dev/null; then
    printf 'This script requires the file command for MIME detection.\n' >&2
    exit 1
fi

directory=$1
if [[ $directory != /* ]]; then
    directory=./$directory
fi
cd -P -- "$directory"

if ! report=$(find -P . -xdev -type f -printf '%b %n %D:%i\t%p\0' |
    summarize | sort -t $'\t' -k1,1nr -k4,4 |
    numfmt --delimiter=$'\t' --field=2 --to=iec-i --suffix=B); then
    printf 'File type scan failed for %s.\n' "$PWD" >&2
    exit 1
fi

if [[ -z $report ]]; then
    printf 'No regular files found.\n'
    exit 0
fi

printf '%-30s %10s %17s %10s\n' 'MIME type' 'Files' 'Allocated bytes' 'Size'
while IFS=$'\t' read -r bytes size count mime; do
    printf '%-30s %10s %17s %10s\n' "$mime" "$count" "$bytes" "$size"
done <<< "$report"
