#!/usr/bin/env bash
# Shared helpers for local duplicate-processing checkpoints.

checkpoint_open() {
    local directory=$1 stage=$2 input=$3
    local identity="$stage $input" marker="$1/.duplicate-checkpoint"
    local mode entry
    if [[ ! -e $directory && ! -L $directory ]]; then
        (umask 077; mkdir -- "$directory") || return 1
    fi
    if [[ ! -d $directory || -L $directory || ! -O $directory || ! -w $directory ]]; then
        printf 'Cannot use checkpoint directory: %s\n' "$directory" >&2
        return 1
    fi
    mode=$(stat -c '%a' -- "$directory") || return 1
    if (( 8#$mode & 077 )); then
        printf 'Checkpoint directory must be private: %s\n' "$directory" >&2
        return 1
    fi
    exec {checkpoint_lock_fd}< "$directory"
    if ! flock -n "$checkpoint_lock_fd"; then
        printf 'Checkpoint is already in use: %s\n' "$directory" >&2
        return 1
    fi
    if [[ -e $marker || -L $marker ]]; then
        if [[ ! -f $marker || -L $marker || $(< "$marker") != "$identity" ]]; then
            printf 'Checkpoint inputs have changed. Start a new run instead: %s\n' "$directory" >&2
            return 1
        fi
    else
        entry=$(find -P "$directory" -mindepth 1 -maxdepth 1 -print -quit) || return 1
        if [[ -n $entry ]]; then
            printf 'Expected an empty checkpoint directory: %s\n' "$directory" >&2
            return 1
        fi
        (umask 077; set -o noclobber; printf '%s\n' "$identity" > "$marker") || return 1
    fi
}

checkpoint_step() {
    local output=$1 partial=$1.partial
    shift
    if [[ -e $output || -L $output ]]; then
        if [[ ! -f $output || -L $output || ! -O $output ]]; then
            printf 'Unexpected checkpoint file: %s\n' "$output" >&2
            return 1
        fi
        printf 'Reusing %s\n' "${output##*/}" >&2
        return 0
    fi
    if [[ -e $partial || -L $partial ]]; then
        if [[ ! -f $partial || -L $partial || ! -O $partial || $(stat -c '%h' -- "$partial") != 1 ]]; then
            printf 'Unexpected partial checkpoint file: %s\n' "$partial" >&2
            return 1
        fi
    fi
    printf 'Building %s\n' "${output##*/}" >&2
    (umask 077; "$@" > "$partial") || return
    mv -T -- "$partial" "$output"
}

dedup_step_open() {
    step_run=$(realpath -m -- "$1")
    if [[ -L $1 || $step_run == */.duplicate-scan-* ]]; then
        printf 'Use a separate run directory for these steps.\n' >&2
        return 2
    fi
    checkpoint_open "$step_run" bitrix-dedup-individual-steps-v1 run
}

dedup_step_require() {
    if [[ ! -f $1 || -L $1 || ! -r $1 ]]; then
        printf 'Missing %s. Run %s first.\n' "${1##*/}" "$2" >&2
        return 1
    fi
}

dedup_step_site() {
    step_site=$(realpath -e -- "$1")
    if [[ ! -f $step_site/bitrix/modules/main/include/prolog_before.php ]]; then
        printf 'Expected the Bitrix site document root.\n' >&2
        return 2
    fi
    checkpoint_step "$step_run/.site-root" printf '%s\n' "$step_site"
    if [[ $(< "$step_run/.site-root") != "$step_site" ]]; then
        printf 'This run is already tied to another Bitrix site.\n' >&2
        return 1
    fi
}

dedup_step_approval() {
    local plan=$step_run/04-keeper-plan.tsv
    if [[ -f $step_run/05b-registered-hashes.tsv ]]; then
        plan=$step_run/04-keeper-plan-after-hashes.tsv
    fi
    dedup_step_require "$plan" 04-plan-keepers.sh || return
    step_approval=$(realpath -e -- "$1") || return
    if ! awk -F '\t' '
        FNR == 1 { if (NR == 1) header = $0; else if ($0 != header) invalid = 1; next }
        {
            entry = $0
            sub(/^[^\t]*\t/, "", entry)
            if (NR == FNR) {
                decisions[entry] = $1
                plan_rows++
            } else {
                review_rows++
                if (!(entry in decisions) || seen[entry]++ ||
                    ($1 != decisions[entry] && !($1 == "APPROVE" && decisions[entry] == "REVIEW"))) invalid = 1
            }
        }
        END { exit (invalid || plan_rows != review_rows) }
    ' "$plan" "$step_approval"; then
        printf 'Copy the current plan and change only REVIEW to APPROVE in column one.\n' >&2
        return 1
    fi
    step_approval_hash=$(sha256sum < "$step_approval")
}
