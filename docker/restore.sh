#!/usr/bin/env bash
# Restoration of a SimpleBudget backup (docker/backup.sh), from the command line only and in two stages: the
# backup is first loaded into a new database beside the one in service, which is only replaced afterwards, by a
# renaming, on an explicit confirmation. The replaced database is kept: nothing in service is ever dropped.
#
#   docker/restore.sh verify <file>              checksum, decryption, the whole archive read back
#   docker/restore.sh load [--replace] <file>    verify, then load into the waiting database <database>_restore
#                                                (--replace: an existing waiting database is dropped first)
#   docker/restore.sh switch [--confirm=<project>/<database>]
#                                                put the waiting database in service; the one in service is kept
#                                                as <database>_replaced_<UTC time>, in lower case as PostgreSQL
#                                                writes an unquoted name
#   docker/restore.sh rollback [--confirm=<project>/<database>]
#                                                put the most recent replaced database back in service
#
# Run from the directory of the installation. Settings (environment variables):
#   SIMPLEBUDGET_COMPOSE          Compose command of the installation, with its file of variables, for instance
#                                 "docker compose --env-file /etc/simplebudget/production.env -f compose.production.yaml"
#                                 (default: docker compose -f compose.production.yaml, which only works when the
#                                 required variables of the stack are in the environment)
#   SIMPLEBUDGET_DB_CONTAINER and SIMPLEBUDGET_APP_CONTAINER
#                                 names of the two containers, instead of Compose (Portainer)
#   GNUPGHOME                     keyring holding the private key, when it is not the default one of gpg
# The private key is only ever used by gpg itself. The file <file>.sha256 must stand beside the backup.
#
# Exit codes: 0 done; 1 failed; 2 refused (usage, settings, missing tool); 10 checksum absent or wrong;
# 11 private key absent or wrong; 12 archive unreadable; 13 waiting database already there; 14 no waiting or
# replaced database fit to be put in service; 15 backup of a more recent version; 16 confirmation refused;
# 17 application not healthy after the renaming.
# Needs: bash, docker, sha256sum, and gpg for an encrypted backup.
set -euo pipefail
umask 077

read -r -a COMPOSE <<< "${SIMPLEBUDGET_COMPOSE:-docker compose -f compose.production.yaml}"
DB_CONTAINER=${SIMPLEBUDGET_DB_CONTAINER:-}
APP_CONTAINER=${SIMPLEBUDGET_APP_CONTAINER:-}
# The archive in clear, inside the database container, for the time of one run.
REMOTE_DUMP=/tmp/simplebudget-restore.dump
# A waiting database bears this mark (its comment) once its loading has ended well.
MARK=simplebudget-restore

work=
remote_dump=no
refused=no
stopped=no  # yes between the stop of the application by an exchange and its start
replaced_as=

say() { printf '%s\n' "$*"; }

die() {
    local code=$1
    shift
    printf 'restore: %s\n' "$*" >&2
    refused=yes
    exit "$code"
}

usage() {
    refused=yes
    cat >&2 << 'EOF'
Usage :
  docker/restore.sh verify <fichier>
  docker/restore.sh load [--replace] <fichier>
  docker/restore.sh switch [--confirm=<projet>/<base>]
  docker/restore.sh rollback [--confirm=<projet>/<base>]
EOF
    exit 2
}

# Runs a command in the database container; its standard input is passed on.
db() { docker exec -i "$DB_CONTAINER" "$@"; }

# sql <database> <statement>...: rows without header nor alignment; stops at the first error.
sql() {
    local database=$1 statement arguments=()
    shift
    for statement in "$@"; do
        arguments+=(--command "$statement")
    done
    db psql --no-psqlrc --quiet --tuples-only --no-align --set ON_ERROR_STOP=1 \
        --username "$DB_USER" --dbname "$database" "${arguments[@]}" < /dev/null
}

