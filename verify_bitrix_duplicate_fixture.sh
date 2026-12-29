#!/usr/bin/env bash
# Check the physical files for the exact Bitrix IDs in a test manifest.
set -euo pipefail
export LC_ALL=C

usage() {
    printf 'Usage: %s UPLOAD_DIRECTORY FIXTURE.tsv DATABASE [-u USER] [-p] [--login-path=NAME]\n' "${0##*/}"
}

if [[ ${1:-} == -h || ${1:-} == --help ]]; then usage; exit 0; fi
if (( $# < 3 )); then usage >&2; exit 2; fi
upload=$(realpath -e -- "$1")
manifest=$2
database=$3
shift 3
if [[ ! -d $upload || $upload == / ]]; then
    printf 'Expected the Bitrix upload directory.\n' >&2
    exit 2
fi

mysql_options=()
while (( $# )); do
    case $1 in
        -u|--user)
            if (( $# < 2 )) || [[ -z $2 ]]; then usage >&2; exit 2; fi
            mysql_options+=("--user=$2")
            shift 2
            ;;
        -p|--password|--login-path=*|--user=*|--host=*|--port=*|--socket=*)
            mysql_options+=("$1")
            shift
            ;;
        *)
            printf 'Unsupported MySQL option: %s\n' "$1" >&2
            exit 2
            ;;
    esac
done

fixture=$(awk -F '\t' '
    NR == 1 && $0 == "group\tfile_id\tbytes\tupload_sha256" { next }
    NR > 1 && NF == 4 && $1 ~ /^(group|control)-[0-9]+$/ &&
    $2 ~ /^[1-9][0-9]*$/ && !seen[$2]++ && $3 ~ /^[1-9][0-9]*$/ &&
    length($4) == 64 && $4 ~ /^[0-9a-f]+$/ { print; next }
    { printf "Invalid fixture row %d\n", NR > "/dev/stderr"; exit 1 }
    END { if (NR < 2) exit 1 }
' < "$manifest")
ids=$(printf '%s\n' "$fixture" | cut -f 2 | paste -sd ',' -)

db_rows=$(
    printf "SELECT ID, HEX(CONCAT_WS('/', NULLIF(SUBDIR, ''), FILE_NAME)), FILE_SIZE, COALESCE(NULLIF(HANDLER_ID, ''), '0') FROM b_file WHERE ID IN (%s);\n" "$ids" |
        mysql "${mysql_options[@]}" --database="$database" --batch --raw --skip-column-names --skip-force
)
declare -A paths=() sizes=() handlers=()
while IFS=$'\t' read -r id path_hex db_size handler; do
    [[ -n $id ]] || continue
    if [[ ! $id =~ ^[1-9][0-9]*$ || ! $path_hex =~ ^([0-9A-Fa-f]{2})+$ || ! $db_size =~ ^[0-9]+$ ]]; then
        printf 'Unexpected b_file lookup result.\n' >&2
        exit 1
    fi
    paths[$id]=$path_hex
    sizes[$id]=$db_size
    handlers[$id]=$handler
done <<< "$db_rows"

check_files() {
    local group id size expected_hash path_hex escaped relative file before after inode bytes links digest
    while IFS=$'\t' read -r group id size expected_hash; do
        path_hex=${paths[$id]:-}
        if [[ -z $path_hex || ${sizes[$id]} != "$size" || ${handlers[$id]} != 0 ]]; then
            printf 'Bitrix file ID %s is missing or has a different size or storage handler.\n' "$id" >&2
            return 1
        fi

        escaped=$(sed 's/../\\x&/g' <<< "$path_hex") || return 1
        printf -v relative '%b' "$escaped"
        file=$upload/$relative
        if [[ $(realpath -e -- "$file") != "$file" || ! -f $file ]]; then
            printf 'Bitrix file ID %s has a missing or symlinked upload path.\n' "$id" >&2
            return 1
        fi
        before=$(stat -c '%d:%i %s %h %y %z' -- "$file") || return 1
        read -r inode bytes links _ <<< "$before"
        digest=$(sha256sum < "$file") || return 1
        after=$(stat -c '%d:%i %s %h %y %z' -- "$file") || return 1
        if [[ $size != "$bytes" || $before != "$after" ]]; then
            printf 'Bitrix file ID %s changed or has an unexpected size on disk.\n' "$id" >&2
            return 1
        fi
        printf '%s\t%s\t%s\t%s\t%s\n' "$group" "$inode" "$links" "${digest%% *}" "$expected_hash"
    done <<< "$fixture"
}

checked=$(check_files)
awk -F '\t' '
    {
        group = $1
        matches_upload += ($4 == $5)
        hard_links += ($3 > 1)
        if (group ~ /^control-/) {
            if (controls[$4]++) failed = 1
            next
        }
        if (!ids[group]++) order[++groups] = group
        if (!inode_seen[group, $2]++) inodes[group]++
        if (!hash_seen[group, $4]++) hashes[group]++
        group_hashes[$4] = 1
    }
    END {
        for (i = 1; i <= groups; i++) {
            group = order[i]
            printf "%s  %d Bitrix IDs  %d distinct files  %d hashes\n",
                group, ids[group], inodes[group], hashes[group]
            expected += ids[group] - 1
            if (hashes[group] == 1) extra += inodes[group] - 1
            if (hashes[group] != 1 || inodes[group] != ids[group]) failed = 1
        }
        for (hash in group_hashes) {
            distinct_hashes++
            if (hash in controls) failed = 1
        }
        if (!groups || distinct_hashes != groups || hard_links) failed = 1
        printf "\nExtra physical copies: %d (expected %d)\n", extra, expected
        printf "Files matching the upload hash: %d/%d\n", matches_upload, NR
        printf "File entries with hard links: %d\n", hard_links
        printf "Physical copy check: %s\n", failed ? "FAIL" : "PASS"
        exit (failed ? 1 : 0)
    }
' <<< "$checked"
