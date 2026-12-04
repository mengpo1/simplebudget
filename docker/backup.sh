#!/usr/bin/env bash
# Technical backup of a SimpleBudget installation: the whole PostgreSQL database, dumped by pg_dump (custom
# format) inside the database container, then encrypted on this host with an OpenPGP public key.
#
#   docker/backup.sh          run from the directory of the installation (by hand, cron or a systemd timer)
#
# Settings (environment variables):
#   SIMPLEBUDGET_COMPOSE         Compose command of the installation, with its file of variables, for instance
#                                "docker compose --env-file /etc/simplebudget/production.env -f compose.production.yaml"
#                                (default: docker compose -f compose.production.yaml, which only works when the
#                                required variables of the stack are in the environment)
#   SIMPLEBUDGET_DB_CONTAINER    name of the database container, instead of Compose (Portainer)
#   BACKUP_DIR                   where the backups go (default: ./backups)
#   BACKUP_KEEP                  number of backups kept (default: 14)
#   BACKUP_PUBLIC_KEY            file holding the OpenPGP public key the backups are encrypted for
#   BACKUP_UNENCRYPTED=yes       accept a backup in clear when no public key is given
#
# This host only ever holds the public key: the private key stays elsewhere and comes back to restore.
# Not in a backup: the data of the sessions and cache tables, and every secret of the installation (APP_KEY,
# passwords of the database), which are kept apart.
# Exit codes: 0 done; 1 failed (the step is in BACKUP_DIR/backup.log); 2 refused (settings, missing tool).
# Needs: bash, docker, flock, sha256sum, and gpg for an encrypted backup.
set -euo pipefail
umask 077

read -r -a COMPOSE <<< "${SIMPLEBUDGET_COMPOSE:-docker compose -f compose.production.yaml}"
DB_CONTAINER=${SIMPLEBUDGET_DB_CONTAINER:-}
BACKUP_DIR=${BACKUP_DIR:-./backups}
BACKUP_KEEP=${BACKUP_KEEP:-14}
PUBLIC_KEY=${BACKUP_PUBLIC_KEY:-}
# The dump in clear, inside the database container, for the time of one run.
REMOTE_DUMP=/tmp/simplebudget-backup.dump
ARCHIVE_NAME='^simplebudget-[0-9]{8}T[0-9]{6}Z\.dump(\.gpg)?$'

step=settings
logging=no
locked=no
gpg_home=

say() { printf '%s\n' "$*"; }

