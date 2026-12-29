#!/usr/bin/env bash
# Join the exported duplicate paths to Bitrix file and storage IDs using SELECTs.
set -euo pipefail
export LC_ALL=C

usage() {
    printf 'Usage: %s [--checkpoint DIRECTORY] DATABASE DUPLICATE_PATHS.tsv [-u USER] [-p] [--login-path=NAME]\n' "${0##*/}"
    printf 'Optional connection settings: --host=HOST --port=PORT --socket=PATH\n'
}

if [[ $# == 1 && ( $1 == -h || $1 == --help ) ]]; then
    usage
    exit 0
fi
resume_directory=''
if [[ ${1:-} == --checkpoint ]]; then
    if [[ -z ${2:-} || -L $2 ]]; then usage >&2; exit 2; fi
    resume_directory=$(realpath -m -- "$2")
    shift 2
fi
if [[ $# -lt 2 ]]; then
    usage >&2
    exit 2
fi
database=$1
manifest=$2
shift 2
mysql_options=()
while (( $# )); do
    case $1 in
        -u|--user)
            if [[ $# -lt 2 || -z $2 ]]; then usage >&2; exit 2; fi
            mysql_options+=("--user=$2")
            shift 2
            ;;
        -p|--password|--login-path=*|--user=*|--host=*|--port=*|--socket=*)
            mysql_options+=("$1")
            shift
            ;;
        *)
            printf 'Unsupported MySQL option: %s\n' "$1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

manifest_header=$'sha256\tbytes\tphysical_copies\tdevice_inode\tsubdir\tfile_name\tpath_key'
if ! IFS= read -r header < "$manifest" || [[ $header != "$manifest_header" ]]; then
    printf 'Expected a manifest from export_duplicate_paths.sh: %s\n' "$manifest" >&2
    exit 1
fi

script_path=$(realpath -e -- "${BASH_SOURCE[0]}")
script_directory=${script_path%/*}
scratch=$script_directory/.sort-tmp
if [[ ! -e $scratch && ! -L $scratch ]]; then
    (umask 077; mkdir -- "$scratch") || [[ -d $scratch ]]
fi
if [[ ! -d $scratch || -L $scratch || ! -O $scratch || ! -w $scratch || ! -x $scratch ]]; then
    printf 'Cannot use scratch directory: %s\n' "$scratch" >&2
    exit 1
fi

if [[ -n $resume_directory ]]; then
    if [[ $resume_directory == "$script_directory"/.duplicate-scan-* ]]; then
        printf 'Use a lookup checkpoint directory outside the original scan checkpoint.\n' >&2
        exit 2
    fi
    source "$script_directory/duplicate_checkpoint.sh"
    manifest_hash=$(sha256sum < "$manifest")
    input=$(printf '%s\0' "${manifest_hash%% *}" "$database" "${mysql_options[@]}" | sha256sum)
    work=$resume_directory
    checkpoint_open "$work" lookup-v1 "${input%% *}"
else
    work=$(mktemp -d -- "$scratch/duplicate-lookup.XXXXXX")
    cleanup() {
        rm -f -- "$work/paths" "$work/db-paths" "$work/db-references" "$work/output.tsv"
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

sort_manifest() {
awk -F '\t' '
    NR == 1 { next }
    NF == 7 && length($1) == 64 && $1 ~ /^[0-9a-f]+$/ &&
    $2 ~ /^[1-9][0-9]*$/ && $3 ~ /^[0-9]+$/ && $3 >= 2 &&
    $4 ~ /^[0-9]+:[0-9]+$/ &&
    $7 ~ /^([0-9A-F][0-9A-F])*:([0-9A-F][0-9A-F])+$/ { print; next }
    { printf "Invalid manifest row %d\n", NR > "/dev/stderr"; exit 1 }
' "$manifest" |
    sort "${sort_options[@]}" -k7,7
}

read_db_rows() {
    if ! command -v mysql >/dev/null; then
        printf 'The mysql command is required for the Bitrix lookup.\n' >&2
        return 1
    fi

    # Stream each metadata table once. The TSV contents never become SQL.
    mysql "${mysql_options[@]}" --database="$database" --batch --skip-column-names --quick --skip-force <<'SQL' |
SELECT 'P', CONCAT(HEX(COALESCE(SUBDIR, '')), ':', HEX(FILE_NAME)),
       ID, FILE_SIZE, COALESCE(MODULE_ID, '')
FROM b_file
WHERE COALESCE(HANDLER_ID, '') IN ('', '0');

SELECT 'R', FILE_ID, ID, STORAGE_ID, 'current', NULL, DELETED_TYPE
FROM b_disk_object
WHERE FILE_ID > 0;

SELECT 'R', original.FILE_ID, linked.ID, linked.STORAGE_ID, 'link', NULL, linked.DELETED_TYPE
FROM b_disk_object AS linked
JOIN b_disk_object AS original ON original.ID = linked.REAL_OBJECT_ID
WHERE linked.ID <> original.ID
  AND (linked.FILE_ID IS NULL OR linked.FILE_ID <> original.FILE_ID)
  AND original.FILE_ID > 0;

SELECT 'R', v.FILE_ID, v.OBJECT_ID, o.STORAGE_ID, 'version', v.ID, o.DELETED_TYPE
FROM b_disk_version AS v
LEFT JOIN b_disk_object AS o ON o.ID = v.OBJECT_ID
WHERE v.FILE_ID > 0;
SQL
    awk -F '\t' '
        ($1 == "P" && NF == 5) || ($1 == "R" && NF == 7) { print; next }
        { print "Unexpected output from MySQL." > "/dev/stderr"; exit 1 }
    '
}

sort_db_rows() {
    local record_type=$1
    awk -F '\t' -v type="$record_type" '$1 == type { print substr($0, 3) }' "$work/db-rows" |
        sort "${sort_options[@]}" -k1,1
}

legacy_db_snapshot() {
    read_db_rows |
    DUPLICATE_DB_PATHS=$work/db-paths DUPLICATE_DB_REFS=$work/db-references awk -F '\t' '
        BEGIN {
            paths = ENVIRON["DUPLICATE_DB_PATHS"]
            refs = ENVIRON["DUPLICATE_DB_REFS"]
            printf "%s", "" > paths
            printf "%s", "" > refs
        }
        $1 == "P" && NF == 5 { print substr($0, 3) > paths; next }
        $1 == "R" && NF == 7 { print substr($0, 3) > refs; next }
        { print "Unexpected output from MySQL." > "/dev/stderr"; exit 1 }
    '

    sort "${sort_options[@]}" -k1,1 -o "$work/db-paths" -- "$work/db-paths"
    sort "${sort_options[@]}" -k1,1 -o "$work/db-references" -- "$work/db-references"
}

write_lookup() {
    printf '%s\n' $'sha256\tbytes\tphysical_copies\tdevice_inode\tsubdir\tfile_name\tfile_id\tdb_bytes\tmodule_id\tdisk_object_id\tstorage_id\treference_type\tversion_id\tdeleted_type\tlookup_status'
    if [[ -s $work/paths ]]; then
        join -t $'\t' --check-order -a 1 -1 7 -2 1 -o '1.1,1.2,1.3,1.4,1.5,1.6,2.2,2.3,2.4' \
            "$work/paths" "$work/db-paths" |
        sort "${sort_options[@]}" -k7,7 |
        join -t $'\t' --check-order -a 1 -1 7 -2 1 \
            -o '1.1,1.2,1.3,1.4,1.5,1.6,1.7,1.8,1.9,2.2,2.3,2.4,2.5,2.6' - "$work/db-references" |
        awk -F '\t' '
            BEGIN { OFS = FS }
            {
                if ($7 == "") status = "NO_FILE_ROW"
                else if ($8 != $2) status = "SIZE_MISMATCH"
                else if ($10 == "") status = "NO_DISK_REFERENCE"
                else if ($11 == "" || $11 == "NULL") status = "NO_STORAGE_ID"
                else status = "MATCHED"
                print $0, status
            }
        ' |
        sort "${sort_options[@]}" -k1,1 -k5,5 -k6,6 -k7,7n
    fi
}

if [[ ! -e $work/output.tsv ]]; then
    checkpoint_step "$work/paths" sort_manifest
    if [[ -s $work/paths ]]; then
        if [[ -n $resume_directory ]]; then
            checkpoint_step "$work/db-rows" read_db_rows
            checkpoint_step "$work/db-paths" sort_db_rows P
            checkpoint_step "$work/db-references" sort_db_rows R
        else
            legacy_db_snapshot
        fi
    fi
fi
checkpoint_step "$work/output.tsv" write_lookup
if [[ -n $resume_directory ]]; then
    report=$work/output.tsv
else
    name=${manifest##*/}
    name=${name%.tsv}
    report=$(mktemp --suffix=.tsv -- "$script_directory/$name.bitrix.XXXXXX")
    cat -- "$work/output.tsv" > "$report"
fi
printf 'Bitrix lookup saved to %s\n' "$report"