finish() {
    local status=$?
    trap - EXIT
    trap '' HUP INT TERM # nothing interrupts the cleaning, least of all the start of an application left stopped
    if [ -n "$work" ]; then
        rm -rf "$work"
    fi
    if [ "$remote_dump" = yes ]; then
        db rm -f "$REMOTE_DUMP" < /dev/null > /dev/null 2>&1 || true
    fi
    # An exchange that ends between the stop of the application and its start (signal, failure) never leaves it
    # stopped: stopping again waits for a stop still under way, then it is started and the state is told.
    if [ "$stopped" = yes ]; then
        printf "restore: relance de l'application…\n" >&2 || true
        docker stop "$APP_CONTAINER" > /dev/null 2>&1 || true
        if docker start "$APP_CONTAINER" > /dev/null 2>&1; then
            printf "restore: l'application est relancée.\n" >&2 || true
        else
            printf "restore: l'application est restée arrêtée ; relancez-la : docker start %s\n" "$APP_CONTAINER" >&2 || true
        fi
        if [ "$status" -ge 128 ]; then
            case $(sql postgres "SELECT count(*) FROM pg_database WHERE datname = '$replaced_as'" 2> /dev/null || true) in
                0) printf "restore: interrompu avant l'échange des bases : la base en service est inchangée.\n" >&2 || true ;;
                1) printf "restore: interrompu après l'échange des bases : la précédente est conservée sous le nom %s (« rollback » la remet en service).\n" "$replaced_as" >&2 || true ;;
                *) printf "restore: interrompu ; l'état des bases n'a pas pu être lu : cherchez une base %s.\n" "$replaced_as" >&2 || true ;;
            esac
        fi
    fi
    # Whatever a failing tool answered, a failure this script did not name is code 1 (a signal keeps its own).
    if [ "$status" -ne 0 ] && [ "$refused" = no ] && [ "$status" -lt 128 ]; then
        printf 'restore: échec inattendu (code %s).\n' "$status" >&2
        status=1
    fi
    exit "$status"
}
trap finish EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# Finds the containers, then the database and its user, which the database container knows.
resolve() {
    local identity
    command -v docker > /dev/null || die 2 "outil manquant sur cet hôte : docker."
    if [ -z "$DB_CONTAINER" ]; then
        DB_CONTAINER=$("${COMPOSE[@]}" ps --quiet db) || die 2 "commande Compose inutilisable : ${COMPOSE[*]} (si elle réclame des variables, donnez-lui le fichier de l'installation par --env-file, dans SIMPLEBUDGET_COMPOSE)."
        [ -n "$DB_CONTAINER" ] || die 2 "conteneur « db » introuvable ou arrêté (commande : ${COMPOSE[*]})."
        APP_CONTAINER=$("${COMPOSE[@]}" ps --all --quiet app)
    fi
    # shellcheck disable=SC2016 # expanded by the shell of the container
    identity=$(db sh -c 'printf "%s\n%s\n" "$POSTGRES_USER" "$POSTGRES_DB"' < /dev/null) \
        || die 2 "conteneur de la base injoignable : $DB_CONTAINER."
    {
        read -r DB_USER
        read -r DB_NAME
    } <<< "$identity"
    [ -n "$DB_USER" ] || die 2 "utilisateur de la base inconnu du conteneur $DB_CONTAINER (POSTGRES_USER)."
    # Database names are written as they are in the statements below, and get a suffix of 26 characters.
    [[ $DB_NAME =~ ^[a-z_][a-z0-9_]{0,36}$ ]] \
        || die 2 "nom de base inattendu : « $DB_NAME » (minuscules, chiffres et « _ », 37 caractères au plus)."
    STAGING=${DB_NAME}_restore
    PROJECT=$(docker inspect --format '{{ index .Config.Labels "com.docker.compose.project" }}' "$DB_CONTAINER")
    DB_CONTAINER_NAME=$(docker inspect --format '{{ .Name }}' "$DB_CONTAINER")
    DB_CONTAINER_NAME=${DB_CONTAINER_NAME#/}
    [ -n "$PROJECT" ] || PROJECT=$DB_CONTAINER_NAME
}

require_application() {
    [ -n "$APP_CONTAINER" ] \
        || die 2 "conteneur de l'application inconnu : SIMPLEBUDGET_APP_CONTAINER accompagne SIMPLEBUDGET_DB_CONTAINER."
    APP_CONTAINER_NAME=$(docker inspect --format '{{ .Name }}' "$APP_CONTAINER") \
        || die 2 "conteneur de l'application introuvable : $APP_CONTAINER."
    APP_CONTAINER_NAME=${APP_CONTAINER_NAME#/}
}

database_exists() { [ -n "$(sql postgres "SELECT 1 FROM pg_database WHERE datname = '$1'")" ]; }

mark_of() { sql postgres "SELECT shobj_description(oid, 'pg_database') FROM pg_database WHERE datname = '$1'"; }

# summary <database>: what an administrator recognises an installation by.
summary() {
    local table label count text=
    for table in users:utilisateurs households:foyers accounts:comptes transactions:transactions; do
        label=${table#*:}
        count=$(sql "$1" "SELECT count(*) FROM public.${table%%:*}" 2> /dev/null) || count='?'
        text+="${text:+, }$label $count"
    done
    printf '%s' "$text"
}

# Checks the backup, then leaves its archive in clear at $REMOTE_DUMP in the database container.
verify() {
    local file=$1 name expected actual listing archive_version server_version failed
    [ -f "$file" ] || die 2 "fichier introuvable : $file."
    name=${file##*/}
    [[ $name == *.dump || $name == *.dump.gpg ]] || die 2 "fichier inattendu : une sauvegarde se termine par .dump.gpg ou .dump."
    command -v sha256sum > /dev/null || die 2 "outil manquant sur cet hôte : sha256sum."

    [ -f "$file.sha256" ] || die 10 "somme SHA-256 absente : le fichier $file.sha256 doit accompagner la sauvegarde."
    read -r expected _ < "$file.sha256" || true
    actual=$(sha256sum < "$file")
    CHECKSUM=${actual%% *}
    [ "$CHECKSUM" = "$expected" ] || die 10 "somme SHA-256 incorrecte : la sauvegarde est corrompue ou incomplète."
    say "Somme SHA-256 correcte."

    db rm -f "$REMOTE_DUMP" < /dev/null
    remote_dump=yes
    if [[ $name == *.gpg ]]; then
        command -v gpg > /dev/null || die 2 "outil manquant sur cet hôte : gpg (GnuPG)."
        work=$(mktemp -d)
        # Only the exit code of gpg tells a sound decryption: on a damaged file it may write every byte and
        # report DECRYPTION_OKAY in its status lines before it fails.
        # shellcheck disable=SC2016
        if gpg --batch --status-file "$work/status" --decrypt -- "$file" | db sh -c 'umask 077 && cat > "$1"' sh "$REMOTE_DUMP"; then
            say "Déchiffrement réussi."
        else
            failed=("${PIPESTATUS[@]}")
            if [ "${failed[0]}" -eq 0 ]; then
                die 1 "copie de l'archive vers le conteneur de la base impossible."
            elif grep --quiet --no-messages NO_SECKEY "$work/status"; then
                die 11 "clé privée absente ou incorrecte : gpg ne détient pas la clé pour laquelle cette sauvegarde est chiffrée."
            fi
            die 12 "archive illisible : le déchiffrement échoue, la sauvegarde est corrompue ou tronquée."
        fi
    else
        # shellcheck disable=SC2016
        db sh -c 'umask 077 && cat > "$1"' sh "$REMOTE_DUMP" < "$file" \
            || die 1 "copie de l'archive vers le conteneur de la base impossible."
    fi

    listing=$(db pg_restore --list "$REMOTE_DUMP" < /dev/null) \
        || die 12 "archive illisible : ce n'est pas une archive pg_dump complète."
    db pg_restore --file=/dev/null "$REMOTE_DUMP" < /dev/null \
        || die 12 "archive illisible : ses données ne peuvent pas être relues en entier."
    ARCHIVE_DATE=$(sed -n 's/^; Archive created at //p' <<< "$listing")
    archive_version=$(sed -n 's/^; *Dumped from database version: //p' <<< "$listing")
    server_version=$(sql postgres "SHOW server_version")
    [[ ${archive_version%%.*} =~ ^[0-9]+$ ]] || die 12 "archive illisible : version de PostgreSQL inconnue."
    [ "${archive_version%%.*}" -le "${server_version%%.*}" ] \
        || die 15 "sauvegarde d'une version plus récente : archive de PostgreSQL $archive_version, serveur $server_version."
    say "Archive lisible en entier : créée le $ARCHIVE_DATE, PostgreSQL $archive_version (serveur : $server_version)."
}

load() {
    local file=$1 replace=$2 known archived unknown pending
    require_application
    if database_exists "$STAGING" && [ "$replace" != yes ]; then
        die 13 "la base d'attente $STAGING existe déjà : « load --replace » la remplace, « switch » la met en service."
    fi
    known=$(docker exec "$APP_CONTAINER" ls database/migrations < /dev/null) \
        || die 1 "application injoignable ($APP_CONTAINER_NAME) : elle doit être démarrée pour vérifier la compatibilité de la sauvegarde."
    known=$(LC_ALL=C sort <<< "${known//.php/}")

    verify "$file"

    # Only ever the waiting database, whose name is never the one in service.
    if database_exists "$STAGING"; then
        sql postgres "DROP DATABASE $STAGING WITH (FORCE)"
    fi
    sql postgres "CREATE DATABASE $STAGING TEMPLATE template0"
    say "Chargement dans la base d'attente $STAGING…"
    db pg_restore --exit-on-error --single-transaction --no-owner --no-privileges \
        --username "$DB_USER" --dbname "$STAGING" "$REMOTE_DUMP" < /dev/null \
        || die 1 "chargement interrompu : la base d'attente $STAGING reste sans marque ; la base en service n'a pas été touchée."

    archived=$(sql "$STAGING" "SELECT migration FROM public.migrations" | LC_ALL=C sort) \
        || die 12 "archive illisible : ce n'est pas une sauvegarde de SimpleBudget (table « migrations » absente)."
    unknown=$(LC_ALL=C comm -23 <(printf '%s\n' "$archived") <(printf '%s\n' "$known"))
    pending=$(LC_ALL=C comm -13 <(printf '%s\n' "$archived") <(printf '%s\n' "$known") | grep --count . || true)
    if [ -n "$unknown" ]; then
        say "Migrations de la sauvegarde inconnues de l'application installée :" >&2
        printf '%s\n' "$unknown" >&2
        die 15 "sauvegarde d'une version plus récente de SimpleBudget : mettez d'abord l'application à jour, puis relancez « load --replace ». La base d'attente $STAGING reste sans marque ; la base en service n'a pas été touchée."
    fi

    sql postgres "COMMENT ON DATABASE $STAGING IS '$MARK loaded=$(date -u +%Y%m%dT%H%M%SZ) sha256=$CHECKSUM'"
    say "Sauvegarde chargée dans la base d'attente $STAGING."
    say "  Archive du  : $ARCHIVE_DATE"
    say "  Contenu     : $(summary "$STAGING")"
    say "  Migrations  : $pending à appliquer au démarrage de l'application (0 = même version)"
    check_key
    say "La base en service ($DB_NAME) n'a pas été touchée. Mise en service : docker/restore.sh switch"
}

# Whether the APP_KEY of this installation reads what the backup encrypted with its own: tried on one secret of
# two-factor authentication, handed to the application on its standard input and never written anywhere. Told,
# never refused: a trial installation may hold another key on purpose, and without such a secret nothing can be tried.
check_key() {
    local secret code=0
    if ! secret=$(sql "$STAGING" "SELECT two_factor_secret FROM public.users WHERE two_factor_secret IS NOT NULL LIMIT 1"); then
        say "  Clé APP_KEY : non vérifiée (lecture de la sauvegarde chargée impossible)"
        return 0
    fi
    if [ -z "$secret" ]; then
        say "  Clé APP_KEY : non vérifiable (aucune double authentification dans la sauvegarde)"
        return 0
    fi
    docker exec -i "$APP_CONTAINER" php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        try {
            Illuminate\Support\Facades\Crypt::decrypt(trim(stream_get_contents(STDIN)));
        } catch (Illuminate\Contracts\Encryption\DecryptException) {
            exit(3);
        }' <<< "$secret" > /dev/null 2>&1 || code=$?
    case $code in
        0) say "  Clé APP_KEY : celle de la sauvegarde" ;;
        3)
            say "  Clé APP_KEY : DIFFÉRENTE de celle de la sauvegarde"
            say "ATTENTION : avec la clé APP_KEY de cette installation, les personnes protégées par une double" >&2
            say "authentification ne pourront pas se connecter. Donnez à l'installation la clé d'origine avant la mise" >&2
            say "en service, ou un administrateur devra retirer leur double authentification." >&2
            ;;
        *) say "  Clé APP_KEY : non vérifiée (l'application n'a pas pu l'essayer, code $code)" ;;
    esac
}

# show_target <role of the other database> <its name>
show_target() {
    say "Cible"
    say "  Projet Compose             : $PROJECT"
    say "  Conteneur de la base       : $DB_CONTAINER_NAME"
    say "  Conteneur de l'application : $APP_CONTAINER_NAME"
    say "  Base en service            : $DB_NAME ($(summary "$DB_NAME"))"
    say "  $1 : $2 ($(summary "$2"))"
}

confirm() {
    local answer
    if [ "$confirm_given" = yes ]; then
        [ "$CONFIRM" = "$PROJECT/$DB_NAME" ] \
            || die 16 "confirmation refusée : --confirm ne désigne pas la cible affichée (<projet>/<base>) ; rien n'a été modifié."
        return 0
    fi
    [ -t 0 ] || die 16 "confirmation refusée : sans terminal, --confirm=<projet>/<base> est exigé ; rien n'a été modifié."
    printf 'Pour confirmer, saisissez le nom de la base en service : '
    read -r answer || answer=
    [ "$answer" = "$DB_NAME" ] \
        || die 16 "confirmation refusée : le nom saisi n'est pas celui de la base en service ; rien n'a été modifié."
}

wait_healthy() {
    local attempt status
    for ((attempt = 0; attempt < 120; attempt++)); do
        status=$(docker inspect --format '{{ if .State.Health }}{{ .State.Health.Status }}{{ else }}{{ .State.Status }}{{ end }}' "$APP_CONTAINER") \
            || status=unknown
        case $status in
            healthy | running) return 0 ;; # "running": an image without health check
        esac
        sleep 2
    done
    return 1
}

