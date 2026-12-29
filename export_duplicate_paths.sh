#!/usr/bin/env bash
# Export every current duplicate path represented in an existing SHA-256 checkpoint.
set -euo pipefail
export LC_ALL=C

usage() {
    printf 'Usage: %s [OPTIONS] SCANNED_DIRECTORY UPLOAD_DIRECTORY\n' "${0##*/}"
    printf '       %s [OPTIONS] --csv SCANNED_DIRECTORY\n' "${0##*/}"
    printf 'Options: --checkpoint DIRECTORY, --scan-journal FILE, --max-files COUNT, --max-extra-copies COUNT\n'
    printf 'The scan journal defaults to the checkpoint beside this script.\n'
    printf 'CSV mode writes absolute paths for all files in duplicate groups.\n'
    printf 'Limits select whole groups in digest order. --max-files includes the keepers.\n'
}

if [[ $# == 1 && ( $1 == -h || $1 == --help ) ]]; then
    usage
    exit 0
fi
resume_directory=''
journal=''
format=tsv
max_files=0
max_extra=0
while (( $# )); do
    case $1 in
        --checkpoint)
            if [[ -z ${2:-} || -L $2 ]]; then usage >&2; exit 2; fi
            resume_directory=$(realpath -m -- "$2")
            shift 2
            ;;
        --scan-journal)
            if [[ -z ${2:-} || -L $2 || ! -f $2 ]]; then usage >&2; exit 2; fi
            journal=$(realpath -e -- "$2")
            shift 2
            ;;
        --csv)
            format=csv
            shift
            ;;
        --max-files|--max-extra-copies)
            if [[ ! ${2:-} =~ ^[1-9][0-9]{0,8}$ ]]; then
                printf '%s must be a positive integer of up to nine digits.\n' "$1" >&2
                exit 2
            fi
            if [[ $1 == --max-files ]]; then max_files=$2; else max_extra=$2; fi
            shift 2
            ;;
        --) shift; break ;;
        *) break ;;
    esac
