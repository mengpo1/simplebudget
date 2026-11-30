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
echo "Application (requis) :"
report php yes php --version
report composer yes composer --version --no-plugins
report docker "requis pour \`make dev\` et pour la base PostgreSQL locale" docker --version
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
[ "$status" -eq 0 ] || exit "$status"

# Application: PHP dependencies, local configuration file and application key (never overwritten).
composer install --no-interaction --no-progress
if [ ! -f .env ]; then
  cp .env.example .env
  php artisan key:generate --ansi
  echo "Fichier .env créé à partir de .env.example, clé d'application générée."
fi
echo "Suite : \`docker compose up -d db\` puis \`make test\`, ou \`make dev\` pour lancer l'application."
