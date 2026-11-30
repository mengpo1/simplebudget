#!/usr/bin/env bash
# Checks the local tools and installs the Git hooks.
# Touches only this repository's Git config (never the global configuration).
set -euo pipefail
cd "$(dirname "$0")/../.."
status=0

report() { # report <tool> <yes|note-if-absent> <version command...>
  local tool=$1 required=$2
  shift 2
  if command -v "$tool" >/dev/null 2>&1; then
    printf '  %-9s %s\n' "$tool" "$("$@" 2>/dev/null | grep -v '^$' | head -1)"
  elif [ "$required" = yes ]; then
    printf '  %-9s MANQUANT (requis)\n' "$tool"
    status=1
  else
    printf '  %-9s absent — %s\n' "$tool" "$required"
  fi
}

echo "Système : $(uname -srm)"
echo "Harnais (requis) :"
report git yes git --version
report make yes make --version
report python3 yes python3 --version
echo "Application (requis à partir du LOT-01) :"
report php "PHP ≥ 8.3 attendu" php --version
report composer "requis pour Laravel" composer --version --no-plugins
report psql "PostgreSQL attendu" psql --version
report node "requis pour les assets et Playwright" node --version
report docker "requis pour le déploiement" docker --version
echo "Facultatif :"
report claude "contrôles Claude Code non exécutables" claude --version
report shellcheck "lint shell réduit à la syntaxe" shellcheck --version

if git rev-parse --git-dir >/dev/null 2>&1; then
  git config core.hooksPath harness/hooks
  echo "Hooks Git installés (core.hooksPath=harness/hooks)."
else
  echo "Pas un dépôt Git : hooks non installés." >&2
  status=1
fi
exit "$status"
