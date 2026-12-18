#!/bin/sh
# The synthetic base of the browser trials, in the PostgreSQL container of Docker Compose (README.md).
#   sh tests/browser/base.sh create            create the base if it does not exist
#   sh tests/browser/base.sh seed [options]    fill it with seed.php (--today=YYYY-MM-DD, --demo), then save it
#   sh tests/browser/base.sh save              keep a copy of it (the model the journeys start from)
#   sh tests/browser/base.sh restore           put the copy back (each journey does it)
#   sh tests/browser/base.sh drop              remove the base and its copy
# Settings: SB_DB (default simplebudget_essai; its name must end with _essai), SB_COMPOSE (arguments given to
# docker compose, e.g. "-p sb-essai --env-file .env.essai"), SB_SEED_IN=container to run seed.php in the
# application container instead of with the PHP of this machine.
set -eu

here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../.." && pwd)
db=${SB_DB:-simplebudget_essai}
model="${db%_essai}_modele_essai"
user=${DB_USERNAME:-simplebudget}

case "$db" in
  *[!a-z0-9_]*) echo "Refus : le nom de base « $db » ne doit contenir que a-z, 0-9 et _." >&2; exit 1 ;;
  *_essai) ;;
  *) echo "Refus : la base « $db » ne finit pas par _essai." >&2; exit 1 ;;
esac
if [ -n "${SB_COMPOSE:-}" ] && [ "${SB_SEED_IN:-host}" != container ]; then
  # The PHP of this machine would reach the database of .env, not the one of this Docker project.
  echo "Refus : avec SB_COMPOSE, il faut aussi SB_SEED_IN=container." >&2; exit 1
fi

compose() {
  # shellcheck disable=SC2086 # SB_COMPOSE holds several arguments on purpose.
  (cd "$root" && docker compose ${SB_COMPOSE:-} "$@")
}
sql() {
  compose exec -T db psql -U "$user" -d postgres -qAt -c "$1"
}
quiet() {
  # Nobody may stay connected to a base that is dropped or copied.
  sql "select pg_terminate_backend(pid) from pg_stat_activity where datname in ('$db', '$model') and pid <> pg_backend_pid();" >/dev/null
}
exists() {
  [ "$(sql "select 1 from pg_database where datname = '$1'")" = "1" ]
}

action=${1:-}
[ $# -gt 0 ] && shift
case "$action" in
  create)
    exists "$db" || compose exec -T db createdb -U "$user" "$db"
    ;;
  seed)
    if [ "${SB_SEED_IN:-host}" = container ]; then
      used=$(compose exec -T app printenv DB_DATABASE)
      [ "$used" = "$db" ] || { echo "Refus : l'application du conteneur utilise « $used », pas SB_DB=« $db »." >&2; exit 1; }
    fi
    exists "$db" || compose exec -T db createdb -U "$user" "$db"
    mkdir -p "$here/out/files"
    if [ "${SB_SEED_IN:-host}" = container ]; then
      compose cp "$here/seed.php" app:/tmp/simplebudget-seed.php
      compose exec -T app php -d memory_limit=1G /tmp/simplebudget-seed.php --erase --app=/var/www/html --files=/tmp/simplebudget-essai "$@"
      compose cp app:/tmp/simplebudget-essai/. "$here/out/files/"
    else
      (cd "$root" && DB_DATABASE="$db" php -d memory_limit=1G "$here/seed.php" --erase --files="$here/out/files" "$@")
    fi
    sh "$0" save
    ;;
  save)
    # A page still open on the application may reconnect between these two steps: createdb then fails
    # ("being accessed by other users"); run it again.
    quiet
    sql "drop database if exists $model;" >/dev/null
    compose exec -T db createdb -U "$user" -T "$db" "$model"
    ;;
  restore)
    exists "$model" || { echo "Aucune copie : lancer d'abord « base.sh seed »." >&2; exit 1; }
    quiet
    sql "drop database if exists $db;" >/dev/null
    compose exec -T db createdb -U "$user" -T "$model" "$db"
    ;;
  drop)
    quiet
    sql "drop database if exists $db;" >/dev/null
    sql "drop database if exists $model;" >/dev/null
    ;;
  *)
    sed -n '2,10p' "$0" >&2
    exit 2
    ;;
esac
