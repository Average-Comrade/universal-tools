#!/usr/bin/env bash
# Compatibility entry point for stand-alone lookup commands.
set -euo pipefail

tools=$(dirname -- "$(realpath -e -- "${BASH_SOURCE[0]}")")
if [[ ${1:-} == --checkpoint ]]; then
    if (( $# == 4 )) && [[ -n $2 ]]; then
        exec php "$tools/03-lookup-ids.php" --manifest "$3" "$4" "$2"
    fi
elif (( $# == 2 )); then
    exec php "$tools/03-lookup-ids.php" --manifest "$@"
elif (( $# == 1 )) && [[ $1 == -h || $1 == --help ]]; then
    exec php "$tools/03-lookup-ids.php" --help
fi
printf 'Usage: %s [--checkpoint DIRECTORY] SITE_ROOT DUPLICATE_PATHS.tsv\n' "${0##*/}" >&2
exit 2
