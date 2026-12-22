#!/usr/bin/env bash
# Build a review sheet from the Bitrix duplicate lookup without changing Bitrix.
set -euo pipefail
export LC_ALL=C

usage() {
    printf 'Usage: %s BITRIX_LOOKUP.tsv [GROUP_COUNT]\n' "${0##*/}"
    printf 'Defaults to the 20 groups with the most duplicate bytes. All decisions start as REVIEW.\n'
}

if [[ $# == 1 && ( $1 == -h || $1 == --help ) ]]; then
    usage
    exit 0
fi
if [[ $# -lt 1 || $# -gt 2 ]]; then
    usage >&2
    exit 2
fi
lookup=$1
group_count=${2-20}
if [[ ! $group_count =~ ^[1-9][0-9]*$ ]]; then
    printf 'GROUP_COUNT must be a positive whole number.\n' >&2
    exit 2
fi

expected_header=$'sha256\tbytes\tphysical_copies\tdevice_inode\tsubdir\tfile_name\tfile_id\tdb_bytes\tmodule_id\tdisk_object_id\tstorage_id\treference_type\tversion_id\tdeleted_type\tlookup_status'
if ! IFS= read -r header < "$lookup" || [[ $header != "$expected_header" ]]; then
    printf 'Expected the original TSV from lookup_duplicate_bitrix_ids.sh: %s\n' "$lookup" >&2
    exit 1
fi

script_path=$(realpath -e -- "${BASH_SOURCE[0]}")
script_directory=${script_path%/*}
scratch=$script_directory/.sort-tmp
if [[ ! -e $scratch && ! -L $scratch ]]; then
    (umask 077; mkdir -- "$scratch") || [[ -d $scratch ]]
fi
if [[ ! -d $scratch || -L $scratch || ! -O $scratch || ! -w $scratch || ! -x $scratch ]]; then
    printf 'Cannot use scratch directory: %s. Run as the lookup user.\n' "$scratch" >&2
    exit 1
fi

work=$(mktemp -d -- "$scratch/duplicate-review.XXXXXX")
cleanup() {
    rm -f -- "$work/groups" "$work/review"
    rmdir -- "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
sort_options=(-T "$work" -S 32M --parallel=1 -t $'\t')

# The lookup output is sorted by SHA-256. Its copy count is per physical file.
awk -F '\t' '
    NR == 1 { next }
    NF != 15 || length($1) != 64 || $1 !~ /^[0-9a-f]+$/ ||
    $2 !~ /^[1-9][0-9]*$/ || $3 !~ /^[0-9]+$/ || $3 < 2 {
        printf "Invalid lookup row %d\n", NR > "/dev/stderr"
        exit 1
    }
    $1 != previous {
        printf "%s\t%.0f\n", $1, ($3 - 1) * $2
        previous = $1
    }
' < "$lookup" |
    sort "${sort_options[@]}" -k2,2nr -k1,1 |
    awk -v limit="$group_count" 'NR <= limit' > "$work/groups"

{
    printf 'decision\tgroup_rank\tgroup_extra_bytes\treview_check\tbitrix_path\t%s\n' "$expected_header"
    BITRIX_REVIEW_GROUPS=$work/groups awk -F '\t' '
        BEGIN {
            OFS = FS
            groups = ENVIRON["BITRIX_REVIEW_GROUPS"]
            while ((status = getline line < groups) > 0) {
                split(line, group, FS)
                ranks[group[1]] = ++rank
                extra[group[1]] = group[2]
            }
            if (status < 0) exit 1
            close(groups)
        }
        function text_cell(value) {
            # Treat file names and paths as text in spreadsheet apps.
            return value ~ /^[[:space:]]*[=+@-]/ ? sprintf("%c", 39) value : value
        }
        NR == 1 || !($1 in ranks) { next }
        {
            if ($15 != "MATCHED") check = $15
            else if ($12 != "current") check = "CHECK_LINK_OR_VERSION"
            else if ($14 != "0") check = "CHECK_TRASH_STATUS"
            else check = "VERIFY_USAGE_AND_KEEPER"

            url = ""
            if ($10 ~ /^[1-9][0-9]*$/) {
                url = "/bitrix/tools/disk/focus.php?objectId=" $10 "&action=showObjectInGrid&ncc=1"
            }
            $5 = text_cell($5)
            $6 = text_cell($6)
            $9 = text_cell($9)
            print "REVIEW", ranks[$1], extra[$1], check, url, $0
        }
    ' < "$lookup" |
        sort "${sort_options[@]}" -s -k2,2n
} > "$work/review"

name=${lookup##*/}
name=${name%.tsv}
report=$(mktemp --suffix=.tsv -- "$script_directory/$name.review.XXXXXX")
cat -- "$work/review" > "$report"
printf 'Duplicate review saved to %s\n' "$report"
