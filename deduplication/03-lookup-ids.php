<?php

declare(strict_types=1);

namespace BitrixDedupLookup;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Generator;
use RuntimeException;
use Throwable;

const BATCH_SIZE = 5000;

// Bound PHP memory while preserving the original four metadata queries.
function batches(Connection $connection, string $table, string $id, string $fields, string $where): Generator
{
    $cursor = 0;
    do {
        $rows = $connection->query(
            "SELECT {$id} AS CURSOR_ID, {$fields} FROM {$table}"
            . " WHERE {$id} > {$cursor} AND ({$where}) ORDER BY {$id} LIMIT " . BATCH_SIZE
        );
        $count = 0;
        while ($row = $rows->fetch()) {
            $cursor = (int) $row['CURSOR_ID'];
            unset($row['CURSOR_ID']);
            $count++;
            yield $row;
        }
    } while ($count === BATCH_SIZE);
}

function writeRow(string $type, array $row): void
{
    $values = array_map(static function ($value): string {
        return $value === null ? 'NULL'
            : strtr((string) $value, ["\\" => "\\\\", "\0" => "\\0", "\t" => "\\t", "\n" => "\\n", "\r" => "\\r"]);
    }, $row);
    $line = $type . "\t" . implode("\t", $values) . "\n";
    if (fwrite(STDOUT, $line) !== strlen($line)) {
        throw new RuntimeException('Could not write Bitrix lookup metadata.');
    }
}

function writeMetadata(Connection $connection): void
{
    $paths = batches(
        $connection,
        'b_file',
        'ID',
        "CONCAT(HEX(COALESCE(SUBDIR, '')), ':', HEX(FILE_NAME)) AS PATH_KEY,"
            . " ID AS FILE_ID, FILE_SIZE, COALESCE(MODULE_ID, '') AS MODULE_ID",
        "COALESCE(HANDLER_ID, '') IN ('', '0')"
    );
    foreach ($paths as $row) {
        writeRow('P', $row);
    }

    $references = [
        [
            'b_disk_object',
            'ID',
            "FILE_ID, ID AS OBJECT_ID, STORAGE_ID, 'current' AS REFERENCE_TYPE, NULL AS VERSION_ID, DELETED_TYPE",
            'FILE_ID > 0',
        ],
        [
            'b_disk_object AS linked JOIN b_disk_object AS original ON original.ID = linked.REAL_OBJECT_ID',
            'linked.ID',
            "original.FILE_ID, linked.ID AS OBJECT_ID, linked.STORAGE_ID,"
                . " 'link' AS REFERENCE_TYPE, NULL AS VERSION_ID, linked.DELETED_TYPE",
            'linked.ID <> original.ID AND (linked.FILE_ID IS NULL OR linked.FILE_ID <> original.FILE_ID)'
                . ' AND original.FILE_ID > 0',
        ],
        [
            'b_disk_version AS v LEFT JOIN b_disk_object AS o ON o.ID = v.OBJECT_ID',
            'v.ID',
            "v.FILE_ID, v.OBJECT_ID, o.STORAGE_ID, 'version' AS REFERENCE_TYPE, v.ID AS VERSION_ID, o.DELETED_TYPE",
            'v.FILE_ID > 0',
        ],
    ];
    foreach ($references as [$table, $id, $fields, $where]) {
        foreach (batches($connection, $table, $id, $fields, $where) as $row) {
            writeRow('R', $row);
        }
    }
}

const WORKFLOW = <<<'LOOKUP_SH'
set -euo pipefail
export LC_ALL=C

tools=$1
php=$2
entry=$3
mode=$4
shift 4
source "$tools/duplicate_checkpoint.sh"

site_root() {
    local site
    if ! site=$(realpath -e -- "$1") || [[ ! -f $site/bitrix/modules/main/include/prolog_before.php ]]; then
        printf 'Pass the Bitrix site root, for example /home/bitrix/www.\n' >&2
        return 2
    fi
    printf '%s\n' "$site"
}

