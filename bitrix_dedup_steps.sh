#!/usr/bin/env bash
# Run the named Bitrix deduplication steps using one private checkpoint directory.
set -euo pipefail
export LC_ALL=C
umask 077

usage() {
    cat <<'HELP'
Usage:
  bash bitrix_dedup_steps.sh preview [--checkpoint DIRECTORY] [--max-files COUNT]
      [--site-root DIRECTORY] [--scan-journal FILE] [-- MYSQL_OPTIONS...]
  bash bitrix_dedup_steps.sh STEP [--checkpoint DIRECTORY]

Run duplicate_file_counts.sh first. Preview runs the export, lookup, keeper plan,
and hash preview, then saves an editable review file. You can also run each
step with export, lookup, plan, or
hash-preview. The default site root is /home/bitrix/www. The default checkpoint
is dedup-run beside this script.

The file limit defaults to 500. It counts all physical files selected, including
keepers, and selects only complete groups. For example, --max-files 100 skips a
group with 130 copies. Use the same checkpoint to resume without repeating options.

  hash-apply   Register missing keeper hashes and prepare the updated review file.
  review       Show or create the editable review file for the latest plan.
  check        Verify rows changed from REVIEW to APPROVE in the review file.
  apply        Merge the verified groups and save per-group recovery data.

Preview and check are read-only in Bitrix. Hash apply and merge are separate
commands. Apply during maintenance with a consistent database and upload backup.
HELP
}

fail() {
    printf '%s\n' "$*" >&2
    exit 1
}

command=${1:---help}
case $command in
    -h|--help) usage; exit 0 ;;
    preview|export|lookup|plan|hash-preview|hash-apply|review|check|apply) shift ;;
    *) usage >&2; exit 2 ;;
esac

script_path=$(realpath -e -- "${BASH_SOURCE[0]}")
tools=${script_path%/*}
run=$tools/dedup-run
site_option=''
limit_option=''
journal_option=''
mysql_option=()
while (( $# )); do
    case $1 in
        --checkpoint|--site-root|--max-files|--scan-journal)
            [[ -n ${2:-} ]] || fail "Missing value for $1."
            case $1 in
                --checkpoint)
                    [[ ! -L $2 ]] || fail 'The run checkpoint must be a real directory.'
                    run=$(realpath -m -- "$2")
                    ;;
                --site-root) site_option=$(realpath -e -- "$2") ;;
                --max-files)
                    [[ $2 =~ ^[1-9][0-9]{0,8}$ ]] || fail '--max-files expects a positive integer.'
                    limit_option=$2
                    ;;
                --scan-journal) journal_option=$(realpath -e -- "$2") ;;
            esac
            shift 2
            ;;
        --)
            shift
            mysql_option=("$@")
            break
            ;;
        *) fail "Unknown option: $1" ;;
    esac
done

[[ $run != */.duplicate-scan-* ]] || fail 'Choose a run directory outside the scan checkpoint.'
for value in "$site_option" "$journal_option" "${mysql_option[@]}"; do
    [[ $value != *$'\n'* && $value != --password=* ]] ||
        fail 'Options must fit on one line. Use -p for a MySQL password prompt.'
done
if [[ ! -f $run/.options && $command != preview && $command != export ]]; then
    fail 'Start this checkpoint with preview or export first.'
fi

source "$tools/duplicate_checkpoint.sh"
checkpoint_open "$run" bitrix-dedup-steps-v1 run
checkpoint_step "$run/.options" printf '%s\n' "${site_option:-/home/bitrix/www}" \
    "${limit_option:-500}" "$journal_option" "${mysql_option[@]}"
