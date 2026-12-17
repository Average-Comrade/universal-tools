#!/usr/bin/env bash
# Count extra copies of identical files on one filesystem.
set -euo pipefail
export LC_ALL=C

case ${1:-} in
    -h|--help)
        printf 'Usage: %s DIRECTORY\n' "${0##*/}"
        printf 'Reports, saved hashes, and temporary sort files are stored beside this script.\n'
        printf 'Rerun with the same target directory to reuse completed hashes after an interruption.\n'
        exit 0
        ;;
    --) shift ;;
esac
if [[ $# != 1 || -z ${1:-} ]]; then
    echo "Usage: ${0##*/} DIRECTORY" >&2
    exit 2
fi

script_path=$(realpath -e -- "${BASH_SOURCE[0]}")
script_directory=${script_path%/*}
dir=$1
[[ $dir == /* ]] || dir=./$dir
cd -P -- "$dir"
name=${PWD##*/}
report_base=$script_directory/${name:-root}
report=$report_base.txt
top_report=$report_base.top100.tsv
for output in "$report" "$top_report"; do
    if [[ -e $output || -L $output ]]; then
        printf 'Report already exists: %s\n' "$output" >&2
        exit 1
    fi
done

prepare_work_directory() {
    local directory=$1
    if [[ ! -e $directory && ! -L $directory ]]; then
        (umask 077; mkdir -- "$directory") || [[ -d $directory ]] || return 1
    fi
    if [[ ! -d $directory || -L $directory || ! -O $directory || ! -w $directory || ! -x $directory ]]; then
        printf 'Cannot use work directory: %s\n' "$directory" >&2
        return 1
    fi
}

# Keep checkpoints separate for targets with the same basename.
target_hash=$(printf '%s' "$PWD" | sha256sum)
checkpoint=$script_directory/.duplicate-scan-${target_hash%% *}
sort_scratch=$script_directory/.sort-tmp
prepare_work_directory "$checkpoint"
prepare_work_directory "$sort_scratch"
exec {checkpoint_lock}< "$checkpoint"
if ! flock -n "$checkpoint_lock"; then
    printf 'Could not lock checkpoint: %s\n' "$checkpoint" >&2
    exit 1
fi
journal=$checkpoint/hashes.tsv
if [[ -L $journal || ( -e $journal && ( ! -f $journal || ! -O $journal ) ) ]]; then
    printf 'Cannot use checkpoint file: %s\n' "$journal" >&2
    exit 1
fi
exec {checkpoint_fd}>> "$journal"

progress() {
    [[ -t 2 ]] || return 0
    local percent=$1 bar='####################'
    printf '\rChecking files [%-20s] %3d%%' "${bar:0:percent/5}" "$percent" >&2
}

hash_batch() {
    local row i digest
    # A missing or unreadable file produces no digest. Match by path so
    # skipping one never assigns its size to the next successful hash.
    { stdbuf -o0 sha256sum --binary --zero -- "${paths[@]}" 2>/dev/null || [[ $? == 1 ]]; } |
    {
        IFS= read -r -d '' row || row=''
        for i in "${!paths[@]}"; do
            if [[ ${row:66} == "${paths[i]}" ]]; then
                digest=${row:0:64}
                # The leading newline separates this record from any interrupted write.
                printf '\n%s\t%s\t%s\t%s\n' "${sizes[i]}" "${keys[i]}" "${timestamps[i]}" "$digest" >&"$checkpoint_fd" || return 1
                printf '%s\t%s\t%q\n' "$digest" "${sizes[i]}" "${paths[i]}"
                IFS= read -r -d '' row || row=''
            elif [[ -f ${paths[i]} && -r ${paths[i]} ]]; then
                printf 'Could not hash %q.\n' "${paths[i]}" >&2
                return 1
            fi
        done
        [[ -z $row ]]
    }
}

queue_file() {
    local size=$1 path=$2 key=$3 timestamp=$4 digest=$5
    if [[ -n $digest ]]; then
        if [[ -f $path && ! -L $path && -r $path ]]; then
            reused=$((reused + 1))
            printf '%s\t%s\t%q\n' "$digest" "$size" "$path"
        fi
        return 0
    fi

    paths+=("$path")
    sizes+=("$size")
    keys+=("$key")
    timestamps+=("$timestamp")
    if (( ${#paths[@]} >= 32 || size >= 67108864 )); then
        hash_batch || return 1
        paths=()
        sizes=()
        keys=()
        timestamps=()
    fi
}

check_files() {
    local marker total row size key timestamp kind path digest
    local last_key='' last_size='' cached_identity='' cached_digest=''
    local done_count=0 percent=0 reused=0
    local -a paths=() sizes=() keys=() timestamps=() first_file=()
    IFS=$'\t' read -r -d '' marker total
    [[ $marker == -1 ]] || return 1
    progress 0
    while IFS= read -r -d '' row; do
        size=${row%%$'\t'*}
        row=${row#*$'\t'}
        key=${row%%$'\t'*}
        row=${row#*$'\t'}
        timestamp=${row%%$'\t'*}
        row=${row#*$'\t'}
        kind=${row%%$'\t'*}
        path=${row#*$'\t'}
        if [[ $kind == cache ]]; then
            cached_identity=$size/$key/$timestamp
            cached_digest=$path
            continue
        fi

        if (( done_count * 100 >= (percent + 1) * total )); then
            percent=$((done_count * 100 / total))
            progress "$percent"
        fi
        done_count=$((done_count + 1))
        [[ $key != "$last_key" ]] || continue  # Same hard-linked file.
        last_key=$key
        digest=''
        if [[ $cached_identity == "$size/$key/$timestamp" ]]; then
            digest=$cached_digest
        fi

        # Only hash files whose size occurs at least twice.
        if [[ $size != "$last_size" ]]; then
            last_size=$size
            first_file=("$path" "$key" "$timestamp" "$digest")
            continue
        fi
        if [[ -n ${first_file[0]:-} ]]; then
            queue_file "$size" "${first_file[@]}" || return 1
            first_file=()
        fi
        queue_file "$size" "$path" "$key" "$timestamp" "$digest" || return 1
    done
    if [[ -n ${paths[0]:-} ]]; then hash_batch || return 1; fi
    (( done_count == total )) || return 1
    progress 100
    if [[ -t 2 ]]; then
        printf '\n' >&2
        if (( reused > 0 )); then
            printf 'Reused %d saved hashes.\n' "$reused" >&2
        fi
    fi
}

if [[ -t 2 ]]; then echo 'Indexing files...' >&2; fi
# Sort the count first, then put saved hashes immediately before matching files.
results=$(
    {
        awk -F '\t' '
            NF == 4 && $1 ~ /^[0-9]+$/ && $2 ~ /^[0-9]+:[0-9]+$/ &&
            $3 ~ /^-?[0-9]+\.[0-9]+:-?[0-9]+\.[0-9]+$/ &&
            length($4) == 64 && $4 ~ /^[0-9a-f]+$/ {
                printf "%s\t%s\t%s\tcache\t%s%c", $1, $2, $3, $4, 0
            }
        ' "$journal" &&
        find -P . -xdev -ignore_readdir_race \
            -type d \( -samefile "$checkpoint" -o -samefile "$sort_scratch" -o ! -readable -o ! -executable \) -prune -o \
            -type f -readable -printf '%s\t%D:%i\t%T@:%C@\tfile\t%p\0' |
        awk 'BEGIN { RS=ORS="\0" } { print } END { print "-1\t" NR }'
    } |
    sort -T "$sort_scratch" -z -t $'\t' -k1,1n -k2,2 -k3,3 -k4,4 |
    check_files | sort -T "$sort_scratch" |
    awk -F '\t' '
        function finish_group( redundant) {
            if (count < 2) return
            redundant = (count - 1) * size
            extra_copies += count - 1
            extra_bytes += redundant
            printf "%.0f\t%.0f\t%s\t%s\t%s\n", count, redundant, size, hash, path
        }

        $1 != hash || $2 != size {
            finish_group()
            hash = $1
            size = $2
            path = $3
            count = 0
        }
        { count++ }
        END {
            finish_group()
            # Zero is reserved for the totals row. All duplicate groups have at least two files.
            printf "0\t%.0f\t%.0f\n", extra_copies, extra_bytes
        }
    ' |
    sort -T "$sort_scratch" -t $'\t' -k1,1nr -k2,2nr -k4,4 |
    awk -F '\t' 'NR <= 100 || $1 == 0'
)
# The totals row sorts last. Everything above it belongs in the top-100 report.
IFS=$'\t' read -r totals_marker copies bytes <<< "${results##*$'\n'}"
[[ $totals_marker == 0 ]]
human=$(numfmt --to=iec-i --suffix=B -- "$bytes")
set -o noclobber
printf 'Extra copies: %s\nRedundant space: %s (%s bytes)\n' "$copies" "$human" "$bytes" > "$report"
{
    printf 'Copies\tRedundant bytes\tBytes per file\tSHA-256\tExample path (relative, shell-escaped)\n'
    if [[ $results == *$'\n'* ]]; then
        printf '%s\n' "${results%$'\n'*}"
    fi
} > "$top_report"
printf 'Report saved to %s\n' "$report"
printf 'Top 100 saved to %s\n' "$top_report"
