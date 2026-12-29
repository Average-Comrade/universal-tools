#!/usr/bin/env bash
# Preview and apply a small checkpoint-based duplicate cleanup on a test portal.
set -euo pipefail
export LC_ALL=C
umask 077

usage() {
    cat <<'HELP'
Usage:
  bash bitrix_duplicate_test.sh preview [--checkpoint RUN_DIRECTORY] [SITE_ROOT] [MYSQL_OPTIONS...]
  bash bitrix_duplicate_test.sh plan LOOKUP.tsv [SITE_ROOT [GENERAL_DISK_ID]]
  bash bitrix_duplicate_test.sh preview [--checkpoint RUN_DIRECTORY] SITE_ROOT SCANNED_DIRECTORY UPLOAD_DIRECTORY GENERAL_DISK_ID DATABASE [MYSQL_OPTIONS...]
  bash bitrix_duplicate_test.sh hash-preview --checkpoint HASH_DIRECTORY LOOKUP.tsv [SITE_ROOT [GENERAL_DISK_ID]]
  bash bitrix_duplicate_test.sh hash-apply --checkpoint HASH_DIRECTORY LOOKUP.tsv [SITE_ROOT [GENERAL_DISK_ID]]
  bash bitrix_duplicate_test.sh check [SITE_ROOT] PLAN.tsv
  bash bitrix_duplicate_test.sh apply SITE_ROOT PLAN.tsv RECOVERY_DIRECTORY

Short commands default to the directory containing this script. Preview uses the
site's upload directory, MySQL connection settings, and General Disk. It uses the
existing checkpoint and plans whole groups with up to 500 extra physical copies.
Use --checkpoint with the printed preview directory to resume with the same arguments.
Use MySQL options such as -u USER -p when the local client needs credentials.
Plan reuses an existing Bitrix lookup and creates a new plan.tsv for review.
Hash preview uses the same lookup, for example RUN_DIRECTORY/lookup/output.tsv.
Use a private hash checkpoint such as RUN_DIRECTORY/hashes for both hash commands.
Hash apply adds missing keeper hashes and saves a fresh plan.tsv in HASH_DIRECTORY.
Change REVIEW to APPROVE in the first column only for groups selected for the test.
Check revalidates the approved files without merging. Apply is for a backed-up
test portal in maintenance and requires a recovery directory outside upload.
HELP
}