done
if [[ ( $format == tsv && $# != 2 ) || ( $format == csv && $# != 1 ) ]]; then
    usage >&2
    exit 2
fi

script_path=$(realpath -e -- "${BASH_SOURCE[0]}")
script_directory=${script_path%/*}
upload=$(realpath -e -- "${2-$1}")
scan_directory=$1
[[ $scan_directory == /* ]] || scan_directory=./$scan_directory
cd -P -- "$scan_directory"
target=$PWD
if [[ ! -d $upload || ( $target != "$upload" && $target != "$upload/"* ) ]]; then
    printf 'The scanned directory must be at or below the upload root.\n' >&2
    exit 1
fi

target_hash=$(printf '%s' "$target" | sha256sum)
checkpoint_name=.duplicate-scan-${target_hash%% *}
journal=${journal:-$script_directory/$checkpoint_name/hashes.tsv}
checkpoint=${journal%/*}
if [[ ${checkpoint##*/} != "$checkpoint_name" || ${journal##*/} != hashes.tsv ]]; then
    printf 'The scan journal must belong to %s (expected %s/hashes.tsv).\n' "$target" "$checkpoint_name" >&2
    exit 1
fi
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

journal_state=$(stat -c '%s:%d:%i:%y:%z' -- "$journal")
journal_size=${journal_state%%:*}
if [[ -n $resume_directory ]]; then
    if [[ $resume_directory == "$script_directory"/.duplicate-scan-* ||
        $resume_directory == "$checkpoint" || $resume_directory == "$checkpoint/"* ]]; then
        printf 'Use an export checkpoint directory outside the original scan checkpoint.\n' >&2
        exit 2
    fi
    source "$script_directory/duplicate_checkpoint.sh"
    input_fields=("$target" "$upload" "$format" "$max_extra" "$journal_state")
    if (( max_files )); then input_fields+=("$max_files"); fi
    input=$(printf '%s\0' "${input_fields[@]}" | sha256sum)
    work=$resume_directory
    checkpoint_open "$work" export-v1 "${input%% *}"
else
    work=$(mktemp -d -- "$scratch/duplicate-paths.XXXXXX")
    cleanup() {
        rm -f -- "$work/paths" "$work/groups" "$work/manifest.$format"
        rmdir -- "$work"
    }
    trap cleanup EXIT
    checkpoint_step() {
        local output=$1
        shift
        "$@" > "$output"
    }
fi
trap 'exit 130' INT
trap 'exit 143' TERM
sort_options=(-T "$work" -S 64M --parallel=1 -t $'\t')

scan_inventory() {
    find -P "$target" -xdev -ignore_readdir_race \
        -type d \( -samefile "$checkpoint" -o -samefile "$scratch" -o -samefile "$work" -o ! -readable -o ! -executable \) \
        -prune -o -type f -readable -size +0c -printf '%D:%i\t%s\t%T@:%C@\tfile\t%p\0'
}

# Join the saved hashes to current file metadata. Paths are NUL-delimited.
collect_paths() {
{
    head -c "$journal_size" -- "$journal" |
    awk -F '\t' '
        NF == 4 && $1 ~ /^[1-9][0-9]*$/ && $2 ~ /^[0-9]+:[0-9]+$/ &&
        $3 ~ /^-?[0-9]+\.[0-9]+:-?[0-9]+\.[0-9]+$/ &&
        length($4) == 64 && $4 ~ /^[0-9a-f]+$/ {
            printf "%s\t%s\t%s\tcache\t%s%c", $2, $1, $3, $4, 0
        }
    ' &&
    if [[ -n $resume_directory ]]; then
        cat -- "$work/inventory"
    else
        scan_inventory
    fi
} |
    sort "${sort_options[@]}" --zero-terminated --stable -k1,1 -k2,2 -k3,3 -k4,4 |
    awk -F '\t' '
        BEGIN { RS = ORS = "\0"; OFS = "\t" }
        {
            identity = $1 OFS $2 OFS $3
            if ($4 == "cache") {
                cached_identity = identity
                digest = $5
            } else if (identity == cached_identity) {
                path = substr($0, length($1) + length($2) + length($3) + length($4) + 5)
                print digest, $2, $1, path
            }
        }
    ' |
    sort "${sort_options[@]}" --zero-terminated -k1,1 -k2,2 -k3,3 || return
if [[ -n $resume_directory && $(stat -c '%s:%d:%i:%y:%z' -- "$journal") != "$journal_state" ]]; then
    printf 'The original scan checkpoint changed during export. Start a new export run.\n' >&2
    return 1
fi
}

# Count distinct inodes. Keep alias paths when the group has actual extra copies.
collect_groups() {
awk -F '\t' -v extra_limit="$max_extra" -v file_limit="$max_files" '
    BEGIN { RS = "\0"; OFS = "\t" }
    function finish_group( extra) {
        extra = copies - 1
        if (extra < 1) return
        if ((extra_limit && selected_extra + extra > extra_limit) ||
            (file_limit && selected_files + copies > file_limit)) {
            omitted++
            return
        }
        print group, copies
        selected_extra += extra
        selected_files += copies
        selected_groups++
    }
    {
        key = $1 OFS $2
        if (key != group) {
            finish_group()
            group = key
            copies = 0
            inode = ""
        }
        if ($3 != inode) {
            copies++
            inode = $3
        }
    }
    END {
        finish_group()
        if (file_limit) {
            printf "File limit %d: selected %d physical files in %d groups, including keepers. Groups left out by the limit: %d.\n",
                file_limit, selected_files, selected_groups, omitted > "/dev/stderr"
        }
    }
' "$work/paths"
}

# CSV preserves paths with quotes and newlines. The TSV path key retains exact bytes.
write_manifest() {
DUPLICATE_UPLOAD_PREFIX=${upload%/}/ DUPLICATE_GROUPS=$work/groups awk -F '\t' -v format="$format" '
    BEGIN {
        RS = "\0"; OFS = "\t"
        prefix = ENVIRON["DUPLICATE_UPLOAD_PREFIX"]
        groups = ENVIRON["DUPLICATE_GROUPS"]
        if (format == "csv") {
            printf "sha256,bytes,physical_copies,path\r\n"
        } else {
            for (i = 1; i < 256; i++) byte[sprintf("%c", i)] = i
            print "sha256", "bytes", "physical_copies", "device_inode", "subdir", "file_name", "path_key"
        }
        advance()
    }
    function advance( row, fields, status) {
        # The group list is newline-delimited.
        RS = "\n"
        status = (getline row < groups)
        RS = "\0"
        if (status < 0) exit 1
        if (status == 0) { group = ""; return }
        split(row, fields, FS)
        group = fields[1] OFS fields[2]
        copies = fields[3]
    }
    function hex(s, i, out) {
        for (i = 1; i <= length(s); i++) out = out sprintf("%02X", byte[substr(s, i, 1)])
        return out
    }
    function display(s, i, c, out) {
        for (i = 1; i <= length(s); i++) {
            c = substr(s, i, 1)
            if (c == "\\") out = out "\\\\"
            else if (byte[c] < 32 || byte[c] == 127) out = out sprintf("\\x%02X", byte[c])
            else out = out c
        }
        return out
    }
    {
        key = $1 OFS $2
        while (group != "" && group < key) advance()
        if (group == "") exit
        if (key != group) next

        path = substr($0, length($1) + length($2) + length($3) + 4)
        if (substr(path, 1, length(prefix)) != prefix) exit 1
        if (format == "csv") {
            gsub(/"/, "\"\"", path)
            printf "%s,%s,%s,\"%s\"\r\n", $1, $2, copies, path
            next
        }

        relative = substr(path, length(prefix) + 1)
        file = relative
        sub(/^.*\//, "", file)
        subdir = relative == file ? "" : substr(relative, 1, length(relative) - length(file) - 1)
        print $1, $2, copies, $3, display(subdir), display(file), hex(subdir) ":" hex(file)
    }
' "$work/paths"
}

if [[ ! -e $work/manifest.$format ]]; then
    if [[ -n $resume_directory && ! -e $work/paths ]]; then
        checkpoint_step "$work/inventory" scan_inventory
    fi
    checkpoint_step "$work/paths" collect_paths
    checkpoint_step "$work/groups" collect_groups
fi
checkpoint_step "$work/manifest.$format" write_manifest
if [[ -n $resume_directory ]]; then
    report=$work/manifest.$format
else
    name=${target##*/}
    report=$(mktemp --suffix=".$format" -- "$script_directory/${name:-root}.duplicate-paths.XXXXXX")
    cat -- "$work/manifest.$format" > "$report"
fi
printf 'Duplicate paths saved to %s\n' "$report"
