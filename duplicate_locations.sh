#!/usr/bin/env bash
# Find 20 current paths from one group in the duplicate scan's saved checkpoint.
set -euo pipefail
export LC_ALL=C

usage() {
    printf 'Usage: %s DIRECTORY\n' "${0##*/}"
    printf 'Run beside duplicate_file_counts.sh with the original scan directory. Empty files are skipped.\n'
}

if [[ $# == 1 && ( $1 == -h || $1 == --help ) ]]; then
    usage
    exit 0
fi
if [[ $# != 1 || -z $1 ]]; then
    usage >&2
    exit 2
fi

script_path=$(realpath -e -- "${BASH_SOURCE[0]}")
script_directory=${script_path%/*}
directory=$1
[[ $directory == /* ]] || directory=./$directory
cd -P -- "$directory"
target=$PWD
target_hash=$(printf '%s' "$target" | sha256sum)
checkpoint=$script_directory/.duplicate-scan-${target_hash%% *}
journal=$checkpoint/hashes.tsv
if [[ -L $checkpoint || ! -f $journal || -L $journal || ! -r $journal ]]; then
    printf 'No readable duplicate checkpoint at %s\n' "$journal" >&2
    exit 1
fi

scratch=$script_directory/.sort-tmp
if [[ ! -e $scratch && ! -L $scratch ]]; then
    (umask 077; mkdir -- "$scratch") || [[ -d $scratch ]]
fi
if [[ ! -d $scratch || -L $scratch || ! -O $scratch || ! -w $scratch || ! -x $scratch ]]; then
    printf 'Cannot use scratch directory: %s. Run as the scan user.\n' "$scratch" >&2
    exit 1
fi

work=$(mktemp -d -- "$scratch/duplicate-locations.XXXXXX")
walker_pid=''
reader_pid=''
cleanup() {
    if [[ -n $walker_pid ]]; then
        kill "$walker_pid" 2>/dev/null || true
        wait "$walker_pid" 2>/dev/null || true
    fi
    if [[ -n $reader_pid ]]; then
        kill "$reader_pid" 2>/dev/null || true
        wait "$reader_pid" 2>/dev/null || true
    fi
    rm -f -- "$work/records" "$work/groups"
    rmdir -- "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

location_count=20
batch_limit=8192
sort_options=(-T "$work" -S 64M --parallel=1 -t $'\t')
journal_size=$(stat -c '%s' -- "$journal")

# Keep the latest complete record per inode, skipping empty files before grouping.
head -c "$journal_size" -- "$journal" |
    awk -F '\t' '
        NF == 4 && $1 ~ /^[0-9]+$/ && $2 ~ /^[0-9]+:[0-9]+$/ &&
        $3 ~ /^-?[0-9]+\.[0-9]+:-?[0-9]+\.[0-9]+$/ &&
        length($4) == 64 && $4 ~ /^[0-9a-f]+$/
    ' |
    sort "${sort_options[@]}" --stable -k2,2 |
    awk -F '\t' '
        function emit_file() {
            if (inode != "" && size > 0) print record
        }
        $2 != inode {
            emit_file()
            inode = $2
        }
        {
            size = $1
            record = $1 "\t" $4 "\t" $2 "\t" $3
        }
        END { emit_file() }
    ' |
    sort "${sort_options[@]}" -k1,1 -k2,2 > "$work/records"

# Record the byte range for each eligible group, largest copy count first.
awk -F '\t' -v minimum="$location_count" '
    function finish_group() {
        if (count >= minimum) {
            printf "%d\t%s\t%s\t%.0f\t%.0f\n", count, size, digest, start, offset - start
        }
    }
    NR == 1 || $1 != size || $2 != digest {
        finish_group()
        size = $1
        digest = $2
        start = offset
        count = 0
    }
    { count++; offset += length($0) + 1 }
    END { finish_group() }
' "$work/records" |
    sort "${sort_options[@]}" -k1,1nr > "$work/groups"

declare -A candidates=()
declare -a paths=()

find_batch() {
    local size=$1 walk_fd row inode timestamps path
    exec {walk_fd}< <(
        exec find -P "$target" -xdev -ignore_readdir_race \
            -type d \( -samefile "$checkpoint" -o -samefile "$scratch" -o ! -readable -o ! -executable \) \
            -prune -o -type f -readable -size "${size}c" -printf '%D:%i\t%T@:%C@\t%p\0'
    )
    walker_pid=$!
    while IFS= read -r -d '' -u "$walk_fd" row; do
        inode=${row%%$'\t'*}
        row=${row#*$'\t'}
        timestamps=${row%%$'\t'*}
        path=${row#*$'\t'}
        if [[ ${candidates[$inode]-} == "$timestamps" ]]; then
            unset 'candidates[$inode]'
            paths+=("$path")
            if (( ${#paths[@]} == location_count )); then
                exec {walk_fd}<&-
                kill "$walker_pid" 2>/dev/null || true
                wait "$walker_pid" 2>/dev/null || true
                walker_pid=''
                return 0
            fi
        fi
    done
    exec {walk_fd}<&-
    if ! wait "$walker_pid"; then
        walker_pid=''
        return 2
    fi
    walker_pid=''
    return 1
}

while IFS=$'\t' read -r count size digest offset length; do
    candidates=()
    paths=()
    found=0
    exec {group_fd}< <(
        exec dd if="$work/records" iflag=skip_bytes,count_bytes \
            skip="$offset" count="$length" bs=64K status=none
    )
    reader_pid=$!
    while IFS=$'\t' read -r -u "$group_fd" record_size record_digest inode timestamps; do
        candidates["$inode"]=$timestamps
        if (( ${#candidates[@]} == batch_limit )); then
            if find_batch "$size"; then
                found=1
                break
            elif [[ $? == 2 ]]; then
                printf 'Could not finish scanning %s\n' "$target" >&2
                exit 1
            fi
            candidates=()
        fi
    done
    exec {group_fd}<&-
    if (( found )); then
        kill "$reader_pid" 2>/dev/null || true
        wait "$reader_pid" 2>/dev/null || true
    else
        wait "$reader_pid"
    fi
    reader_pid=''

    if (( ! found && ${#candidates[@]} > 0 )); then
        if find_batch "$size"; then
            found=1
        elif [[ $? == 2 ]]; then
            printf 'Could not finish scanning %s\n' "$target" >&2
            exit 1
        fi
    fi
    if (( found )); then
        name=${target##*/}
        report=$(mktemp --suffix=.txt -- "$script_directory/${name:-root}.duplicate-locations.XXXXXX")
        {
            printf 'SHA-256: %s\nBytes per file: %s\nLocations: %d\n' "$digest" "$size" "$location_count"
            printf '%q\n' "${paths[@]}"
        } > "$report"
        printf 'Report saved to %s\n' "$report"
        exit 0
    fi
done < "$work/groups"

printf 'No group of %d current files matched the checkpoint.\n' "$location_count" >&2
exit 1
