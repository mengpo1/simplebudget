#!/usr/bin/env bash
# Fetches the upstream reference projects, read-only, at the commits pinned in docs/UPSTREAM.md.
# Usage: upstream_fetch.sh [target-dir]   (default: $UPSTREAM_DIR, else ../upstream — outside this repository)
# Push is disabled on every clone: upstream repositories are never modified.
set -euo pipefail
cd "$(dirname "$0")/../.."
target=${1:-${UPSTREAM_DIR:-../upstream}}
pins=$(grep -E '^\| *[a-z0-9-]+ *\| *https://github\.com/[^ |]+ *\|[^|]*\| *[0-9a-f]{40} *\|' docs/UPSTREAM.md) || {
  echo "upstream: aucun commit épinglé trouvé dans docs/UPSTREAM.md" >&2
  exit 1
}
mkdir -p "$target"
while IFS='|' read -r _ name url _ commit _; do
  name=${name// /} url=${url// /} commit=${commit// /}
  dir="$target/$name"
  if [ "$(git -C "$dir" rev-parse HEAD 2>/dev/null || true)" = "$commit" ]; then
    echo "upstream: $name déjà présent à $commit"
    continue
  fi
  if [ -e "$dir" ]; then
    echo "upstream: $dir existe à un autre commit — à traiter manuellement" >&2
    exit 1
  fi
  git init -q "$dir"
  git -C "$dir" remote add origin "$url"
  git -C "$dir" remote set-url --push origin "DISABLED-upstream-is-read-only"
  GIT_LFS_SKIP_SMUDGE=1 git -C "$dir" fetch -q --depth 1 origin "$commit"
  git -C "$dir" checkout -q FETCH_HEAD
  echo "upstream: $name @ $commit"
done <<< "$pins"