lookup_manifest() (
    local site=$1 manifest=$2 resume_directory=$3
    local scratch manifest_hash input header report name
    local -a sort_options
    local manifest_header=$'sha256\tbytes\tphysical_copies\tdevice_inode\tsubdir\tfile_name\tpath_key'
    if ! IFS= read -r header < "$manifest" || [[ $header != "$manifest_header" ]]; then
        printf 'Expected a manifest from 02-export-paths.sh: %s\n' "$manifest" >&2
        exit 1
    fi

    if [[ -n $resume_directory ]]; then
        if [[ -L $resume_directory ]]; then
            printf 'Choose a real lookup checkpoint directory.\n' >&2
            exit 2
        fi
        work=$(realpath -m -- "$resume_directory")
        if [[ $work == */.duplicate-scan-* || $work == */.duplicate-scan-*/* ]]; then
            printf 'Use a lookup checkpoint directory outside the original scan checkpoint.\n' >&2
            exit 2
        fi
        manifest_hash=$(sha256sum < "$manifest")
        input=$(printf '%s\0' "${manifest_hash%% *}" "$site" | sha256sum)
        checkpoint_open "$work" lookup-php-v2 "${input%% *}"
    else
        scratch=$tools/.sort-tmp
        if [[ ! -e $scratch && ! -L $scratch ]]; then
            (umask 077; mkdir -- "$scratch") || [[ -d $scratch ]]
        fi
        if [[ ! -d $scratch || -L $scratch || ! -O $scratch || ! -w $scratch ]]; then
            printf 'Cannot use scratch directory: %s\n' "$scratch" >&2
            exit 1
        fi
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
        "$php" "$entry" --metadata "$site" |
        awk -F '\t' '
            ($1 == "P" && NF == 5) || ($1 == "R" && NF == 7) { print; next }
            { print "Unexpected output from the Bitrix database lookup." > "/dev/stderr"; exit 1 }
        '
    }

    sort_db_rows() {
        local record_type=$1
        awk -F '\t' -v type="$record_type" '$1 == type { print substr($0, 3) }' "$work/db-rows" |
            sort "${sort_options[@]}" -k1,1
    }

    write_temporary_snapshot() {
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
            { print "Unexpected output from the Bitrix database lookup." > "/dev/stderr"; exit 1 }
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
                write_temporary_snapshot
            fi
        fi
    fi
    checkpoint_step "$work/output.tsv" write_lookup
    if [[ -n $resume_directory ]]; then
        report=$work/output.tsv
    else
        name=${manifest##*/}
        name=${name%.tsv}
        report=$(mktemp --suffix=.tsv -- "$tools/$name.bitrix.XXXXXX")
        cat -- "$work/output.tsv" > "$report"
    fi
    printf 'Bitrix lookup saved to %s\n' "$report"
)

case $mode in
    run)
        site=$(site_root "$2")
        dedup_step_require "$1/02-export-paths.tsv" 02-export-paths.sh
        dedup_step_open "$1"
        dedup_step_site "$site"
        lookup=$step_run/03-lookup-ids.tsv
        work=$step_run/.03-lookup-php
        if [[ ! -e $lookup && ! -L $lookup ]]; then
            lookup_manifest "$step_site" "$step_run/02-export-paths.tsv" "$work"
        fi
        checkpoint_step "$lookup" cat -- "$work/output.tsv"
        printf 'IDs saved to %s/03-lookup-ids.tsv\n' "$step_run"
        ;;
    manifest)
        site=$(site_root "$1")
        lookup_manifest "$site" "$2" "${3:-}"
        ;;
esac
LOOKUP_SH;

function runLookup(string $mode, array $arguments): int
{
    if (!is_callable('proc_open')) {
        throw new RuntimeException('Run this with a PHP CLI that allows proc_open for the lookup tools.');
    }
    $command = array_merge(
        ['bash', '-c', WORKFLOW, basename(__FILE__), __DIR__, PHP_BINARY, __FILE__, $mode],
        $arguments
    );
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the Bitrix lookup.');
    }
    return proc_close($process);
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
try {
    if ($argc !== 3 || $argv[1] !== '--metadata') {
        if ($argc === 3 && $argv[1] !== '' && $argv[1][0] !== '-') {
            exit(runLookup('run', array_slice($argv, 1)));
        }
        if (($argc === 4 || $argc === 5) && $argv[1] === '--manifest') {
            exit(runLookup('manifest', array_slice($argv, 2)));
        }
        $help = $argc === 2 && in_array($argv[1], ['-h', '--help'], true);
        fwrite($help ? STDOUT : STDERR,
            "Usage: php 03-lookup-ids.php RUN_DIRECTORY SITE_ROOT\n"
            . "       php 03-lookup-ids.php --manifest SITE_ROOT DUPLICATE_PATHS.tsv [LOOKUP_CHECKPOINT_DIRECTORY]\n");
        exit($help ? 0 : 2);
    }

    $DOCUMENT_ROOT = realpath($argv[2]);
    $prolog = $DOCUMENT_ROOT . '/bitrix/modules/main/include/prolog_before.php';
    if ($DOCUMENT_ROOT === false || !is_file($prolog)) {
        throw new RuntimeException('Expected the Bitrix site document root.');
    }
    $_SERVER['DOCUMENT_ROOT'] = $DOCUMENT_ROOT;
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    define('NOT_CHECK_PERMISSIONS', true);

    $started = false;
    register_shutdown_function(static function () use (&$started): void {
        if (!$started) {
            fwrite(STDERR, "Bitrix stopped before the database lookup could start.\n");
            exit(1);
        }
    });
    $level = ob_get_level();
    $boot = '';
    ob_start();
    try {
        require $prolog;
        $connection = Application::getConnection();
        $connection->connect();
    } finally {
        $started = true;
        while (ob_get_level() > $level) {
            $boot = (string) ob_get_clean() . $boot;
        }
        $boot = trim(str_replace("\xEF\xBB\xBF", '', $boot));
        if ($boot !== '') {
            fwrite(STDERR, $boot . "\n");
        }
    }
    if (stripos($boot, '<html') !== false || stripos($boot, '<!doctype') !== false) {
        throw new RuntimeException('Bitrix returned a browser page during CLI startup.');
    }
    writeMetadata($connection);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
