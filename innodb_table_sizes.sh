#!/usr/bin/env bash
# Report the sizes of file-per-table InnoDB tablespaces using filesystem metadata.
set -euo pipefail
export LC_ALL=C

usage() {
    printf 'Usage: %s MYSQL_DATADIR [SCHEMA_DIRECTORY_NAME]\n' "${0##*/}"
    printf 'Print table sizes as TSV, sorted by allocated disk bytes.\n'
}

if [[ $# == 1 && ( $1 == -h || $1 == --help ) ]]; then
    usage
    exit 0
fi
if [[ $# -lt 1 || $# -gt 2 || -z $1 ]]; then
    usage >&2
    exit 2
fi

datadir=$(realpath -e -- "$1")
schema=${2-}
directory=$datadir
depth=2

if [[ $# == 2 ]]; then
    if [[ -z $schema || $schema == . || $schema == .. || $schema == */* ]]; then
        printf 'Specify the name of a schema directory directly under the MySQL data directory.\n' >&2
        exit 2
    fi
    directory=${datadir%/}/$schema
    depth=1
fi

if [[ ! -d $directory || -L $directory ]]; then
    printf 'Expected a real directory: %q\n' "$directory" >&2
    exit 1
fi

{
    printf 'schema\ttable\tibd_files\tapparent_bytes\tallocated_bytes\tallocated\n'
    find -P "$directory" -mindepth "$depth" -maxdepth "$depth" -ignore_readdir_race \
        -type f -name '*.ibd' ! -name '#sql*' -printf '%s\t%b\t%P\0' |
        IBD_SCHEMA="$schema" awk -F '\t' '
            BEGIN { RS = "\0"; OFS = "\t"; requested_schema = ENVIRON["IBD_SCHEMA"] }

            function escaped(value, i, c, result) {
                for (i = 1; i <= length(value); i++) {
                    c = substr(value, i, 1)
                    if (c == "\\") c = "\\\\"
                    else if (c == "\t") c = "\\t"
                    else if (c == "\n") c = "\\n"
                    else if (c == "\r") c = "\\r"
                    result = result c
                }
                return result
            }

            {
                path = substr($0, length($1) + length($2) + 3)
                slash = index(path, "/")
                schema = slash ? substr(path, 1, slash - 1) : requested_schema
                table = substr(path, slash + 1)
                sub(/\.ibd$/, "", table)
                # Partition and subpartition files share the same table prefix.
                sub(/#[pP]#.*$/, "", table)
                key = schema "/" table
                file_count[key]++
                apparent[key] += $1
                allocated[key] += $2 * 512
            }

            END {
                for (key in file_count) {
                    slash = index(key, "/")
                    printf "%s\t%s\t%.0f\t%.0f\t%.0f\t%.0f\n",
                        escaped(substr(key, 1, slash - 1)), escaped(substr(key, slash + 1)),
                        file_count[key], apparent[key], allocated[key], allocated[key]
                }
            }
        ' |
        sort -t $'\t' -k5,5nr -k1,1 -k2,2
} | numfmt --header --delimiter=$'\t' --field=6 --to=iec-i --suffix=B
