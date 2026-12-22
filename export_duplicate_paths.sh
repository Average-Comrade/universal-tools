#!/usr/bin/env bash
# Export every current duplicate path represented in an existing SHA-256 checkpoint.
set -euo pipefail
export LC_ALL=C

usage() {
    printf 'Usage: %s SCANNED_DIRECTORY UPLOAD_DIRECTORY\n' "${0##*/}"
    printf '       %s --csv SCANNED_DIRECTORY\n' "${0##*/}"
    printf 'Run beside duplicate_file_counts.sh with the original scan directory and its upload root.\n'
    printf 'CSV mode writes absolute paths for all files in duplicate groups.\n'
}

if [[ $# == 1 && ( $1 == -h || $1 == --help ) ]]; then
    usage
    exit 0
fi
format=tsv
if [[ ${1:-} == --csv ]]; then
    format=csv
    shift
fi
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

work=$(mktemp -d -- "$scratch/duplicate-paths.XXXXXX")
cleanup() {
    rm -f -- "$work/paths" "$work/groups" "$work/manifest"
    rmdir -- "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
sort_options=(-T "$work" -S 64M --parallel=1 -t $'\t')
journal_size=$(stat -c '%s' -- "$journal")

# Join the saved hashes to current file metadata. Paths are NUL-delimited.
{
    head -c "$journal_size" -- "$journal" |
    awk -F '\t' '
        NF == 4 && $1 ~ /^[1-9][0-9]*$/ && $2 ~ /^[0-9]+:[0-9]+$/ &&
        $3 ~ /^-?[0-9]+\.[0-9]+:-?[0-9]+\.[0-9]+$/ &&
        length($4) == 64 && $4 ~ /^[0-9a-f]+$/ {
            printf "%s\t%s\t%s\tcache\t%s%c", $2, $1, $3, $4, 0
        }
    ' &&
    find -P "$target" -xdev -ignore_readdir_race \
        -type d \( -samefile "$checkpoint" -o -samefile "$scratch" -o ! -readable -o ! -executable \) \
        -prune -o -type f -readable -size +0c -printf '%D:%i\t%s\t%T@:%C@\tfile\t%p\0'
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
    sort "${sort_options[@]}" --zero-terminated -k1,1 -k2,2 -k3,3 > "$work/paths"

# Count distinct inodes. Keep alias paths when the group has actual extra copies.
awk -F '\t' '
    BEGIN { RS = "\0"; OFS = "\t" }
    function finish_group() { if (copies > 1) print group, copies }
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
    END { finish_group() }
' "$work/paths" > "$work/groups"

# CSV preserves paths with quotes and newlines. The TSV path key retains exact bytes.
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
' "$work/paths" > "$work/manifest"

name=${target##*/}
report=$(mktemp --suffix=".$format" -- "$script_directory/${name:-root}.duplicate-paths.XXXXXX")
cat -- "$work/manifest" > "$report"
printf 'Duplicate paths saved to %s\n' "$report"