mapfile -t options < "$run/.options"
site=${options[0]}
max_files=${options[1]}
journal_override=${options[2]}
mysql_options=("${options[@]:3}")
if [[ ( -n $site_option && $site_option != "$site" ) ||
      ( -n $limit_option && $limit_option != "$max_files" ) ||
      ( -n $journal_option && $journal_option != "$journal_override" ) ]] ||
    { (( ${#mysql_option[@]} )) && [[ $(printf '%s\n' "${mysql_option[@]}") != "$(printf '%s\n' "${mysql_options[@]}")" ]]; }; then
    fail 'This checkpoint already has different options. Use another checkpoint for a new batch.'
fi

planner=$tools/bitrix_merge_duplicates.php
paths=$run/02-export-paths.tsv
lookup=$run/03-lookup-ids.tsv
plan=$run/04-keeper-plan.tsv
hash_preview=$run/05-hash-preview.tsv
hash_results=$run/05-hash-results.tsv
hash_plan=$run/05-plan-after-hashes.tsv

require_file() {
    [[ -f $1 && ! -L $1 && -r $1 ]] || fail "Missing ${1##*/}. Run $2 first."
}

load_settings() {
    checkpoint_step "$run/01-portal-settings.tsv" php "$planner" settings "$site"
    IFS=$'\t' read -r upload general_disk database database_host < "$run/01-portal-settings.tsv"
    [[ -d $upload && $general_disk =~ ^[1-9][0-9]*$ && -n $database && -n $database_host ]] ||
        fail 'Could not read the portal settings from Bitrix.'
}

export_paths() {
    load_settings
    local journal=$journal_override digest candidate parent
    if [[ -z $journal ]]; then
        digest=$(printf '%s' "$upload" | sha256sum)
        for parent in "$tools" "$site" "${upload%/*}"; do
            candidate=$parent/.duplicate-scan-${digest%% *}/hashes.tsv
            if [[ -f $candidate && ! -L $candidate && -r $candidate ]]; then
                journal=$candidate
                break
            fi
        done
    fi
    [[ -n $journal ]] || fail "No saved scan for $upload. Use --scan-journal to point to its hashes.tsv."
    printf 'Using scan journal %s\n' "$journal"
    bash "$tools/export_duplicate_paths.sh" --checkpoint "$run/.02-export" \
        --scan-journal "$journal" --max-files "$max_files" "$upload" "$upload"
    checkpoint_step "$paths" cat -- "$run/.02-export/manifest.tsv"
}

lookup_ids() {
    require_file "$paths" export
    load_settings
    local connection_options=()
    case $database_host in
        localhost:/*) connection_options=(--host=localhost "--socket=${database_host#localhost:}") ;;
        *)
            if [[ $database_host =~ ^([^:]+):([0-9]+)$ ]]; then
                connection_options=("--host=${BASH_REMATCH[1]}" "--port=${BASH_REMATCH[2]}")
            else
                connection_options=("--host=$database_host")
            fi
            ;;
    esac
    bash "$tools/lookup_duplicate_bitrix_ids.sh" --checkpoint "$run/.03-lookup" \
        "$database" "$paths" "${connection_options[@]}" "${mysql_options[@]}"
    checkpoint_step "$lookup" cat -- "$run/.03-lookup/output.tsv"
}

plan_keepers() {
    require_file "$lookup" lookup
    load_settings
    checkpoint_step "$plan" php "$planner" plan "$site" "$lookup" "$general_disk"
}

preview_hashes() {
    require_file "$plan" plan
    load_settings
    checkpoint_step "$hash_preview" php "$planner" hash-preview "$site" "$lookup" "$general_disk"
    awk -F '\t' 'NR > 1 {n[$1]++} END {for (status in n) print n[status], status}' "$hash_preview"
}

apply_hashes() {
    preview_hashes
    checkpoint_step "$hash_results" php "$planner" hash-apply "$site" "$lookup" "$general_disk"
    checkpoint_step "$hash_plan" php "$planner" plan "$site" "$lookup" "$general_disk"
    awk -F '\t' 'NR > 1 {n[$1]++} END {for (status in n) print n[status], status}' "$hash_results"
}

select_review() {
    if [[ -f $hash_plan ]]; then
        source_plan=$hash_plan
        review_plan=$run/06-review-after-hashes.tsv
    else
        source_plan=$plan
        review_plan=$run/06-review-keepers.tsv
    fi
    require_file "$source_plan" plan
}

prepare_review() {
    select_review
    checkpoint_step "$review_plan" cat -- "$source_plan"
    awk -F '\t' '
        $1 == "REVIEW" { groups++; copies += split($6, ids, ",") - 1 }
        END { printf "%d groups and %d extra copies available for review.\n", groups, copies }
    ' "$source_plan"
    printf 'Review %s and change REVIEW to APPROVE for the groups you want.\n' "$review_plan"
}

verify_decisions() {
    select_review
    require_file "$review_plan" review
    if ! awk -F '\t' '
        FNR == 1 { if (NR == 1) header = $0; else if ($0 != header) invalid = 1; next }
        {
            entry = $0
            sub(/^[^\t]*\t/, "", entry)
            if (NR == FNR) {
                decisions[entry] = $1
                source_rows++
            } else {
                review_rows++
                if (!(entry in decisions) || seen[entry]++ ||
                    ($1 != decisions[entry] && !($1 == "APPROVE" && decisions[entry] == "REVIEW"))) invalid = 1
            }
        }
        END { exit (invalid || source_rows != review_rows) }
    ' "$source_plan" "$review_plan"; then
        fail 'The review file differs from its plan. Change only REVIEW to APPROVE in column one.'
    fi
    local digest
    digest=$(sha256sum < "$review_plan")
    review_digest=${digest%% *}
}

check_approved() {
    verify_decisions
    local log digest
    log=$(mktemp -- "$run/.06-check.XXXXXX")
    if php "$planner" check-test "$site" "$review_plan" > "$log" 2>&1; then
        digest=$(sha256sum < "$review_plan")
        [[ ${digest%% *} == "$review_digest" ]] || fail 'The review file changed during the check.'
        mv -T -- "$log" "$run/06-check.log"
        local marker
        marker=$(mktemp -- "$run/.06-checked.XXXXXX")
        printf '%s\n' "$review_digest" > "$marker"
        mv -T -- "$marker" "$run/.06-checked"
        cat -- "$run/06-check.log"
    else
        mv -T -- "$log" "$run/06-check-failed.log"
        cat -- "$run/06-check-failed.log" >&2
        exit 1
    fi
}

merge_approved() {
    verify_decisions
    require_file "$run/.06-checked" check
    [[ $(< "$run/.06-checked") == "$review_digest" ]] ||
        fail 'The review file changed after verification. Run check again.'

    local applied_plan=$run/07-approved-plan.tsv log=$run/07-merge.log digest
    checkpoint_step "$applied_plan" cat -- "$review_plan"
    digest=$(sha256sum < "$applied_plan")
    [[ ${digest%% *} == "$review_digest" ]] ||
        fail 'This merge checkpoint already belongs to a different approval file.'
    mkdir -p -- "$run/07-recovery"
    if checkpoint_step "$log" php "$planner" apply-test "$site" "$applied_plan" "$run/07-recovery"; then
        cat -- "$log"
    else
        cat -- "$log.partial" >&2
        exit 1
    fi
}

printf 'Run checkpoint %s\n' "$run"
case $command in
    preview) export_paths; lookup_ids; plan_keepers; preview_hashes; prepare_review ;;
    export) export_paths ;;
    lookup) lookup_ids ;;
    plan) plan_keepers ;;
    hash-preview) preview_hashes ;;
    hash-apply) apply_hashes; prepare_review ;;
    review) prepare_review ;;
    check) check_approved ;;
    apply) merge_approved ;;
esac
