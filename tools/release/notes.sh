#!/usr/bin/env bash
# Prints the CHANGELOG.md section of one released version (without its heading).
# Usage: tools/release/notes.sh 0.1.0
set -euo pipefail

version="${1:?usage: notes.sh X.Y.Z}"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

notes="$(awk -v heading="## [${version}]" '
    index($0, heading) == 1 { found = 1; next }
    found && /^## \[/       { exit }
    found                   { print }
' "${root}/CHANGELOG.md")"

if [ -z "$(printf '%s' "$notes" | tr -d '[:space:]')" ]; then
    echo "CHANGELOG.md has no section '## [${version}]' with content." >&2
    exit 1
fi

printf '%s\n' "$notes"
