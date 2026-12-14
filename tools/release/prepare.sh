#!/usr/bin/env bash
# Cuts a release locally: moves "Unreleased" in CHANGELOG.md under the new version,
# commits only that file and creates the annotated tag vX.Y.Z. It never pushes.
# Usage: tools/release/prepare.sh 0.1.0
set -euo pipefail

version="${1:?usage: prepare.sh X.Y.Z}"
if ! printf '%s' "$version" | grep -Eq '^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z.-]+)?$'; then
    echo "Not a Semantic Version: ${version}" >&2
    exit 1
fi

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"
tag="v${version}"

if [ "$(git rev-parse --abbrev-ref HEAD)" != "main" ]; then
    echo "Releases are cut from main." >&2
    exit 1
fi
if git rev-parse -q --verify "refs/tags/${tag}" >/dev/null; then
    echo "Tag ${tag} already exists." >&2
    exit 1
fi
if ! git diff --quiet -- CHANGELOG.md || ! git diff --cached --quiet; then
    echo "CHANGELOG.md has uncommitted changes, or something else is staged." >&2
    exit 1
fi
git fetch --quiet origin main
if [ "$(git rev-parse HEAD)" != "$(git rev-parse origin/main)" ]; then
    echo "main differs from origin/main: pull or push first, so the tag lands on a commit CI has seen." >&2
    exit 1
fi
if ! grep -q '^## \[Unreleased\]' CHANGELOG.md; then
    echo "CHANGELOG.md has no '## [Unreleased]' heading." >&2
    exit 1
fi

today="$(date +%F)"
tmp="$(mktemp)"
awk -v version="$version" -v today="$today" '
    /^## \[Unreleased\]/ && !done { print; print ""; print "## [" version "] - " today; done = 1; next }
    { print }
' CHANGELOG.md > "$tmp"
mv "$tmp" CHANGELOG.md

tools/release/notes.sh "$version" >/dev/null   # refuses an empty release

git add CHANGELOG.md
git commit --quiet -m "Release ${version}" -- CHANGELOG.md
git tag -a "$tag" -m "Release ${version}"

echo "Created commit and tag ${tag}. Publish with:"
echo "  git push origin main ${tag}"
