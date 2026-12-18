#!/usr/bin/env bash
# Count regular files and report their allocated bytes by MIME type.
set -euo pipefail
export LC_ALL=C

usage() {
    printf 'Usage: %s DIRECTORY\n' "${0##*/}"
    printf 'Show file counts and allocated bytes by MIME type on one filesystem.\n'
    printf 'The report, checkpoint, and temporary sort files are stored beside this script.\n'
    printf 'Rerun with the same target directory to resume an interrupted scan.\n'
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

script_path=$(realpath -e -- "${BASH_SOURCE[0]}")
script_directory=${script_path%/*}
directory=$1
[[ $directory == /* ]] || directory=./$directory
cd -P -- "$directory"
name=${PWD##*/}
report_path=$script_directory/${name:-root}.file_types.txt
if [[ -e $report_path || -L $report_path ]]; then
    printf 'Report already exists: %s\n' "$report_path" >&2
    exit 1
fi

prepare_work_directory() {
    local path=$1
    if [[ ! -e $path && ! -L $path ]]; then
        (umask 077; mkdir -- "$path") || [[ -d $path ]] || return 1
    fi
    if [[ ! -d $path || -L $path || ! -O $path || ! -w $path || ! -x $path ]]; then
        printf 'Cannot use work directory: %s\n' "$path" >&2
        return 1
    fi
}

target_hash=$(printf '%s' "$PWD" | sha256sum)
checkpoint=$script_directory/.file-type-scan-${target_hash%% *}
sort_scratch=$script_directory/.sort-tmp
prepare_work_directory "$checkpoint"
prepare_work_directory "$sort_scratch"
exec {checkpoint_lock}< "$checkpoint"
if ! flock -n "$checkpoint_lock"; then
    printf 'Could not lock checkpoint: %s\n' "$checkpoint" >&2
    exit 1
fi
journal=$checkpoint/types.tsv
if [[ -L $journal || ( -e $journal && ( ! -f $journal || ! -O $journal ) ) ]]; then
    printf 'Cannot use checkpoint file: %s\n' "$journal" >&2
    exit 1
fi
exec {checkpoint_fd}>> "$journal"

mime_pattern='[a-z0-9][a-z0-9.+_-]*/[a-z0-9][a-z0-9.+_-]*'

progress() {
    [[ -t 2 ]] || return 0
    local percent=$1 bar='####################'
    printf '\rChecking file types [%-20s] %3d%%' "${bar:0:percent/5}" "$percent" >&2
}

count_type() {
    local mime=$1 blocks=$2
    bytes_by_type["$mime"]=$(( ${bytes_by_type[$mime]:-0} + blocks * 512 ))
    files_by_type["$mime"]=$(( ${files_by_type[$mime]:-0} + 1 ))
}

available_file() {
    [[ -f $1 && ! -L $1 && -r $1 ]]
}

classify_batch() {
    local detected index mime path
    local -a types=()
    if detected=$(file -E -h -b --mime-type -- "${batch_paths[@]}" 2>/dev/null); then
        mapfile -t types <<< "$detected"
    fi

    for index in "${!batch_paths[@]}"; do
        path=${batch_paths[index]}
        available_file "$path" || continue
        mime=${types[index]:-}
        if (( ${#types[@]} != ${#batch_paths[@]} )) || [[ ! $mime =~ ^$mime_pattern$ ]]; then
            # A vanished or unreadable file can break a whole batch. Retry individually.
            if ! mime=$(file -E -h -b --mime-type -- "$path" 2>/dev/null); then
                available_file "$path" || continue
                printf 'Could not classify %q.\n' "$path" >&2
                return 1
            fi
            if [[ ! $mime =~ ^$mime_pattern$ ]]; then
                printf 'Unexpected MIME type for %q.\n' "$path" >&2
                return 1
            fi
        fi

        # A leading newline separates a new entry from any interrupted write.
        printf '\n%s\t%s\t%s\n' "${batch_keys[index]}" "${batch_metadata[index]}" "$mime" >&"$checkpoint_fd" || return 1
        count_type "$mime" "${batch_blocks[index]}"
    done
    batch_paths=()
    batch_blocks=()
    batch_keys=()
    batch_metadata=()
}

summarize() {
    local -A bytes_by_type=() files_by_type=()
    local -a batch_paths=() batch_blocks=() batch_keys=() batch_metadata=()
    local marker total entry inode metadata kind blocks path mime
    local cached_inode='' cached_metadata='' cached_mime='' last_inode=''
    local done_count=0 percent=0 reused=0

    IFS=$'\t' read -r -d '' marker total
    [[ $marker == -1 ]] || return 1
    progress 0
    while IFS= read -r -d '' entry; do
        inode=${entry%%$'\t'*}
        entry=${entry#*$'\t'}
        metadata=${entry%%$'\t'*}
        entry=${entry#*$'\t'}
        kind=${entry%%$'\t'*}
        entry=${entry#*$'\t'}
        if [[ $kind == cache ]]; then
            cached_inode=$inode
            cached_metadata=$metadata
            cached_mime=$entry
            continue
        fi

        if (( done_count * 100 >= (percent + 1) * total )); then
            percent=$((done_count * 100 / total))
            progress "$percent"
        fi
        done_count=$((done_count + 1))
        blocks=${entry%%$'\t'*}
        path=${entry#*$'\t'}
        [[ $inode != "$last_inode" ]] || continue
        available_file "$path" || continue
        last_inode=$inode

        if [[ $inode == "$cached_inode" && $metadata == "$cached_metadata" ]]; then
            count_type "$cached_mime" "$blocks"
            reused=$((reused + 1))
            continue
        fi

        batch_paths+=("$path")
        batch_blocks+=("$blocks")
        batch_keys+=("$inode")
        batch_metadata+=("$metadata")
        if (( ${#batch_paths[@]} == 32 )); then
            classify_batch || return 1
        fi
    done
    if [[ -n ${batch_paths[0]:-} ]]; then classify_batch || return 1; fi
    (( done_count == total )) || return 1
    progress 100
    if [[ -t 2 ]]; then
        printf '\n' >&2
        if (( reused > 0 )); then
            printf 'Reused %d saved file types.\n' "$reused" >&2
        fi
    fi
    for mime in "${!bytes_by_type[@]}"; do
        printf '%s\t%s\t%s\t%s\n' "${bytes_by_type[$mime]}" "${bytes_by_type[$mime]}" \
            "${files_by_type[$mime]}" "$mime"
    done
}

if [[ -t 2 ]]; then printf 'Indexing files...\n' >&2; fi
# Sort the count first and put each cached classification before its matching file.
if ! report=$(
    {
        awk -F '\t' -v mime_pattern="^$mime_pattern$" '
            NF == 3 && $1 ~ /^[0-9]+:[0-9]+$/ &&
            $2 ~ /^[0-9]+:-?[0-9]+\.[0-9]+:-?[0-9]+\.[0-9]+$/ &&
            $3 ~ mime_pattern {
                printf "%s\t%s\tcache\t%s%c", $1, $2, $3, 0
            }
        ' "$journal" &&
        find -P . -xdev -ignore_readdir_race \
            -type d \( -samefile "$checkpoint" -o -samefile "$sort_scratch" -o ! -readable -o ! -executable \) -prune -o \
            -type f -readable -printf '%D:%i\t%s:%T@:%C@\tfile\t%b\t%p\0' |
        awk 'BEGIN { RS=ORS="\0" } { print } END { print "-1\t" NR }'
    } |
    sort -T "$sort_scratch" -z -t $'\t' -k1,1 -k2,2 -k3,3 |
    summarize | sort -T "$sort_scratch" -t $'\t' -k1,1nr -k4,4 |
    numfmt --delimiter=$'\t' --field=2 --to=iec-i --suffix=B
); then
    printf 'File type scan failed for %s.\n' "$PWD" >&2
    exit 1
fi

print_report() {
    local bytes size count mime
    if [[ -z $report ]]; then
        printf 'No regular files found.\n'
        return
    fi
    printf '%-30s %10s %17s %10s\n' 'MIME type' 'Files' 'Allocated bytes' 'Size'
    while IFS=$'\t' read -r bytes size count mime; do
        printf '%-30s %10s %17s %10s\n' "$mime" "$count" "$bytes" "$size"
    done <<< "$report"
}

(set -o noclobber; print_report > "$report_path")
print_report
printf 'Report saved to %s\n' "$report_path" >&2