script_path=$(realpath -e -- "${BASH_SOURCE[0]}")
script_directory=${script_path%/*}
mode=${1:-}

show_plan() {
    local plan=$1
    awk -F '\t' '
        $1 == "REVIEW" || $1 == "APPROVE" { groups++; extra += split($6, ids, ",") - 1 }
        $1 == "SKIP" { skipped++ }
        END {
            printf "Available for review: %d extra physical copies across %d groups. Skipped groups: %d.\n",
                extra, groups, skipped
        }
    ' "$plan"
    printf 'Test plan saved to %s\n' "$plan"
}

build_plan() {
    local site_root=$1 lookup=$2 batch
    shift 2
    printf 'Building the test plan...\n' >&2
    batch=$(mktemp -d -- "$script_directory/bitrix-duplicate-test.XXXXXX")
    php "$script_directory/bitrix_merge_duplicates.php" plan "$site_root" "$lookup" "$@" \
        > "$batch/plan.partial"
    mv -T -- "$batch/plan.partial" "$batch/plan.tsv"
    show_plan "$batch/plan.tsv"
}

case $mode in
    preview)
        shift
        if [[ ${1:-} == --checkpoint ]]; then
            if [[ -z ${2:-} || -L $2 ]]; then usage >&2; exit 2; fi
            run=$(realpath -m -- "$2")
            shift 2
        else
            run=$(mktemp -d -- "$script_directory/.bitrix-duplicate-run.XXXXXX")
        fi
        if [[ $run == "$script_directory"/.duplicate-scan-* ]]; then
            printf 'Choose a preview checkpoint outside the original scan checkpoint.\n' >&2
            exit 2
        fi
        source "$script_directory/duplicate_checkpoint.sh"
        input=$(printf '%s\0' "$PWD" "$script_directory" "$@" | sha256sum)
        checkpoint_open "$run" preview-v1 "${input%% *}"
        printf 'Preview checkpoint: %s\n' "$run"

        if (( $# >= 5 )) && [[ $1 != -* && $2 != -* && $3 != -* && $4 != -* && $5 != -* ]]; then
            if [[ ! $4 =~ ^[1-9][0-9]*$ ]]; then usage >&2; exit 2; fi
            site_root=$1
            scanned_directory=$2
            upload_directory=$3
            general_disk_id=$4
            database=$5
            shift 5
        else
            site_root=$script_directory
            if (( $# )) && [[ $1 != -* ]]; then
                site_root=$1
                shift
            fi
            checkpoint_step "$run/settings.tsv" php "$script_directory/bitrix_merge_duplicates.php" settings "$site_root"
            IFS=$'\t' read -r upload_directory general_disk_id database database_host < "$run/settings.tsv"
            if [[ -z $upload_directory || ! $general_disk_id =~ ^[1-9][0-9]*$ || -z $database || -z $database_host ]]; then
                printf 'Could not read the portal settings from Bitrix.\n' >&2
                exit 1
            fi
            scanned_directory=$upload_directory
            case $database_host in
                localhost:/*) set -- --host=localhost "--socket=${database_host#localhost:}" "$@" ;;
                *)
                    if [[ $database_host =~ ^([^:]+):([0-9]+)$ ]]; then
                        set -- "--host=${BASH_REMATCH[1]}" "--port=${BASH_REMATCH[2]}" "$@"
                    else
                        set -- "--host=$database_host" "$@"
                    fi
                    ;;
            esac
        fi
        if [[ ! -f $site_root/bitrix/modules/main/include/prolog_before.php ]]; then
            printf 'Expected the test portal document root.\n' >&2
            exit 1
        fi

        printf 'Exporting candidate paths from the checkpoint...\n' >&2
        export_message=$(bash "$script_directory/export_duplicate_paths.sh" --checkpoint "$run/export" --max-extra-copies 500 \
            "$scanned_directory" "$upload_directory")
        printf '%s\n' "$export_message"
        manifest=${export_message#Duplicate paths saved to }
        [[ -f $manifest ]]

        printf 'Looking up file, Disk object, and storage IDs in Bitrix...\n' >&2
        lookup_message=$(bash "$script_directory/lookup_duplicate_bitrix_ids.sh" --checkpoint "$run/lookup" "$database" "$manifest" "$@")
        printf '%s\n' "$lookup_message"
        lookup=${lookup_message#Bitrix lookup saved to }
        [[ -f $lookup ]]

        checkpoint_step "$run/plan.tsv" php "$script_directory/bitrix_merge_duplicates.php" \
            plan "$site_root" "$lookup" "$general_disk_id"
        show_plan "$run/plan.tsv"
        ;;
    plan)
        if (( $# < 2 || $# > 4 )); then usage >&2; exit 2; fi
        lookup=$2
        site_root=${3:-$script_directory}
        if (( $# == 4 )); then
            build_plan "$site_root" "$lookup" "$4"
        else
            build_plan "$site_root" "$lookup"
        fi
        ;;
    hash-preview|hash-apply)
        shift
        if (( $# < 3 || $# > 5 )) || [[ $1 != --checkpoint || -z $2 || -L $2 ]]; then
            usage >&2
            exit 2
        fi
        run=$(realpath -m -- "$2")
        lookup=$(realpath -e -- "$3")
        site_root=$(realpath -e -- "${4:-$script_directory}")
        general_disk_id=${5:-}
        if [[ ! -f $lookup || ! -f $site_root/bitrix/modules/main/include/prolog_before.php ]] ||
            [[ -n $general_disk_id && ! $general_disk_id =~ ^[1-9][0-9]*$ ]]; then
            usage >&2
            exit 2
        fi
        if [[ $run == "$script_directory"/.duplicate-scan-* ]]; then
            printf 'Choose a hash checkpoint outside the original scan checkpoint.\n' >&2
            exit 2
        fi

        source "$script_directory/duplicate_checkpoint.sh"
        lookup_hash=$(sha256sum < "$lookup")
        input=$(printf '%s\0' "$site_root" "$general_disk_id" "$lookup" "${lookup_hash%% *}" | sha256sum)
        checkpoint_open "$run" keeper-hashes-v1 "${input%% *}"
        checkpoint_step "$run/lookup.tsv" cat -- "$lookup"
        saved_hash=$(sha256sum < "$run/lookup.tsv")
        if [[ $saved_hash != "$lookup_hash" ]]; then
            printf 'The lookup changed while the hash checkpoint was being created.\n' >&2
            exit 1
        fi
        if [[ -z $general_disk_id ]]; then
            checkpoint_step "$run/settings.tsv" php "$script_directory/bitrix_merge_duplicates.php" settings "$site_root"
            IFS=$'\t' read -r upload_directory general_disk_id database database_host < "$run/settings.tsv"
            if [[ ! $general_disk_id =~ ^[1-9][0-9]*$ ]]; then
                printf 'Could not read the General Disk ID from Bitrix.\n' >&2
                exit 1
            fi
        fi

        planner=$script_directory/bitrix_merge_duplicates.php
        checkpoint_step "$run/hash-preview.tsv" php "$planner" hash-preview "$site_root" "$run/lookup.tsv" "$general_disk_id"
        printf 'Keeper hash preview saved to %s\n' "$run/hash-preview.tsv"
        if [[ $mode == hash-apply ]]; then
            checkpoint_step "$run/hash-results.tsv" php "$planner" hash-apply "$site_root" "$run/lookup.tsv" "$general_disk_id"
            printf 'Keeper hash results saved to %s\n' "$run/hash-results.tsv"
            checkpoint_step "$run/plan.tsv" php "$planner" plan "$site_root" "$run/lookup.tsv" "$general_disk_id"
            show_plan "$run/plan.tsv"
        fi
        ;;
    check)
        case $# in
            2) exec php "$script_directory/bitrix_merge_duplicates.php" check-test "$script_directory" "$2" ;;
            3) exec php "$script_directory/bitrix_merge_duplicates.php" check-test "$2" "$3" ;;
            *) usage >&2; exit 2 ;;
        esac
        ;;
    apply)
        if (( $# != 4 )); then usage >&2; exit 2; fi
        exec php "$script_directory/bitrix_merge_duplicates.php" apply-test "$2" "$3" "$4"
        ;;
    -h|--help)
        usage
        ;;
    *)
        usage >&2
        exit 2
        ;;
esac
