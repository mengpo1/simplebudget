#!/usr/bin/env bash
# Automated trial of the technical backup and of the restoration (docker/backup.sh, docker/restore.sh), on two
# throwaway installations built from compose.production.yaml: a source that is backed up, and a new, separate
# target that is restored. Synthetic data, trial secrets and trial OpenPGP keys only, all made on the spot.
#
#   docker/backup-restore-test.sh
#
# One line per control ("ok" or "ÉCHEC"), a total at the end; stops at the first failure with a non-zero exit
# code. Everything it creates (stacks, volumes, images, files) is removed at the end, also after a failure.
# Needs: docker with Compose, gpg, flock, sha256sum, curl, script (util-linux). Takes ports from 18080 upwards.
# SBTEST_COMPOSE_OVERRIDE: an extra Compose file for the two stacks, where the machine needs one to build the
# image (for example base images that trust the certificate authority of a proxy that re-signs TLS).
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
unset BACKUP_DIR BACKUP_KEEP BACKUP_PUBLIC_KEY BACKUP_UNENCRYPTED GNUPGHOME
unset SIMPLEBUDGET_COMPOSE SIMPLEBUDGET_DB_CONTAINER SIMPLEBUDGET_APP_CONTAINER
# No terminal, wherever the trial is run from: only the commands given one on purpose have one.
exec < /dev/null

src_project=sbtest-src-$$
dst_project=sbtest-dst-$$
src_db=$src_project-db-1
dst_db=$dst_project-db-1
# The target has another database name and another owner than the source: nothing may depend on them.
dst_database=sbtarget
dst_user=sbowner
waiting=${dst_database}_restore
# A short path: gpg-agent keeps its sockets in the key directories, and a socket path is limited in length.
work=$(mktemp -d /tmp/sbtest.XXXXXX)
log=$work/last.log
backups=$work/backups
passed=0
# The restorations of the trial are given this directory for their temporary files: what they leave is seen there.
mkdir "$work/tmp"
root=$PWD
dst_lock=

compose_files=(--file compose.production.yaml)
if [ -n "${SBTEST_COMPOSE_OVERRIDE:-}" ]; then
    compose_files+=(--file "$SBTEST_COMPOSE_OVERRIDE")
fi
# The scripts under trial split their Compose command on spaces: none of these paths holds one.
src=(docker compose --project-name "$src_project" --env-file "$work/source.vars" "${compose_files[@]}")
dst=(docker compose --project-name "$dst_project" --env-file "$work/target.vars" "${compose_files[@]}")

say() { printf '%s\n' "$*"; }

