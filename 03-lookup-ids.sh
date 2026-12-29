#!/usr/bin/env bash
# Compatibility entry point for existing commands.
set -euo pipefail

tools=$(dirname -- "$(realpath -e -- "${BASH_SOURCE[0]}")")
exec php "$tools/03-lookup-ids.php" "$@"
