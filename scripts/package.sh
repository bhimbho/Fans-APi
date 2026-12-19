#!/usr/bin/env bash
# Builds the submission zip from committed files only: source, lockfiles,
# fixtures, tests and evidence. vendor/, node_modules/, .env and the signing
# rules are not tracked, so they can't end up in it.
#
#   scripts/package.sh Firstname_Lastname
set -euo pipefail

name="${1:?usage: scripts/package.sh Firstname_Lastname}"
cd "$(dirname "$0")/.."

if [ -n "$(git status --porcelain)" ]; then
    echo "Uncommitted changes: commit first, the zip is built from HEAD." >&2
    exit 1
fi

git archive --format=zip --prefix="${name}/" -o "${name}.zip" HEAD
echo "${name}.zip: $(unzip -l "${name}.zip" | tail -1 | awk '{print $2}') files from $(git rev-parse --short HEAD)"