cleanup() {
    local status=$?
    trap - EXIT
    set +e
    say "Nettoyage (piles, volumes, images et fichiers de l'essai)…"
    "${src[@]}" down --volumes --rmi local --remove-orphans > /dev/null 2>&1
    "${dst[@]}" down --volumes --rmi local --remove-orphans > /dev/null 2>&1
    gpgconf --homedir "$work/gnupg" --kill all > /dev/null 2>&1
    gpgconf --homedir "$work/gnupg-other" --kill all > /dev/null 2>&1
    if [ -n "$dst_lock" ]; then
        rmdir "$dst_lock" > /dev/null 2>&1
    fi
    rm -rf "$work"
    if [ "$status" -eq 0 ]; then
        say "Total : $passed contrôles réussis, 0 échec (${SECONDS} s)."
    else
        say "Total : $passed contrôles réussis, 1 ÉCHEC — arrêt au premier écart (${SECONDS} s)."
    fi
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

ok() {
    passed=$((passed + 1))
    say "ok     $1"
}

fail() {
    say "ÉCHEC  $1"
    if [ -s "$log" ]; then
        say "--- fin de la sortie de la dernière commande ---"
        tail -n 30 "$log"
    fi
    exit 1
}

# check <description> <command>...: the command must succeed. A function given here runs without "exit on
# error": each of them is one chain of "&&". The output of the last command under trial stays in $log, where
# some controls read it; what the control itself says is added to it when it fails.
check() {
    local description=$1
    shift
    if "$@" > "$work/control.log" 2>&1; then
        ok "$description"
    else
        cat "$work/control.log" >> "$log"
        fail "$description"
    fi
}

# expect_exit <code> <description> <command>...: the command must end with this code; a refusal is quoted.
expect_exit() {
    local expected=$1 description=$2 actual=0 reason=
    shift 2
    "$@" > "$log" 2>&1 || actual=$?
    if [ "$actual" -ne "$expected" ]; then
        fail "$description : code $actual au lieu de $expected"
    fi
    if [ "$expected" -ne 0 ]; then
        reason=$(grep --max-count 1 --extended-regexp '(^|[^_])(backup|restore): ' "$log" | tr -d '\r' | sed -E 's/^(.*[^_])?(backup|restore): //; s/ : .*//') || true
    fi
    ok "$description (code $actual${reason:+ : $reason})"
}

logged() { grep --quiet --extended-regexp -- "$1" "$log"; }

# sql <container> <user> <database> [psql arguments]: rows without header nor alignment.
sql() {
    local container=$1 user=$2 database=$3
    shift 3
    docker exec -i "$container" psql --no-psqlrc --quiet --tuples-only --no-align --set ON_ERROR_STOP=1 \
        --username "$user" --dbname "$database" "$@"
}
src_sql() { sql "$src_db" simplebudget simplebudget --command "$1" < /dev/null; }
dst_sql() { sql "$dst_db" "$dst_user" "${2:-postgres}" --command "$1" < /dev/null; }

# fingerprint <container> <user> <database>: for every table a backup holds, its number of rows and a digest of
# its content; then the sequences, and a digest of the columns, constraints and indexes. A CHECK constraint is
# compared by its table and name only: PostgreSQL writes the same condition otherwise once it has been reloaded
# ("= ANY (ARRAY[...]::text[])" becomes "= ANY (ARRAY[(...)::text, ...])").
fingerprint() {
    sql "$1" "$2" "$3" << 'SQL'
SELECT format('SELECT %L, count(*), coalesce(md5(string_agg(t::text, E''\n'' ORDER BY t::text)), ''empty'') FROM public.%I AS t',
              tablename, tablename)
  FROM pg_tables
 WHERE schemaname = 'public' AND tablename NOT IN ('sessions', 'cache', 'cache_locks')
 ORDER BY tablename \gexec
SELECT 'sequence ' || sequencename, coalesce(last_value, 0) FROM pg_sequences WHERE schemaname = 'public' ORDER BY sequencename;
SELECT 'schema', md5(string_agg(line, E'\n' ORDER BY line))
  FROM (SELECT format('%s.%s %s %s %s', table_name, column_name, data_type, is_nullable, coalesce(column_default, '')) AS line
          FROM information_schema.columns WHERE table_schema = 'public'
        UNION ALL
        SELECT conrelid::regclass || ' ' || conname || ' ' || CASE contype WHEN 'c' THEN 'CHECK' ELSE pg_get_constraintdef(oid) END
          FROM pg_constraint WHERE connamespace = 'public'::regnamespace
        UNION ALL
        SELECT indexdef FROM pg_indexes WHERE schemaname = 'public') AS lines;
SQL
}

# What must not move on the target while a restoration fails: the content of a database and its identity.
state_of() { fingerprint "$dst_db" "$dst_user" "$1" && dst_sql "SELECT 'oid ' || oid FROM pg_database WHERE datname = '$1'"; }
unchanged() { [ "$(state_of "$dst_database")" = "$before" ]; }
untouched() { unchanged && [ -z "$(waiting_database)" ]; }
waiting_database() { dst_sql "SELECT coalesce(shobj_description(oid, 'pg_database'), 'unmarked') FROM pg_database WHERE datname = '$waiting'"; }
# What no restoration may leave once it has ended, however it ends short of being killed outright: the archive
# in clear in the database container of the target, and its working directory on this host.
clear_archive_left() { docker exec "$dst_db" test -e /tmp/simplebudget-restore.dump; }
nothing_left() { ! clear_archive_left && [ -z "$(ls -A "$work/tmp")" ]; }
replaced_databases() { dst_sql "SELECT datname FROM pg_database WHERE datname LIKE '${dst_database}_replaced_%' ORDER BY datname"; }
# key_told <same|different|unverifiable>: "load" and "switch" give that answer about the APP_KEY, and no other.
key_told() {
    local answer
    for answer in 'same:VÉRIFIÉE, c.est celle de la sauvegarde' 'different:DIFFÉRENTE de celle de la sauvegarde' 'unverifiable:NON VÉRIFIABLE \('; do
        if [ "${answer%%:*}" = "$1" ]; then
            logged "Clé APP_KEY : ${answer#*:}" || return 1
        elif logged "Clé APP_KEY : ${answer#*:}"; then
            return 1
        fi
    done
}
ephemeral_rows='SELECT (SELECT count(*) FROM sessions) + (SELECT count(*) FROM cache) + (SELECT count(*) FROM cache_locks)'
healthy() { [ "$(curl --silent --output /dev/null --write-out '%{http_code}' "http://127.0.0.1:$1/up")" = 200 ]; }
archives() { find "$1" -maxdepth 1 -type f \( -name 'simplebudget-*.dump' -o -name 'simplebudget-*.dump.gpg' \) | LC_ALL=C sort; }
random_word() { head -c 18 /dev/urandom | base64 | tr -d '/+='; }

free_port() {
    local port=$1
    while (exec 3<> "/dev/tcp/127.0.0.1/$port") 2> /dev/null; do
        port=$((port + 1))
    done
    printf '%s' "$port"
}

backup() { SIMPLEBUDGET_COMPOSE="${src[*]}" BACKUP_DIR=$backups BACKUP_KEEP=2 BACKUP_PUBLIC_KEY=$work/backup-public.asc docker/backup.sh; }
restore() { SIMPLEBUDGET_COMPOSE="${dst[*]}" GNUPGHOME=$work/gnupg TMPDIR=$work/tmp docker/restore.sh "$@"; }
# The same target reached by the names of its containers, from another directory.
restore_elsewhere() {
    (cd / && SIMPLEBUDGET_COMPOSE=false SIMPLEBUDGET_DB_CONTAINER=$dst_db SIMPLEBUDGET_APP_CONTAINER=$dst_project-app-1 \
        TMPDIR=$work/tmp "$root/docker/restore.sh" "$@")
}
# The same, typed at a terminal: the answer to the confirmation is its first argument.
restore_typing() {
    local answer=$1 command
    shift
    printf -v command '%q ' env "SIMPLEBUDGET_COMPOSE=${dst[*]}" docker/restore.sh "$@"
    printf '%s\n' "$answer" | script --quiet --return --command "$command" /dev/null
}

# with_checksum <file>: writes the checksum a damaged copy would have if it had been damaged before it was summed.
with_checksum() { (cd "$(dirname "$1")" && sha256sum "$(basename "$1")" > "$(basename "$1").sha256"); }

say "Essai de sauvegarde et de restauration — projets Compose $src_project et $dst_project"
for tool in docker gpg gpgconf flock sha256sum curl script; do
    command -v "$tool" > /dev/null || {
        say "outil manquant : $tool"
        exit 2
    }
done

# --- Trial keys and secrets --------------------------------------------------------------------------------
make_key() {
    mkdir -m 700 "$1" \
        && gpg --batch --quiet --homedir "$1" --passphrase '' --quick-generate-key "$2" default default never
}
make_keys() {
    make_key "$work/gnupg" 'SimpleBudget backup trial <backup-trial@example.invalid>' \
        && make_key "$work/gnupg-other" 'SimpleBudget other trial <other-trial@example.invalid>' \
        && gpg --batch --homedir "$work/gnupg" --armor --export > "$work/backup-public.asc"
}
check "paires de clés OpenPGP d'essai générées (bonne clé, autre clé)" make_keys

src_port=$(free_port 18080)
dst_port=$(free_port $((src_port + 1)))
app_key="base64:$(head -c 32 /dev/urandom | base64)"
src_db_secret=$(random_word)
admin_password="Essai-$(random_word)-9a"
printf 'APP_KEY=%s\nAPP_URL=http://127.0.0.1:%s\nAPP_PORT=%s\nDB_PASSWORD=%s\nSESSION_SECURE_COOKIE=false\n' \
    "$app_key" "$src_port" "$src_port" "$src_db_secret" > "$work/source.vars"
printf 'APP_KEY=%s\nAPP_URL=http://127.0.0.1:%s\nAPP_PORT=%s\nDB_PASSWORD=%s\nSESSION_SECURE_COOKIE=false\nDB_DATABASE=%s\nDB_USERNAME=%s\n' \
    "$app_key" "$dst_port" "$dst_port" "$(random_word)" "$dst_database" "$dst_user" > "$work/target.vars"

# --- 1. Source installation --------------------------------------------------------------------------------
check "installation source construite, démarrée, en bonne santé (port $src_port)" \
    "${src[@]}" up --build --detach --wait --wait-timeout 600

create_admin() {
    local command
    printf -v command '%q ' "${src[@]}" exec app php artisan app:create-admin sbadmin 'Admin Essai' --household='Foyer Essai'
    printf '%s\n' "$admin_password" | script --quiet --return --command "$command" /dev/null
}
check "administrateur créé par « php artisan app:create-admin »" create_admin

synthetic_data() {
    sql "$src_db" simplebudget simplebudget << 'SQL'
INSERT INTO accounts (id, owner_id, household_id, name, type, opening_balance_cents, opening_balance_on, created_at, updated_at)
SELECT gen_random_uuid(), id, NULL, 'Compte courant synthétique', 'checking', 150000, DATE '2026-01-01', now(), now()
  FROM users WHERE username = 'sbadmin';
INSERT INTO accounts (id, owner_id, household_id, name, type, created_at, updated_at)
SELECT gen_random_uuid(), id, household_id, 'Compte joint synthétique', 'savings', now(), now()
  FROM users WHERE username = 'sbadmin';
INSERT INTO transactions (id, account_id, kind, amount_cents, booked_on, label, label_key, created_at, updated_at)
SELECT gen_random_uuid(), a.id, 'ordinary', ((g % 19999) + 1) * (CASE WHEN g % 3 = 0 THEN 1 ELSE -1 END),
       DATE '2026-01-01' + (g % 300), 'Ligne synthétique ' || g, 'ligne synthetique', now(), now()
  FROM accounts AS a, generate_series(1, 10000) AS g;
INSERT INTO transaction_versions (transaction_id, user_id, action, account_id, amount_cents, booked_on, label, created_at)
SELECT t.id, a.owner_id, 'created', t.account_id, t.amount_cents, t.booked_on, t.label, t.created_at
  FROM transactions AS t JOIN accounts AS a ON a.id = t.account_id;
INSERT INTO sessions (id, ip_address, user_agent, payload, last_activity) VALUES ('synthetic-session', '192.0.2.1', 'trial', 'synthetic', 0);
INSERT INTO cache (key, value, expiration) VALUES ('synthetic-cache', 'synthetic', 0);
INSERT INTO cache_locks (key, owner, expiration) VALUES ('synthetic-lock', 'trial', 0);
SQL
}
check "données synthétiques insérées (2 comptes, 20 000 transactions et leurs versions, lignes éphémères)" synthetic_data
source_content() {
    [ "$(src_sql "SELECT (SELECT count(*) FROM users WHERE is_admin), (SELECT count(*) FROM households), (SELECT count(*) FROM accounts), (SELECT count(*) FROM transactions)")" = "1|1|2|20000" ] \
        && [ "$(src_sql "$ephemeral_rows")" = 3 ]
}
check "source : 1 administrateur, 1 foyer, 2 comptes, 20 000 transactions, 3 lignes éphémères" source_content

# --- 2. Backups --------------------------------------------------------------------------------------------
expect_exit 2 "sauvegarde sans clé publique refusée" env "SIMPLEBUDGET_COMPOSE=${src[*]}" "BACKUP_DIR=$backups" docker/backup.sh
refusal_logged() { grep --quiet 'FAILED step=settings' "$backups/backup.log" && [ -z "$(archives "$backups")" ]; }
check "refus journalisé, aucune archive écrite" refusal_logged

expect_exit 0 "première sauvegarde chiffrée" backup
first=$(archives "$backups")
named_and_summed() {
    [[ ${first##*/} =~ ^simplebudget-[0-9]{8}T[0-9]{6}Z\.dump\.gpg$ ]] \
        && (cd "$backups" && sha256sum --check --status "${first##*/}.sha256")
}
check "nom simplebudget-AAAAMMJJTHHMMSSZ.dump.gpg, somme SHA-256 vérifiée par sha256sum -c" named_and_summed
private_files() {
    [ "$(stat --format %a "$backups")" = 700 ] && [ -z "$(find "$backups" -type f ! -perm 600)" ] \
        && [ -z "$(find "$backups" -name '*.partial')" ]
}
check "dossier en 0700, fichiers en 0600, aucun fichier .partial" private_files
encrypted() {
    [ "$(head -c 5 "$first" | tr -d '\0')" != PGDMP ] \
        && [ "$(gpg --batch --quiet --homedir "$work/gnupg" --decrypt "$first" 2> /dev/null | head -c 5)" = PGDMP ]
}
check "archive chiffrée : illisible telle quelle, archive pg_dump une fois déchiffrée par la clé privée" encrypted
no_clear_copy() { ! docker exec "$src_db" test -e /tmp/simplebudget-backup.dump; }
check "aucune copie en clair laissée dans le conteneur de la base" no_clear_copy
success_logged() {
    grep --quiet --extended-regexp " OK file=${first##*/} size=$(wc -c < "$first") sha256=$(sha256sum < "$first" | cut -d ' ' -f 1) postgres=16\.[0-9]+ encryption=openpgp " "$backups/backup.log"
}
check "journal : une ligne OK (nom, taille, empreinte, version de PostgreSQL)" success_logged

(
    flock 9
    sleep 4
) 9> "$backups/.lock" &
locker=$!
sleep 1
expect_exit 1 "sauvegarde simultanée refusée par le verrou" backup
wait "$locker"
lock_logged() { grep --quiet 'FAILED step=lock' "$backups/backup.log" && [ "$(archives "$backups" | wc -l)" -eq 1 ]; }
check "refus journalisé (step=lock), toujours une seule archive" lock_logged

# Leftovers of an interrupted run, then a backup that reaches the database container by its name (Portainer).
: > "$backups/simplebudget-19990101T000000Z.dump.gpg.partial"
docker exec "$src_db" sh -c 'echo leftover > /tmp/simplebudget-backup.dump'
sleep 1
expect_exit 0 "deuxième sauvegarde, par le nom du conteneur (SIMPLEBUDGET_DB_CONTAINER)" \
    env SIMPLEBUDGET_COMPOSE=false "SIMPLEBUDGET_DB_CONTAINER=$src_db" "BACKUP_DIR=$backups" BACKUP_KEEP=2 "BACKUP_PUBLIC_KEY=$work/backup-public.asc" docker/backup.sh
leftovers_gone() {
    [ -z "$(find "$backups" -name '*.partial')" ] && no_clear_copy && [ "$(archives "$backups" | wc -l)" -eq 2 ]
}
check "restes d'une exécution interrompue nettoyés (fichier .partial, copie en clair dans le conteneur)" leftovers_gone

expect_exit 1 "sauvegarde en échec (conteneur de base inexistant) : code non nul" \
    env SIMPLEBUDGET_COMPOSE=false "SIMPLEBUDGET_DB_CONTAINER=sbtest-absent-$$" "BACKUP_DIR=$backups" BACKUP_KEEP=1 "BACKUP_PUBLIC_KEY=$work/backup-public.asc" docker/backup.sh
failure_logged() { grep --quiet 'FAILED step=container' "$backups/backup.log" && [ "$(archives "$backups" | wc -l)" -eq 2 ]; }
check "échec journalisé (step=container), aucune rotation après un échec" failure_logged

# A backup as a more recent version of the application would make it: one migration this version does not know.
later_backup() {
    src_sql "INSERT INTO migrations (migration, batch) VALUES ('2999_01_01_000000_from_a_later_version', 99)" \
        && SIMPLEBUDGET_COMPOSE="${src[*]}" BACKUP_DIR=$work/backups-later BACKUP_PUBLIC_KEY=$work/backup-public.asc docker/backup.sh \
        && src_sql "DELETE FROM migrations WHERE batch = 99"
}
check "sauvegarde d'une « version plus récente » (une migration inconnue, le temps de cette sauvegarde)" later_backup
later=$(archives "$work/backups-later")

# Two backups holding a secret of two-factor authentication, as an installation where it is used makes them: one
# encrypted with the APP_KEY of the source, which the target shares, one with a key the target does not hold.
# secret_backup <directory> <same|other>: the secret is there for the time of this backup only.
secret_backup() {
    local secret
    # shellcheck disable=SC2016 # PHP, run by the application of the source
    secret=$("${src[@]}" exec -T app php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $encrypter = $argv[1] === "same" ? app("encrypter") : new Illuminate\Encryption\Encrypter(random_bytes(32), config("app.cipher"));
        echo $encrypter->encrypt("synthetic second factor");' "$2" < /dev/null) \
        && [[ $secret =~ ^[A-Za-z0-9+/=]+$ ]] \
        && src_sql "UPDATE users SET two_factor_secret = '$secret' WHERE username = 'sbadmin'" \
        && SIMPLEBUDGET_COMPOSE="${src[*]}" BACKUP_DIR=$1 BACKUP_PUBLIC_KEY=$work/backup-public.asc docker/backup.sh \
        && src_sql "UPDATE users SET two_factor_secret = NULL WHERE username = 'sbadmin'"
}
check "sauvegarde contenant un second facteur chiffré par la clé APP_KEY de la source" secret_backup "$work/backups-key-same" same
check "sauvegarde contenant un second facteur chiffré par une autre clé APP_KEY" secret_backup "$work/backups-key-other" other
key_same=$(archives "$work/backups-key-same")
key_other=$(archives "$work/backups-key-other")

sleep 1
expect_exit 0 "troisième sauvegarde chiffrée" backup
archive=$(archives "$backups" | tail -n 1)
rotated() {
    [ "$(archives "$backups" | wc -l)" -eq 2 ] && [ ! -e "$first" ] && [ ! -e "$first.sha256" ] && [ "$archive" != "$first" ] \
        && [ "$(find "$backups" -name '*.sha256' | wc -l)" -eq 2 ] \
        && grep --quiet "OK file=${archive##*/} .* removed=1" "$backups/backup.log"
}
check "rotation (BACKUP_KEEP=2) : deux sauvegardes restent, la plus ancienne et sa somme ont disparu" rotated
fingerprint "$src_db" simplebudget simplebudget > "$work/source.fingerprint"
tables=$(grep --count --invert-match --extended-regexp '^(sequence |schema)' "$work/source.fingerprint")

expect_exit 0 "sauvegarde non chiffrée acceptée sur demande explicite (BACKUP_UNENCRYPTED=yes)" \
    env "SIMPLEBUDGET_COMPOSE=${src[*]}" "BACKUP_DIR=$work/backups-clear" BACKUP_UNENCRYPTED=yes docker/backup.sh
clear_archive=$(archives "$work/backups-clear")
clear_and_warned() {
    [[ $clear_archive == *.dump ]] && [ "$(head -c 5 "$clear_archive")" = PGDMP ] \
        && grep --quiet ' OK .* encryption=none WARNING=unencrypted' "$work/backups-clear/backup.log"
}
check "archive en clair (.dump), avertissement inscrit au journal" clear_and_warned
discreet_logs() {
    ! grep --quiet --fixed-strings --regexp "$app_key" --regexp "$src_db_secret" --regexp "$admin_password" --regexp synth \
        "$backups/backup.log" "$work/backups-clear/backup.log" "$work/backups-later/backup.log"
}
check "journaux sans secret ni donnée (clé d'application, mots de passe, libellés)" discreet_logs

# --- 3. Target installation, failures first ----------------------------------------------------------------
check "installation cible neuve et isolée, en bonne santé (port $dst_port, base $dst_database, propriétaire $dst_user)" \
    "${dst[@]}" up --build --detach --wait --wait-timeout 600
before=$(state_of "$dst_database")
# The lock of this target, which restore.sh leaves in /tmp as an empty directory: removed with the rest at the end.
dst_lock=/tmp/simplebudget-restore-$(docker inspect --format '{{ .Id }}' "$dst_db").lock

expect_exit 0 "verify : somme, déchiffrement, archive relue en entier" restore verify "$archive"
check "verify affiche la date et la version de PostgreSQL de l'archive" logged 'créée le 20[0-9-]+ [0-9:]+ UTC, PostgreSQL 16\.'
expect_exit 0 "verify d'une sauvegarde non chiffrée" restore verify "$clear_archive"
check "après verify : ni archive en clair dans le conteneur de la base, ni dossier de travail sur l'hôte" nothing_left

mkdir "$work/damaged"
damaged=$work/damaged/${archive##*/}
cp "$archive" "$damaged"
cp "$archive.sha256" "$damaged.sha256"
printf '\377\377\377\377\377\377\377\377\377\377\377\377\377\377\377\377' \
    | dd of="$damaged" bs=1 seek=$(($(wc -c < "$damaged") / 2)) conv=notrunc status=none
expect_exit 10 "archive corrompue (octets modifiés) : somme refusée" restore load "$damaged"
with_checksum "$damaged"
expect_exit 12 "archive corrompue, somme recalculée : déchiffrement refusé" restore load "$damaged"
check "base en service inchangée, aucune base d'attente" untouched
check "après un déchiffrement refusé : ni archive en clair, ni dossier de travail" nothing_left

expect_exit 11 "mauvaise clé privée : refusée" env "SIMPLEBUDGET_COMPOSE=${dst[*]}" "GNUPGHOME=$work/gnupg-other" "TMPDIR=$work/tmp" docker/restore.sh load "$archive"
check "base en service inchangée, aucune base d'attente" untouched
check "après une clé privée refusée : ni archive en clair, ni dossier de travail" nothing_left

head -c $(($(wc -c < "$archive") / 2)) "$archive" > "$damaged"
with_checksum "$damaged"
expect_exit 12 "archive chiffrée tronquée, somme recalculée : refusée" restore load "$damaged"
truncated=$work/damaged/${clear_archive##*/}
head -c $(($(wc -c < "$clear_archive") / 2)) "$clear_archive" > "$truncated"
with_checksum "$truncated"
expect_exit 12 "archive en clair tronquée, somme recalculée : refusée par pg_restore" restore load "$truncated"
check "base en service inchangée, aucune base d'attente" untouched
check "après une archive tronquée refusée : ni archive en clair, ni dossier de travail" nothing_left

expect_exit 15 "sauvegarde d'une version plus récente (migration inconnue) : refusée" restore load "$later"
unmarked() { [ "$(waiting_database)" = unmarked ]; }
named_and_unmarked() { logged 2999_01_01_000000_from_a_later_version && unmarked; }
check "la migration inconnue est nommée ; base d'attente laissée sans marque" named_and_unmarked
check "après un refus venu après le chargement : ni archive en clair, ni dossier de travail" nothing_left
expect_exit 14 "switch refusé : base d'attente sans marque" restore switch "--confirm=$dst_project/$dst_database"
expect_exit 13 "load refusé sans --replace : base d'attente déjà présente" restore load "$archive"
check "base en service inchangée" unchanged

# A restoration ended while it loads: the process group of the script gets the signal as soon as the loading
# has begun, and the script must end with the code of that signal.
# interrupted_load <signal> <exit code>
interrupted_load() {
    local pid code=0
    SIMPLEBUDGET_COMPOSE="${dst[*]}" GNUPGHOME=$work/gnupg TMPDIR=$work/tmp setsid docker/restore.sh load --replace "$archive" > "$work/interrupted.log" 2>&1 &
    pid=$!
    until grep --quiet 'Chargement dans' "$work/interrupted.log"; do
        if ! kill -0 "$pid" 2> /dev/null; then
            cat "$work/interrupted.log"
            return 1
        fi
        sleep 0.05
    done
    kill "-$1" -- "-$pid"
    wait "$pid" 2> /dev/null || code=$?
    cat "$work/interrupted.log"
    ! kill -0 "$pid" 2> /dev/null && ! grep --quiet 'Sauvegarde chargée' "$work/interrupted.log" && [ "$code" -eq "$2" ]
}
# Told to end (the signal a terminal that closes or a "kill" sends): the script still cleans up after itself.
check "restauration interrompue par un signal (TERM) pendant le chargement : code 143" interrupted_load TERM 143
cleaned_up() { unmarked && nothing_left; }
check "base d'attente sans marque ; ni archive en clair dans le conteneur, ni dossier de travail sur l'hôte" cleaned_up

# Killed outright, it cleans nothing: the archive in clear stays in the database container, readable by its
# owner alone, and on this host a private working directory that holds the status lines of gpg and no data.
check "restauration interrompue : processus tué pendant le chargement" interrupted_load KILL 137
left_in_container=$(docker exec "$dst_db" stat --format '%U %a' /tmp/simplebudget-restore.dump 2>&1) || true
left_on_host=$(find "$work/tmp" -mindepth 1 -printf '%y %m %P\n' | sed 's/work\.[A-Za-z0-9]*/work.X/' | LC_ALL=C sort | tr '\n' ',')
left_private() {
    [ "$left_in_container" = "$(docker exec "$dst_db" id --user --name) 600" ] \
        && [ "$left_on_host" = 'd 700 simplebudget-restore-work.X,f 600 simplebudget-restore-work.X/status,' ] \
        && ! grep --quiet --recursive PGDMP "$work/tmp"
}
check "arrêt brutal : archive en clair restée dans le conteneur, à son seul propriétaire ($left_in_container) ; dossier de travail privé sur l'hôte, sans donnée" left_private
# What the administrator's manual tells to remove by hand; the next command removes the archive by itself.
rm -r "$work/tmp"/simplebudget-restore-work.*
check "base d'attente présente mais sans marque" unmarked
expect_exit 14 "switch refusé après une restauration interrompue" restore switch "--confirm=$dst_project/$dst_database"
leftover_removed() { logged 'Archive en clair laissée par une restauration interrompue brutalement : supprimée' && nothing_left; }
check "cette commande a supprimé l'archive en clair restée dans le conteneur, et le dit" leftover_removed
check "base en service inchangée" unchanged

expect_exit 0 "nouveau load possible (--replace) : sauvegarde chargée dans la base d'attente" restore load --replace "$archive"
summarised() {
    logged 'Archive du +: 20[0-9-]+ [0-9:]+ UTC' && logged 'utilisateurs 1, foyers 1, comptes 2, transactions 20000'
}
check "résumé affiché : date de l'archive, 1 utilisateur, 1 foyer, 2 comptes, 20 000 transactions" summarised
# This backup holds no secret of two-factor authentication: nothing can be tried, and that is not "different".
unverifiable_told() { key_told unverifiable && logged 'aucun second facteur dans la sauvegarde' && logged 'rien ne prouve' && logged 'Comparez vous-même'; }
check "clé APP_KEY annoncée NON VÉRIFIABLE, avec sa raison et ce qu'il reste à comparer à la main (ni « vérifiée », ni « différente »)" unverifiable_told
no_clear_archive() { ! docker exec "$dst_db" test -e /tmp/simplebudget-restore.dump; }
check "aucune copie en clair de l'archive laissée dans le conteneur de la base" no_clear_archive
check "aucun dossier de travail laissé sur l'hôte" nothing_left
marked() { [[ $(waiting_database) == 'simplebudget-restore loaded='* ]] && unchanged; }
check "base d'attente marquée ; base en service inchangée" marked
same_as_source() { fingerprint "$dst_db" "$dst_user" "$1" | diff "$work/source.fingerprint" -; }
check "base d'attente identique à la source : $tables tables (lignes et contenu), séquences, schéma" same_as_source "$waiting"
no_ephemeral_rows() { [ "$(dst_sql "$ephemeral_rows" "$waiting")" = 0 ]; }
check "tables éphémères (sessions, cache, cache_locks) vides dans la base d'attente" no_ephemeral_rows

expect_exit 16 "switch refusé : --confirm erroné" restore switch "--confirm=$dst_project/autre"
expect_exit 16 "switch refusé : ni terminal ni --confirm" restore switch
expect_exit 16 "switch refusé : mauvais nom saisi au terminal" restore_typing "$waiting" switch
expect_exit 16 "switch refusé : --allow-different-key ne confirme rien" restore switch --allow-different-key
no_dispensation() { ! logged 'DÉROGATION'; }
check "clé non vérifiable : la dérogation est sans effet et n'est pas annoncée" no_dispensation
still_serving() { unchanged && healthy "$dst_port"; }
check "base en service inchangée, application toujours en service" still_serving

# One restoration at a time on a target. A switch left waiting for its confirmation at a terminal holds the
# lock: whatever is asked of this target meanwhile is refused, also by the names of its containers and from
# another directory, and is accepted once the first command has ended.
mkfifo "$work/answer"
waiting_switch() {
    local command
    printf -v command '%q ' env "SIMPLEBUDGET_COMPOSE=${dst[*]}" "TMPDIR=$work/tmp" docker/restore.sh switch
    script --quiet --return --command "$command" /dev/null < "$work/answer" > "$work/holder.log" 2>&1 &
    holder=$!
    exec 7> "$work/answer"
    until grep --quiet 'Pour confirmer' "$work/holder.log"; do
        if ! kill -0 "$holder" 2> /dev/null; then
            cat "$work/holder.log"
            return 1
        fi
        sleep 0.05
    done
}
check "une bascule attend sa confirmation au terminal : elle tient le verrou de la cible" waiting_switch
expect_exit 19 "verify refusé pendant ce temps" restore verify "$archive"
expect_exit 19 "load --replace refusé pendant ce temps" restore load --replace "$archive"
expect_exit 19 "switch confirmé refusé pendant ce temps, par les noms des conteneurs et depuis un autre dossier" \
    restore_elsewhere switch "--confirm=$dst_project/$dst_database"
undisturbed() { kill -0 "$holder" 2> /dev/null && marked && healthy "$dst_port" && nothing_left; }
check "rien n'a bougé : première commande toujours en attente, base d'attente marquée, base en service inchangée et servie" undisturbed
answered() {
    local code=0
    printf 'non\n' >&7 && exec 7>&-
    wait "$holder" || code=$?
    cat "$work/holder.log"
    [ "$code" -eq 16 ]
}
check "première commande terminée (confirmation refusée, code 16) : elle rend le verrou" answered
expect_exit 0 "verrou rendu : verify de nouveau accepté" restore verify "$archive"

# A switch told to end while the application stops: the script starts the application again and says that
# nothing was exchanged. The signal is the one nothing ignores here (a hang-up is, under nohup), sent as soon as
# the stop is announced: stopping a container takes far longer than that.
interrupted_switch() {
    local pid code=0 attempt
    SIMPLEBUDGET_COMPOSE="${dst[*]}" docker/restore.sh switch "--confirm=$dst_project/$dst_database" > "$log" 2>&1 &
    pid=$!
    until grep --quiet "Arrêt de l'application" "$log"; do
        if ! kill -0 "$pid" 2> /dev/null; then
            return 1
        fi
        sleep 0.05
    done
    kill -TERM "$pid"
    wait "$pid" || code=$?
    if [ "$code" -ne 143 ] || ! logged "l'application est relancée" || ! logged "interrompu avant l'échange des bases"; then
        return 1
    fi
    for ((attempt = 0; attempt < 60; attempt++)); do
        if healthy "$dst_port"; then
            break
        fi
        sleep 2
    done
    marked && healthy "$dst_port"
}
check "switch interrompu pendant l'arrêt de l'application (code 143) : application relancée, bases non échangées" interrupted_switch

# --- 4. Switch, comparison, rollback -----------------------------------------------------------------------
expect_exit 0 "switch confirmé (--confirm=$dst_project/$dst_database)" restore switch "--confirm=$dst_project/$dst_database"
target_shown() {
    logged "Projet Compose +: $dst_project\$" && logged "Conteneur de la base +: $dst_db\$" \
        && logged "Conteneur de l.application +: $dst_project-app-1\$" \
        && logged "Base en service +: $dst_database \(utilisateurs 0, foyers 0, comptes 0, transactions 0\)" \
        && logged "Base d.attente +: $waiting \(utilisateurs 1, foyers 1, comptes 2, transactions 20000\)"
}
check "cible affichée sans ambiguïté (projet, conteneurs, bases et leurs nombres de lignes)" target_shown
check "switch rappelle la clé APP_KEY NON VÉRIFIABLE et ne refuse pas pour autant" unverifiable_told
# A page is read to its end before it is searched: "grep --quiet" would stop its sender at the first match.
serving() {
    local page
    healthy "$dst_port" && page=$(curl --silent --fail "http://127.0.0.1:$dst_port/login") && grep --quiet Identifiant <<< "$page"
}
check "application en bonne santé après la bascule (GET /up = 200, page de connexion servie)" serving
check "cible identique à la source : $tables tables (lignes et contenu), séquences, schéma" same_as_source "$dst_database"
replaced=$(dst_sql "SELECT datname FROM pg_database WHERE datname LIKE '${dst_database}_replaced_%'")
kept() { [ -n "$replaced" ] && [ "$(state_of "$replaced")" = "$before" ]; }
check "ancienne base conservée intacte sous le nom $replaced" kept

sign_in() {
    local jar=$work/cookies address=http://127.0.0.1:$dst_port page token
    page=$(curl --silent --fail --cookie-jar "$jar" "$address/login") \
        && token=$(sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' <<< "$page") \
        && [ -n "$token" ] \
        && [ "$(curl --silent --output /dev/null --write-out '%{http_code} %{redirect_url}' --cookie "$jar" --cookie-jar "$jar" \
            --data-urlencode "_token=$token" --data-urlencode username=sbadmin --data-urlencode "password=$admin_password" "$address/login")" = "302 $address/" ] \
        && page=$(curl --silent --fail --cookie "$jar" "$address/") \
        && grep --quiet 'Admin Essai' <<< "$page"
}
check "l'administrateur de la source se connecte sur la cible restaurée (même APP_KEY)" sign_in
# From here on the restored database is no longer the image of the source: the application writes when it is
# used (the home page works out the recurring expenses of the accounts it shows, for one).
restored=$(state_of "$dst_database")

expect_exit 0 "rollback confirmé par la saisie du nom de la base au terminal" restore_typing "$dst_database" rollback
check "base d'origine de la cible de nouveau en service, inchangée ; application en bonne santé" still_serving
expect_exit 0 "rollback du rollback, par les noms des conteneurs (SIMPLEBUDGET_DB_CONTAINER, SIMPLEBUDGET_APP_CONTAINER)" \
    env SIMPLEBUDGET_COMPOSE=false "SIMPLEBUDGET_DB_CONTAINER=$dst_db" "SIMPLEBUDGET_APP_CONTAINER=$dst_project-app-1" \
    docker/restore.sh rollback "--confirm=$dst_project/$dst_database"
restored_again() { healthy "$dst_port" && [ "$(state_of "$dst_database")" = "$restored" ]; }
check "base restaurée de nouveau en service, telle qu'avant le retour arrière ; application en bonne santé" restored_again

# --- 5. APP_KEY of the installation against the one of the backup ------------------------------------------
expect_exit 0 "load d'une sauvegarde dont le second facteur est chiffré par la clé APP_KEY de la cible" restore load "$key_same"
check "clé APP_KEY annoncée VÉRIFIÉE (ni « différente », ni « non vérifiable »)" key_told same
expect_exit 16 "clé vérifiée : --allow-different-key ne confirme toujours rien" restore switch --allow-different-key
verified_without_dispensation() { key_told same && no_dispensation; }
check "clé vérifiée : la dérogation est sans effet et n'est pas annoncée" verified_without_dispensation

expect_exit 0 "load --replace d'une sauvegarde dont le second facteur est chiffré par une autre clé : chargée quand même" restore load --replace "$key_other"
different_told() { key_told different && logged 'seconds facteurs illisibles' && logged '« switch » refusera la mise en service'; }
check "clé APP_KEY annoncée DIFFÉRENTE ; load prévient que switch refusera" different_told
examinable() { [[ $(waiting_database) == 'simplebudget-restore loaded='* ]] && [ "$(dst_sql 'SELECT count(*) FROM transactions' "$waiting")" = 20000 ]; }
check "la sauvegarde reste examinable dans la base d'attente (marquée, 20 000 transactions)" examinable
serving=$(state_of "$dst_database")
replaced_before=$(replaced_databases)
expect_exit 18 "switch refusé : clé APP_KEY différente, malgré un --confirm exact" restore switch "--confirm=$dst_project/$dst_database"
refusal_explained() {
    key_told different && logged 'seconds facteurs illisibles' && logged 'clé APP_KEY d.origine' \
        && logged 'pour un essai isolé seulement' && logged 'switch --allow-different-key' && ! logged "Arrêt de l'application"
}
check "le refus dit ce qui casserait (seconds facteurs illisibles) et les deux issues (clé d'origine, dérogation)" refusal_explained
expect_exit 18 "switch refusé de même au terminal, le bon nom de base étant saisi" restore_typing "$dst_database" switch
never_asked() { ! logged 'Pour confirmer' && ! logged "Arrêt de l'application"; }
check "refus prononcé avant toute demande de confirmation et tout arrêt de l'application" never_asked
not_switched() {
    healthy "$dst_port" && [ "$(state_of "$dst_database")" = "$serving" ] && [ "$(replaced_databases)" = "$replaced_before" ] \
        && [[ $(waiting_database) == 'simplebudget-restore loaded='* ]] && nothing_left
}
check "rien n'a changé : application en service, bases non échangées, base d'attente toujours là et marquée" not_switched
expect_exit 2 "--allow-different-key refusée hors de switch (usage)" restore rollback --allow-different-key "--confirm=$dst_project/$dst_database"
check "rien n'a changé après ce refus d'usage" not_switched

expect_exit 0 "switch --allow-different-key confirmé : bascule faite par dérogation" restore switch --allow-different-key "--confirm=$dst_project/$dst_database"
dispensation_told() { key_told different && logged 'DÉROGATION --allow-different-key' && logged 'essai isolé'; }
check "dérogation annoncée en clair, avec la clé DIFFÉRENTE" dispensation_told
switched_by_dispensation() {
    healthy "$dst_port" && [ "$(dst_sql 'SELECT count(*) FROM users WHERE two_factor_secret IS NOT NULL' "$dst_database")" = 1 ] \
        && [ -z "$(waiting_database)" ] && [ "$(replaced_databases | grep --count .)" -eq $(($(grep --count . <<< "$replaced_before") + 1)) ]
}
check "base à l'autre clé en service, application en bonne santé, base précédente conservée" switched_by_dispensation
check "à la fin : ni archive en clair dans le conteneur de la base, ni dossier de travail sur l'hôte" nothing_left