# exchange <in service> <its new name> <other database> <its new name>: the application is stopped, the two
# databases are renamed in one transaction (both or none), the application starts again and applies its migrations.
exchange() {
    replaced_as=$2
    stopped=yes
    say "Arrêt de l'application…"
    docker stop "$APP_CONTAINER" > /dev/null || die 1 "arrêt de l'application impossible ; rien n'a été modifié."
    if ! db psql --no-psqlrc --quiet --set ON_ERROR_STOP=1 --single-transaction --username "$DB_USER" --dbname postgres \
        --command "ALTER DATABASE $1 RENAME TO $2" --command "ALTER DATABASE $3 RENAME TO $4" < /dev/null; then
        die 1 "renommage refusé par PostgreSQL (une autre session ouverte sur ces bases : sauvegarde en cours, psql ?) : rien n'a été modifié, la base en service est inchangée."
    fi
    say "Bases renommées. Démarrage de l'application…"
    docker start "$APP_CONTAINER" > /dev/null \
        || die 17 "démarrage de l'application impossible ; l'ancienne base est conservée sous le nom $2 (« rollback » la remet en service)."
    stopped=no
    wait_healthy \
        || die 17 "l'application n'est pas en bonne santé ; l'ancienne base est conservée sous le nom $2 (« rollback » la remet en service)."
    say "Application en bonne santé."
}

