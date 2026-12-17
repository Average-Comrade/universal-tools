#!/usr/bin/env bash
# Count extra copies of identical files on one filesystem.
set -euo pipefail
export LC_ALL=C

case ${1:-} in
    -h|--help) echo "Usage: ${0##*/} DIRECTORY"; exit 0 ;;
    --) shift ;;
esac
if [[ $# != 1 || -z ${1:-} ]]; then
    echo "Usage: ${0##*/} DIRECTORY" >&2
    exit 2
fi

launch=$(pwd -P)
dir=$1
[[ $dir == /* ]] || dir=./$dir
cd -P -- "$dir"
name=${PWD##*/}
report=${launch%/}/${name:-root}.txt
if [[ -e $report || -L $report ]]; then
    echo "Report already exists: $report" >&2
    exit 1
fi

progress() {
    [[ -t 2 ]] || return 0
    local percent=$1 bar='####################'
    printf '\rChecking files [%-20s] %3d%%' "${bar:0:percent/5}" "$percent" >&2
}

hash_batch() {
    local row i
    # A missing or unreadable file produces no digest. Match by path so
    # skipping one never assigns its size to the next successful hash.
    { sha256sum --binary --zero -- "${paths[@]}" 2>/dev/null || [[ $? == 1 ]]; } |
    {
        IFS= read -r -d '' row || row=''
        for i in "${!paths[@]}"; do
            if [[ ${row:66} == "${paths[i]}" ]]; then
                printf '%s %s\n' "${row:0:64}" "${sizes[i]}"
                IFS= read -r -d '' row || row=''
            elif [[ -f ${paths[i]} && -r ${paths[i]} ]]; then
                printf 'Could not hash %q.\n' "${paths[i]}" >&2
                return 1
            fi
        done
        [[ -z $row ]]
    }
}

check_files() {
    local marker total row size key path last_key='' last_size='' first=''
    local done_count=0 percent=0
    local -a paths=() sizes=()
    IFS=$'\t' read -r -d '' marker total
    [[ $marker == -1 ]] || return 1
    progress 0
    while IFS= read -r -d '' row; do
        if (( done_count * 100 >= (percent + 1) * total )); then
            percent=$((done_count * 100 / total))
            progress "$percent"
        fi
        done_count=$((done_count + 1))
        size=${row%%$'\t'*}
        row=${row#*$'\t'}
        key=${row%%$'\t'*}
        path=${row#*$'\t'}
        [[ $key != "$last_key" ]] || continue  # Same hard-linked file.
        last_key=$key

        # Only hash files whose size occurs at least twice.
        if [[ $size != "$last_size" ]]; then
            last_size=$size
            first=$path
            continue
        fi
        if [[ -n $first ]]; then
            paths+=("$first")
            sizes+=("$size")
            first=''
        fi
        paths+=("$path")
        sizes+=("$size")
        if (( ${#paths[@]} >= 32 || size >= 67108864 )); then
            hash_batch || return 1
            paths=()
            sizes=()
        fi
    done
    if [[ -n ${paths[0]:-} ]]; then hash_batch || return 1; fi
    (( done_count == total )) || return 1
    progress 100
    if [[ -t 2 ]]; then printf '\n' >&2; fi
}

if [[ -t 2 ]]; then echo 'Indexing files...' >&2; fi
# Sort the file count first (-1), so progress needs only one directory walk.
totals=$(
    find -P . -xdev -ignore_readdir_race \
        -type d \( ! -readable -o ! -executable \) -prune -o \
        -type f -readable -printf '%s\t%D:%i\t%p\0' |
    awk 'BEGIN { RS=ORS="\0" } { print } END { print "-1\t" NR }' |
    sort -z -t $'\t' -k1,1n -k2,2 |
    check_files | sort |
    awk '$0 == prev { copies++; bytes += $2 } { prev = $0 }
         END { printf "%d %.0f\n", copies, bytes }'
)
read -r copies bytes <<< "$totals"
human=$(numfmt --to=iec-i --suffix=B -- "$bytes")
set -o noclobber
printf 'Extra copies: %s\nRedundant space: %s (%s bytes)\n' "$copies" "$human" "$bytes" > "$report"
printf 'Report saved to %s\n' "$report"