log() { printf '%s %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >> "$BACKUP_DIR/backup.log"; }

refuse() {
    printf 'backup: %s\n' "$*" >&2
    exit 2
}

# Runs a command in the database container; its standard input is passed on.
db() { docker exec -i "$DB_CONTAINER" "$@"; }

finish() {
    local status=$?
    trap - EXIT
    if [ -n "$gpg_home" ]; then
        rm -rf "$gpg_home"
    fi
    if [ "$locked" = yes ]; then
        rm -f "$BACKUP_DIR"/*.partial
        if [ -n "$DB_CONTAINER" ]; then
            db rm -f "$REMOTE_DUMP" < /dev/null > /dev/null 2>&1 || true
        fi
    fi
    # Whatever the failing tool answered, a failure past the settings is code 1 (a signal keeps its own).
    if [ "$status" -ne 0 ] && [ "$step" != settings ] && [ "$status" -lt 128 ]; then
        status=1
    fi
    if [ "$status" -ne 0 ]; then
        if [ "$logging" = yes ]; then
            log "FAILED step=$step"
        fi
        printf "backup: échec à l'étape « %s » (code %s) ; aucune sauvegarde n'a été ajoutée.\n" "$step" "$status" >&2
    fi
    exit "$status"
}
trap finish EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

for tool in docker flock sha256sum; do
    command -v "$tool" > /dev/null || refuse "outil manquant sur cet hôte : $tool."
done
mkdir -p "$BACKUP_DIR" || refuse "dossier de sauvegarde inutilisable : $BACKUP_DIR."
[ -w "$BACKUP_DIR" ] || refuse "dossier de sauvegarde non inscriptible : $BACKUP_DIR."
logging=yes

[[ $BACKUP_KEEP =~ ^[1-9][0-9]*$ ]] || refuse "BACKUP_KEEP doit être un entier supérieur à zéro."
if [ -n "$PUBLIC_KEY" ]; then
    [ -r "$PUBLIC_KEY" ] || refuse "clé publique illisible : $PUBLIC_KEY."
    command -v gpg > /dev/null || refuse "outil manquant sur cet hôte : gpg (GnuPG)."
    extension=dump.gpg
elif [ "${BACKUP_UNENCRYPTED:-}" = yes ]; then
    say "AVERTISSEMENT : sauvegarde NON chiffrée (BACKUP_UNENCRYPTED=yes) : toutes les données y sont lisibles." >&2
    extension=dump
else
    refuse "aucune clé publique (BACKUP_PUBLIC_KEY) : une sauvegarde non chiffrée exige BACKUP_UNENCRYPTED=yes."
fi

step=lock
exec 9> "$BACKUP_DIR/.lock"
flock --nonblock 9 || {
    say "backup: une autre sauvegarde est en cours dans $BACKUP_DIR." >&2
    exit 1
}
locked=yes

# What an interrupted run may have left behind: an unfinished file here, the dump in clear in the container.
step=container
rm -f "$BACKUP_DIR"/*.partial
if [ -z "$DB_CONTAINER" ]; then
    DB_CONTAINER=$("${COMPOSE[@]}" ps --quiet db) || {
        say "backup: commande Compose inutilisable : ${COMPOSE[*]} (si elle réclame des variables, donnez-lui le fichier de l'installation par --env-file, dans SIMPLEBUDGET_COMPOSE)." >&2
        exit 1
    }
    [ -n "$DB_CONTAINER" ] || {
        say "backup: conteneur « db » introuvable ou arrêté (commande : ${COMPOSE[*]})." >&2
        exit 1
    }
fi
db rm -f "$REMOTE_DUMP" < /dev/null

fingerprint=
if [ -n "$PUBLIC_KEY" ]; then
    step=key
    gpg_home=$(mktemp -d)
    gpg=(gpg --batch --quiet --no-options --homedir "$gpg_home")
    keys=$("${gpg[@]}" --show-keys --with-colons "$PUBLIC_KEY")
    if grep --quiet '^sec:' <<< "$keys"; then
        say "backup: $PUBLIC_KEY contient une clé PRIVÉE : seule la clé publique doit se trouver sur ce serveur." >&2
        exit 1
    fi
    fingerprint=$(awk -F: '$1 == "fpr" { print $10; exit }' <<< "$keys")
    # Fails now, before the dump, when the key cannot encrypt (no encryption subkey, expired, revoked).
    "${gpg[@]}" --recipient-file "$PUBLIC_KEY" --output /dev/null --encrypt < /dev/null
fi

step=dump
# A backup is named after the moment its dump starts: what it holds is the database as it was then.
name="simplebudget-$(date -u +%Y%m%dT%H%M%SZ).$extension"
if [ -e "$BACKUP_DIR/$name" ]; then
    say "backup: $name existe déjà." >&2
    exit 1
fi
# shellcheck disable=SC2016 # expanded by the shell of the container, which knows the database and its user
db sh -c 'umask 077 && exec pg_dump --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" --format=custom \
    --exclude-table-data=public.sessions --exclude-table-data=public.cache --exclude-table-data=public.cache_locks \
    --file "$1"' sh "$REMOTE_DUMP" < /dev/null

step=verify
# The whole archive is read back: its table of contents, then every block of data.
db pg_restore --list "$REMOTE_DUMP" < /dev/null > /dev/null
db pg_restore --file=/dev/null "$REMOTE_DUMP" < /dev/null
# shellcheck disable=SC2016
postgres_version=$(db sh -c 'exec psql --no-psqlrc --tuples-only --no-align --username "$POSTGRES_USER" \
    --dbname "$POSTGRES_DB" --command "SHOW server_version"' < /dev/null)
postgres_version=${postgres_version%% *}

step=transfer
if [ -n "$PUBLIC_KEY" ]; then
    # pg_dump has already compressed the data.
    db cat "$REMOTE_DUMP" < /dev/null \
        | "${gpg[@]}" --compress-algo none --recipient-file "$PUBLIC_KEY" --output "$BACKUP_DIR/$name.partial" --encrypt
else
    db cat "$REMOTE_DUMP" < /dev/null > "$BACKUP_DIR/$name.partial"
fi
db rm -f "$REMOTE_DUMP" < /dev/null

step=checksum
checksum=$(sha256sum < "$BACKUP_DIR/$name.partial")
checksum=${checksum%% *}
size=$(wc -c < "$BACKUP_DIR/$name.partial")
size=${size//[!0-9]/}
[ "$size" -gt 0 ]
printf '%s  %s\n' "$checksum" "$name" > "$BACKUP_DIR/$name.sha256.partial"

# Only a complete backup ever bears a final name.
step=publish
mv "$BACKUP_DIR/$name.partial" "$BACKUP_DIR/$name"
mv "$BACKUP_DIR/$name.sha256.partial" "$BACKUP_DIR/$name.sha256"

# After a success only: the oldest backups beyond BACKUP_KEEP go, each with its checksum.
step=rotation
archives=()
for file in "$BACKUP_DIR"/simplebudget-*; do
    file=${file##*/}
    if [[ $file =~ $ARCHIVE_NAME ]]; then
        archives+=("$file")
    fi
done
sorted=$(printf '%s\n' "${archives[@]}" | LC_ALL=C sort)
excess=$((${#archives[@]} - BACKUP_KEEP))
removed=0
while IFS= read -r file; do
    if [ "$removed" -lt "$excess" ]; then
        rm -f "$BACKUP_DIR/$file" "$BACKUP_DIR/$file.sha256"
        removed=$((removed + 1))
    fi
done <<< "$sorted"

if [ -n "$PUBLIC_KEY" ]; then
    log "OK file=$name size=$size sha256=$checksum postgres=$postgres_version encryption=openpgp key=$fingerprint removed=$removed"
else
    log "OK file=$name size=$size sha256=$checksum postgres=$postgres_version encryption=none WARNING=unencrypted removed=$removed"
fi
say "Sauvegarde terminée : $BACKUP_DIR/$name ($size octets, SHA-256 $checksum)."