switch() {
    local mark replaced
    require_application
    database_exists "$STAGING" || die 14 "aucune base d'attente ($STAGING) : chargez d'abord une sauvegarde par « load »."
    mark=$(mark_of "$STAGING")
    [[ $mark == "$MARK "* ]] \
        || die 14 "marque absente : la base d'attente $STAGING ne vient pas d'un chargement terminé (interrompu ou refusé) ; relancez « load --replace »."
    replaced=${DB_NAME}_replaced_$(date -u +%Y%m%dt%H%M%Sz)
    show_target "Base d'attente            " "$STAGING"
    say "  Chargement                 : ${mark#"$MARK "}"
    check_key
    say "La base d'attente devient la base en service ; l'actuelle est conservée sous le nom $replaced."
    confirm
    exchange "$DB_NAME" "$replaced" "$STAGING" "$DB_NAME"
    say "Bascule terminée. Base précédente conservée : $replaced (retour arrière : docker/restore.sh rollback)."
}

rollback() {
    local previous replaced
    require_application
    previous=$(sql postgres "SELECT datname FROM pg_database WHERE datname ~ '^${DB_NAME}_replaced_[0-9]{8}t[0-9]{6}z\$' ORDER BY datname DESC LIMIT 1")
    [ -n "$previous" ] || die 14 "aucune base remplacée (${DB_NAME}_replaced_…) à remettre en service."
    replaced=${DB_NAME}_replaced_$(date -u +%Y%m%dt%H%M%Sz)
    show_target "Base remplacée à rétablir " "$previous"
    say "La base remplacée redevient la base en service ; l'actuelle est conservée sous le nom $replaced."
    confirm
    exchange "$DB_NAME" "$replaced" "$previous" "$DB_NAME"
    say "Retour arrière terminé. Base précédente conservée : $replaced."
}

action=${1:-}
[ $# -gt 0 ] && shift
file=
replace=no
CONFIRM=
confirm_given=no
for argument in "$@"; do
    case $argument in
        --replace) replace=yes ;;
        --confirm=*)
            CONFIRM=${argument#--confirm=}
            confirm_given=yes
            ;;
        -*) usage ;;
        *)
            [ -z "$file" ] || usage
            file=$argument
            ;;
    esac
done

case $action in
    verify)
        if [ -z "$file" ] || [ "$replace" = yes ] || [ "$confirm_given" = yes ]; then
            usage
        fi
        resolve
        verify "$file"
        ;;
    load)
        if [ -z "$file" ] || [ "$confirm_given" = yes ]; then
            usage
        fi
        resolve
        load "$file" "$replace"
        ;;
    switch | rollback)
        if [ -n "$file" ] || [ "$replace" = yes ]; then
            usage
        fi
        resolve
        "$action"
        ;;
    *) usage ;;
esac
