# SimpleBudget — manuel de l'administrateur et du mainteneur

Pour la personne qui installe SimpleBudget sur un serveur, le met à jour, le sauvegarde et le dépanne.
L'usage quotidien est décrit dans le [manuel utilisateur](MANUEL-UTILISATEUR.md). Ce manuel ne reprend pas
la documentation de Docker, de PostgreSQL, de GnuPG ou des reverse proxies : il dit ce qui est propre à
SimpleBudget, avec les commandes réelles.

**Ce que ces procédures valent.** Elles ont été essayées sur des installations d'essai et des données
synthétiques (installation neuve, sauvegarde, restauration dans une installation séparée, mise à jour,
Portainer, reverse proxy). Aucune n'a encore été éprouvée sur une installation réelle : faites un premier essai
de restauration avec vos propres sauvegardes avant d'en dépendre.

Sommaire : [1. Deux rôles](#1-deux-rôles-à-ne-pas-confondre) · [2. Architecture](#2-architecture) ·
[3. Installation avec Docker Compose](#3-installation-avec-docker-compose) ·
[4. Installation avec Portainer](#4-installation-avec-portainer) ·
[5. Reverse proxy HTTPS](#5-reverse-proxy-https) · [6. Variables](#6-variables-denvironnement) ·
[7. Développement et production](#7-développement-et-production) ·
[8. Utilisateurs et droits](#8-utilisateurs-et-droits) · [9. Sauvegardes](#9-sauvegardes) ·
[10. Restauration](#10-restauration) · [11. Mise à jour](#11-mise-à-jour-et-retour-arrière) ·
[12. Journaux et diagnostic](#12-journaux-et-diagnostic) ·
[13. Commandes destructrices](#13-commandes-destructrices) · [14. Récupération](#14-récupération)

## 1. Deux rôles à ne pas confondre

- **L'administrateur du serveur** a la main sur la machine, Docker, le fichier de variables et la base. Il
  installe, sauvegarde, restaure, met à jour. **Il peut tout lire** : SimpleBudget ne protège pas les données
  contre une personne qui dispose d'un accès complet à l'hôte et à la base (les montants et les libellés ne
  sont pas chiffrés dans PostgreSQL). Choisissez cette personne en conséquence.
- **L'administrateur applicatif** est un utilisateur de l'application qui a le rôle « administrateur » : il
  crée les utilisateurs et les foyers (§8). Il **ne voit aucune donnée financière d'autrui**, n'exporte que
  ses propres données, et ne peut ni sauvegarder ni restaurer : ces opérations n'existent qu'en ligne de
  commande, sur le serveur.

## 2. Architecture

Deux conteneurs, un volume, rien d'autre : ni Redis, ni file d'attente, ni planificateur, ni service externe.

| Élément | Rôle |
|---|---|
| Service `app` | Apache et PHP 8.3 : l'application Laravel. Image construite depuis le dépôt (`Dockerfile`). Écoute sur le port 80 du conteneur, publié par défaut sur `127.0.0.1:8080` |
| Service `db` | PostgreSQL 16 (image officielle `postgres:16`). **Aucun port publié** : seule l'application l'atteint, par le réseau interne de la pile |
| Volume `db-data` | Les fichiers de PostgreSQL : **toutes** les données (utilisateurs, foyers, comptes, opérations, historiques, imports, sessions, cache) |
| Fichier de variables | `APP_KEY`, `APP_URL`, `DB_PASSWORD`… — hors du dépôt, lisible par vous seul (§3) |

À chaque démarrage, le conteneur `app` refuse de démarrer sans `APP_KEY`, **applique les migrations en
attente**, met la configuration en cache, puis lance Apache (`docker/entrypoint.sh`). Le contrôle de santé
interroge `/up`.

**Ce qui persiste hors de PostgreSQL : rien dans les conteneurs.** Les fichiers importés sont lus puis
oubliés (leur contenu utile est dans la base) ; les fichiers temporaires d'un envoi disparaissent avec le
conteneur. Hors de la base, il n'y a à conserver que ce que vous avez créé vous-même : le fichier de
variables, la configuration du reverse proxy, la clé publique des sauvegardes et vos tâches planifiées.

## 3. Installation avec Docker Compose

Prérequis : une machine Linux avec Docker Engine et son extension Compose (v2), Git, et pour les sauvegardes
`bash`, `gpg`, `flock` et `sha256sum` (présents sur les distributions courantes). Un accès sortant vers
GitHub, Docker Hub et Packagist est nécessaire à la construction de l'image. Aucune image publiée de
SimpleBudget n'existe : **l'image est construite sur place**.

```bash
sudo git clone https://github.com/mengpo1/simplebudget.git /opt/simplebudget
```

```bash
sudo install -d -m 700 /etc/simplebudget
```

```bash
sudo install -m 600 /opt/simplebudget/docker/production.env.example /etc/simplebudget/production.env
```

Renseignez `/etc/simplebudget/production.env` (les commentaires du fichier donnent les commandes) :

- `APP_KEY` — clé de chiffrement de l'application : `echo "base64:$(openssl rand -base64 32)"`. Générée une
  fois, **jamais changée ensuite**, et conservée ailleurs que les sauvegardes (§9).
- `APP_URL` — l'adresse publique, celle du reverse proxy : `https://budget.example.org`.
- `DB_PASSWORD` — `openssl rand -hex 24`. Il est fixé à la création du volume : le changer ensuite dans le
  fichier ne le change pas dans la base.
- `TRUSTED_PROXIES` — obligatoire derrière un reverse proxy (§5).

Dans la suite, `dc` désigne la commande Compose de l'installation, lancée depuis `/opt/simplebudget` :

```bash
alias dc='docker compose --env-file /etc/simplebudget/production.env -f compose.production.yaml'
```

Construire et démarrer, puis vérifier que les deux services sont « healthy » :

```bash
dc up -d --build
```

```bash
dc ps
```

Créer le premier administrateur (il n'y a pas d'inscription publique ; le mot de passe est demandé au
clavier, douze caractères au moins) :

```bash
dc exec app php artisan app:create-admin admin "Votre nom" --household="Nom du foyer"
```

`--household` rattache cet administrateur à son foyer, créé au besoin : depuis l'application, un
administrateur ne peut pas modifier son propre foyer. Ouvrez ensuite l'application **par son adresse HTTPS**
(§5) : le cookie de session n'est envoyé qu'en HTTPS, et une connexion en HTTP simple échoue (§12).

Sans la pile, rien ne démarre à moitié : si `APP_KEY`, `APP_URL` ou `DB_PASSWORD` manque, Compose refuse et
nomme la variable.

## 4. Installation avec Portainer

Essayé avec Portainer CE 2.45 sur un Docker autonome. Aucune image n'est téléchargée depuis un registre :
Portainer **construit l'image** depuis le dépôt Git. La machine doit pouvoir joindre GitHub.

1. *Stacks → Add stack*, nom de la pile : `simplebudget`.
2. Méthode **Repository** (recommandée) : *Repository URL* `https://github.com/mengpo1/simplebudget`,
   *Repository reference* la branche ou l'étiquette à installer (`refs/heads/main`), *Compose path*
   `compose.production.yaml`.
   Variante **Web editor** : collez le contenu de `compose.production.yaml` et ajoutez la variable
   `SIMPLEBUDGET_BUILD_CONTEXT=https://github.com/mengpo1/simplebudget.git#main` (Docker va alors chercher
   lui-même le dépôt pour construire l'image).
3. *Environment variables* : `APP_KEY`, `APP_URL`, `DB_PASSWORD`, `TRUSTED_PROXIES`, et au besoin `APP_PORT`
   ou `APP_BIND` (mêmes valeurs qu'au §3 ; générez-les sur votre poste). S'il en manque une obligatoire,
   Portainer affiche l'erreur de Compose (« required variable DB_PASSWORD is missing a value ») et ne crée
   aucun conteneur.
4. *Deploy the stack*. Les conteneurs s'appellent `simplebudget-app-1` et `simplebudget-db-1`, le volume
   `simplebudget_db-data`. Le port de l'application n'est publié que sur `127.0.0.1` ; celui de la base ne
   l'est pas.
5. Premier administrateur : *Containers → simplebudget-app-1 → Console* (commande `/bin/bash`, utilisateur
   `root`), puis `php artisan app:create-admin admin "Votre nom" --household="Nom du foyer"`.
6. Journaux : *Containers → … → Logs* pour chacun des deux conteneurs.
7. Mise à jour : sauvegardez d'abord (§9, §11), puis *Pull and redeploy* (méthode Repository) ou *Update the
   stack* (Web editor) : Portainer reconstruit l'image à chaque déploiement et recrée le conteneur `app`, qui
   applique les migrations. Pour changer de version, changez la référence (*Repository reference*, ou la
   partie après `#` de `SIMPLEBUDGET_BUILD_CONTEXT`).
8. Sauvegarde et restauration : Portainer ne lance pas de tâche planifiée sur l'hôte. Copiez
   `docker/backup.sh` et `docker/restore.sh` sur la machine (ils se suffisent) et désignez les conteneurs par
   leur nom au lieu d'une commande Compose :

```bash
SIMPLEBUDGET_DB_CONTAINER=simplebudget-db-1 BACKUP_DIR=/var/backups/simplebudget \
BACKUP_PUBLIC_KEY=/etc/simplebudget/backup-public.asc ./backup.sh
```

   Pour `restore.sh`, ajoutez `SIMPLEBUDGET_APP_CONTAINER=simplebudget-app-1` (§10).

Supprimer la pile dans Portainer supprime les conteneurs et **conserve le volume** des données : pour
effacer réellement les données, il faut supprimer le volume à la main, en connaissance de cause (§13).

Non essayé : Portainer en mode Swarm ou Kubernetes, un dépôt privé, les mises à jour automatiques
(« GitOps updates »). Publier une image prête à l'emploi (GHCR) simplifierait cette procédure ; ce n'est pas
fait à ce jour.

## 5. Reverse proxy HTTPS

SimpleBudget ne parle que HTTP, sur la machine seulement : c'est un reverse proxy, que vous choisissez
(Caddy, nginx, Traefik, celui de votre NAS…), qui porte le certificat et l'ouvre au réseau. Quatre réglages
comptent, quel que soit le proxy.

1. **`APP_URL`** est l'adresse HTTPS publique, sans barre finale.
2. **`TRUSTED_PROXIES`** désigne le proxy tel que l'application le voit. Sans lui, l'application ignore les
   en-têtes `X-Forwarded-*` : elle se croit servie en HTTP (liens et formulaires en `http://`, refusés par
   le navigateur) et prend tous les visiteurs pour une seule adresse, celle du proxy, ce qui fait partager à
   tous la limitation des tentatives de connexion. Pour un proxy installé sur la machine et qui atteint
   `127.0.0.1:8080`, c'est la passerelle du réseau Docker de la pile :

```bash
docker network inspect simplebudget_default --format '{{(index .IPAM.Config 0).Gateway}}'
```

   Si ce réseau est recréé (`dc down` puis `dc up`), l'adresse peut changer : revérifiez-la.
   Ne déclarez jamais de proxy de confiance en publiant en même temps le port sur le réseau
   (`APP_BIND=0.0.0.0`) : un visiteur qui atteindrait le port directement choisirait l'adresse sous laquelle
   l'application le voit.
3. Le proxy transmet `Host`, `X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Host` et `X-Forwarded-Port`
   (en remplaçant ceux que le visiteur aurait envoyés lui-même), redirige HTTP
   vers HTTPS et ajoute `Strict-Transport-Security` (l'application pose elle-même les autres en-têtes de
   sécurité, dont `Content-Security-Policy`, et ne pose pas celui-là).
4. **Tailles et délais** : l'application accepte des fichiers d'import de 5 Mo chacun (PHP : 6 Mo par
   fichier, 64 Mo par requête, 120 s par requête). Le proxy doit laisser passer au moins autant : un proxy
   limité à 1 Mo (valeur par défaut de nginx) refuse les imports par une erreur 413.

Configuration de référence pour **Caddy** (certificat obtenu et renouvelé par Caddy) :

```
budget.example.org {
    reverse_proxy 127.0.0.1:8080
    header Strict-Transport-Security "max-age=31536000"
    request_body {
        max_size 64MB
    }
}
```

Configuration de référence pour **nginx** (certificat fourni par vos soins) :

```nginx
server {
    listen 443 ssl;
    server_name budget.example.org;
    ssl_certificate     /etc/ssl/budget.example.org/fullchain.pem;
    ssl_certificate_key /etc/ssl/budget.example.org/privkey.pem;

    client_max_body_size 64m;
    add_header Strict-Transport-Security "max-age=31536000" always;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Port $server_port;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 130s;
    }
}

server {
    listen 80;
    server_name budget.example.org;
    return 301 https://$host$request_uri;
}

# Tout autre nom, et l'accès direct par adresse IP : aucune réponse.
server {
    listen 80 default_server;
    listen 443 ssl default_server;
    ssl_reject_handshake on;
    return 444;
}
```

**Accès direct par adresse IP.** L'application ne vérifie pas le nom d'hôte demandé : c'est le proxy qui
doit ne répondre qu'au nom prévu (dernier bloc ci-dessus ; Caddy ne répond qu'aux noms déclarés). Le port
de l'application reste sur `127.0.0.1` ; le pare-feu de la machine n'ouvre que 80 et 443. PostgreSQL n'a
aucun port publié et ne doit pas en avoir.

## 6. Variables d'environnement

Toutes sont lues dans le fichier de variables (ou dans Portainer) par `compose.production.yaml`.

| Variable | Obligatoire | Défaut | Rôle |
|---|---|---|---|
| `APP_KEY` | oui | — | Clé de chiffrement (secrets de double authentification, cookies, sessions). Ne jamais la changer |
| `APP_URL` | oui | — | Adresse publique HTTPS |
| `DB_PASSWORD` | oui | — | Mot de passe PostgreSQL, fixé à la création du volume |
| `TRUSTED_PROXIES` | derrière un proxy | aucun | Adresse ou réseau du reverse proxy (plusieurs valeurs séparées par des virgules) |
| `APP_BIND` | non | `127.0.0.1` | Adresse d'écoute sur la machine |
| `APP_PORT` | non | `8080` | Port d'écoute sur la machine |
| `SESSION_SECURE_COOKIE` | non | `true` | Cookies envoyés en HTTPS seulement. `false` : essai sans HTTPS, jamais avec des données réelles |
| `APP_NAME` | non | `SimpleBudget` | Nom affiché |
| `DB_DATABASE`, `DB_USERNAME` | non | `simplebudget` | Nom et utilisateur de la base, fixés à la création du volume |
| `SIMPLEBUDGET_BUILD_CONTEXT` | non | `.` | Source de la construction : le dépôt local, ou son adresse Git (Portainer) |

Les scripts de sauvegarde et de restauration ont leurs propres réglages (§9, §10). Le mode production
(`APP_ENV=production`, pas de page de débogage) est fixé par le fichier Compose et ne se règle pas.

## 7. Développement et production

| | Développement (`compose.yaml`, `make dev`) | Production (`compose.production.yaml`) |
|---|---|---|
| Secrets | valeurs par défaut connues de tous (`simplebudget`), fichier `.env` du dépôt | obligatoires, sans valeur par défaut, hors du dépôt |
| PostgreSQL | publié sur `127.0.0.1:5432` pour les tests et `artisan` | aucun port publié |
| Base de tests | créée à côté (`simplebudget_test`) | absente |
| Cookies | `Secure` seulement si la requête arrive en HTTPS | `Secure` toujours |
| Journaux Docker | sans limite | rotation (taille et nombre de fichiers bornés) |
| Fichiers de l'hôte | un script monté dans la base | aucun montage |

**Les identifiants par défaut du développement ne sont pas acceptables en production** : n'exposez jamais
une pile lancée par `compose.yaml` avec ses valeurs par défaut. Les données de démonstration
(`DemoSeeder`) refusent de s'installer hors de l'environnement local.

## 8. Utilisateurs et droits

Tout se fait dans l'application, page « Utilisateurs et foyers », par un administrateur applicatif :
créer un utilisateur (un **mot de passe provisoire** est affiché une fois, à transmettre ; il doit être
changé à la première connexion), créer un foyer, placer un utilisateur dans un foyer, réinitialiser un mot
de passe, retirer une double authentification, donner ou retirer le rôle administrateur, désactiver ou
réactiver un compte. Sur la ligne d'une personne, « Nouveau mot de passe » est visible ; les autres actions
sont dans « Autres actions ». Ces actions sont consignées dans un journal ; la personne concernée lit ce qui la
concerne sur sa page « Sécurité ».

Désactiver un compte ferme aussitôt toutes ses sessions et révoque son « Rester connecté » ; le réactiver ne
rend aucun de ces accès : la personne se reconnecte avec son mot de passe. Réinitialiser un mot de passe
fait de même. Une connexion restée en attente du code de double authentification est abandonnée elle
aussi, même si tout s'est passé dans la même seconde : la personne redonne son mot de passe. « Rester connecté » vaut 30 jours au plus et n'existe pas
pour un compte protégé par la double authentification. Ces révocations suppriment des lignes de la table `sessions` : gardez
`SESSION_DRIVER=database`, que les deux fichiers Compose fixent.

Garde-fous : un administrateur ne peut ni désactiver son propre compte ni modifier son propre foyer ; il
reste toujours au moins un administrateur actif. Une personne titulaire de comptes joints doit les
transmettre à un autre membre avant de changer de foyer : le dernier membre d'un foyer, s'il en est
titulaire, ne peut donc pas en changer. Un foyer quitté par son dernier membre n'accueille plus que cette
personne : pour quelqu'un d'autre, créez un autre foyer. Un administrateur n'accède à aucun compte, opération,
export ou total d'un autre utilisateur.

Depuis le serveur, une seule commande touche aux utilisateurs — créer un administrateur, par exemple quand
plus personne ne peut se connecter comme tel (§14) :

```bash
dc exec app php artisan app:create-admin secours "Administrateur de secours"
```

**Droits sur le serveur.** Le fichier de variables : `root`, mode 600. Le dossier des sauvegardes : mode 700,
fichiers en 600. Le script écrit toujours ses fichiers en 600 et crée le dossier en 700 s'il n'existe pas ;
il ne change pas les droits d'un dossier créé d'avance (`install -d -m 700 <dossier>`). L'appartenance au groupe `docker` équivaut à un accès complet à
la machine et aux données. Dans sa propre instance PostgreSQL, le rôle de l'application est le rôle
propriétaire créé par l'image officielle : il y a tous les droits ; cette instance ne doit servir qu'à
SimpleBudget.

## 9. Sauvegardes

Un **export** fait depuis l'application (CSV, JSON) n'est pas une sauvegarde : il ne contient que les
données lisibles par une personne et ne se réimporte pas. La sauvegarde technique est une archive complète
de la base par `pg_dump`, faite par `docker/backup.sh` depuis le serveur.

**Ce qu'elle contient** : toute la base — utilisateurs, mots de passe (hachés), secrets de double
authentification (chiffrés par `APP_KEY`), foyers, comptes privés et joints de tout le monde, opérations,
historiques, imports, journal d'administration. **Ce qu'elle ne contient pas** : le contenu des sessions et
du cache (chacun se reconnecte après une restauration), et **aucun secret de l'installation** : ni `APP_KEY`,
ni `DB_PASSWORD`.

**Chiffrement.** Une sauvegarde contient les finances de tous les utilisateurs : elle est chiffrée par GnuPG
(OpenPGP) pour une clé publique. Le serveur ne détient **que la clé publique** : il peut écrire des
sauvegardes, pas les relire. Créez la paire de clés **sur une autre machine** (clé sans date d'expiration :
une clé expirée fait échouer les sauvegardes), exportez la clé publique et copiez-la sur le serveur :

```bash
gpg --quick-generate-key "Sauvegardes SimpleBudget <vous@example.org>" default default never
```

```bash
gpg --armor --export "Sauvegardes SimpleBudget" > backup-public.asc
```

**À conserver à part, ailleurs que les sauvegardes** (coffre de mots de passe, support hors ligne) :

| Secret | Sans lui |
|---|---|
| La clé privée OpenPGP et sa phrase de passe | aucune sauvegarde chiffrée n'est lisible |
| `APP_KEY` | la base se restaure, mais les doubles authentifications sont illisibles (§14) |
| Le fichier de variables entier | il faut le reconstituer à la main |

Ne rangez jamais la clé privée ni `APP_KEY` à côté des sauvegardes. `BACKUP_UNENCRYPTED=yes` produit une
sauvegarde en clair : à réserver à un disque déjà chiffré dont vous maîtrisez l'accès.

**Lancer une sauvegarde** (depuis `/opt/simplebudget`) :

```bash
SIMPLEBUDGET_COMPOSE="docker compose --env-file /etc/simplebudget/production.env -f compose.production.yaml" \
BACKUP_DIR=/var/backups/simplebudget BACKUP_PUBLIC_KEY=/etc/simplebudget/backup-public.asc \
docker/backup.sh
```

| Réglage | Défaut | Rôle |
|---|---|---|
| `SIMPLEBUDGET_COMPOSE` | `docker compose -f compose.production.yaml` | Commande Compose de l'installation. La valeur par défaut ne convient que si les variables de la pile sont dans l'environnement : dans une tâche planifiée, donnez toujours `--env-file` (et `-p <projet>` si la commande n'est pas lancée depuis le dossier de l'installation). Un chemin contenant une espace n'est pas accepté |
| `SIMPLEBUDGET_DB_CONTAINER` | — | Nom du conteneur de la base, à la place de Compose (Portainer) |
| `BACKUP_DIR` | `./backups` | Destination |
| `BACKUP_KEEP` | `14` | Nombre de sauvegardes conservées ; les plus anciennes sont supprimées |
| `BACKUP_PUBLIC_KEY` | — | Fichier de la clé publique |

Le script écrit `simplebudget-<date UTC>.dump.gpg`, sa somme `…​.sha256`, et une ligne dans
`BACKUP_DIR/backup.log` : `OK file=… size=… sha256=… encryption=openpgp …` ou `FAILED step=…`. Il relit
l'archive avant de la publier, n'écrit jamais de fichier partiel sous un nom définitif, et refuse de tourner
deux fois en même temps. **Code de sortie** : 0 réussite, 1 échec, 2 refus (réglage ou outil manquant).
L'application reste en service pendant la sauvegarde.

**Automatiser** : c'est le système hôte qui planifie. Avec cron (`/etc/cron.d/simplebudget-backup`) :

```
15 3 * * * root cd /opt/simplebudget && SIMPLEBUDGET_COMPOSE="docker compose --env-file /etc/simplebudget/production.env -f compose.production.yaml" BACKUP_DIR=/var/backups/simplebudget BACKUP_PUBLIC_KEY=/etc/simplebudget/backup-public.asc docker/backup.sh >> /var/log/simplebudget-backup.log 2>&1
```

Avec systemd, un service `simplebudget-backup.service` (`Type=oneshot`, `WorkingDirectory=/opt/simplebudget`,
les mêmes variables par `Environment=`, `ExecStart=/opt/simplebudget/docker/backup.sh`) et un minuteur
`simplebudget-backup.timer` (`OnCalendar=*-*-* 03:15:00`, `Persistent=true`). Sous Portainer : la même
ligne cron sur l'hôte, avec `SIMPLEBUDGET_DB_CONTAINER` (§4).

**Surveiller** : une sauvegarde qui échoue ne prévient personne d'elle-même. Faites remonter le code de
sortie (courriel de cron, `OnFailure=` de systemd) ou surveillez la dernière ligne de `backup.log`.
**Copier ailleurs** : des sauvegardes sur le même disque que la base ne protègent pas d'une panne de disque ;
copiez le dossier (les fichiers sont chiffrés) vers une autre machine ou un stockage externe.
**Essayer** : une sauvegarde réussie ne prouve pas qu'elle se restaure. Refaites de temps en temps une
restauration complète dans une installation séparée (§10).

Le dépôt contient un essai automatique de toute la chaîne sur deux installations jetables
(`docker/backup-restore-test.sh`, une centaine de contrôles, données synthétiques) : utile après une
modification des scripts, pas en production.

## 10. Restauration

En ligne de commande seulement, par `docker/restore.sh`, **en deux temps** : la sauvegarde est d'abord
chargée dans une base d'attente, à côté de la base en service, qui n'est pas touchée ; la mise en service
est une seconde commande, confirmée explicitement, qui **renomme** les bases. La base remplacée est
conservée : rien de ce qui était en service n'est supprimé.

Il faut : la sauvegarde et son fichier `.sha256` côte à côte ; la clé privée dans un trousseau GnuPG
(`GNUPGHOME` si ce n'est pas celui par défaut) ; une installation démarrée, de la même version ou plus
récente que celle de la sauvegarde ; **la même `APP_KEY`** que l'installation d'origine.

**Privilégiez une installation séparée.** Restaurer d'abord dans une installation neuve et isolée — autre
machine, ou autre projet Compose sur la même machine — permet de vérifier la sauvegarde sans toucher à
l'installation en service :

```bash
docker compose -p simplebudget-essai --env-file /etc/simplebudget/essai.env -f compose.production.yaml up -d --build
```

(`essai.env` : la même `APP_KEY`, un autre `APP_PORT`, un autre `DB_PASSWORD`.) Les commandes ci-dessous
visent l'installation désignée par `SIMPLEBUDGET_COMPOSE` (ou par les noms de conteneurs
`SIMPLEBUDGET_DB_CONTAINER` et `SIMPLEBUDGET_APP_CONTAINER`) : **vérifiez-la avant chaque commande**.

```bash
export SIMPLEBUDGET_COMPOSE="docker compose -p simplebudget-essai --env-file /etc/simplebudget/essai.env -f compose.production.yaml"
```

1. Vérifier — somme, déchiffrement, relecture complète de l'archive ; ne modifie rien :

```bash
docker/restore.sh verify /chemin/simplebudget-20260101T031500Z.dump.gpg
```

2. Charger dans la base d'attente (`<base>_restore`). Le script affiche la date de l'archive, le nombre
   d'utilisateurs, de foyers, de comptes et d'opérations, le nombre de migrations que l'application
   appliquera, et **l'état de la clé `APP_KEY`** de l'installation, qu'il essaie sur un secret de double
   authentification de la sauvegarde (trois réponses possibles, tableau ci-dessous). Une clé différente
   n'arrête pas le chargement — la sauvegarde reste consultable dans la base d'attente — mais la mise en
   service sera refusée. Une sauvegarde d'une version **plus récente** que l'application installée est
   refusée :

```bash
docker/restore.sh load /chemin/simplebudget-20260101T031500Z.dump.gpg
```

| Réponse affichée | Ce qui est établi | Mise en service |
|---|---|---|
| `VÉRIFIÉE` | la clé de l'installation déchiffre un second facteur de la sauvegarde : c'est la clé d'origine | possible |
| `DIFFÉRENTE` | elle ne le déchiffre pas : ce n'est pas la clé d'origine | **refusée** (code 18) |
| `NON VÉRIFIABLE` | rien, ni dans un sens ni dans l'autre : la sauvegarde ne contient aucun second facteur, ou l'essai n'a pas pu avoir lieu (la raison est affichée) | possible : comparez d'abord vous-même la variable `APP_KEY` de l'installation à celle de l'installation d'origine |

   La base d'attente se consulte sans rien mettre en service
   (`dc exec db psql --username simplebudget --dbname simplebudget_restore`) ; fermez cette session avant
   `switch`, qui ne renomme pas une base où une session est ouverte.

3. Mettre en service. Le script affiche la cible (projet, conteneurs, base en service et base d'attente
   avec leurs contenus), rappelle l'état de la clé `APP_KEY`, et demande de saisir le
   nom de la base en service ; sans terminal, il exige
   `--confirm=<projet>/<base>`. Il arrête l'application, renomme les deux bases en une transaction, relance
   l'application et attend qu'elle soit en bonne santé :

```bash
docker/restore.sh switch
```

   **Clé `APP_KEY` différente** : `switch` refuse (code 18) avant toute demande de confirmation et avant
   tout arrêt. Rien n'est modifié, l'application reste en service, la base d'attente reste chargée. Remettez
   la clé d'origine dans le fichier de variables de l'installation, appliquez-la (`dc up -d`, qui recrée le
   conteneur de l'application), puis relancez `switch`, qui essaie de nouveau la clé. La confirmation,
   saisie ou donnée par `--confirm`, ne lève jamais ce refus.

   **Dérogation, pour un essai isolé ou en dernier recours** (clé d'origine définitivement perdue, §14) :
   `docker/restore.sh switch --allow-different-key` met en
   service malgré une clé différente, et l'annonce (« DÉROGATION »). Cette option ne confirme rien — la
   confirmation ordinaire reste exigée —, n'a aucun effet quand la clé est vérifiée ou non vérifiable, et
   n'est acceptée que par `switch`. Après une telle mise en service, les doubles authentifications de la
   sauvegarde sont illisibles : les personnes qui en ont une ne se connectent plus tant qu'un administrateur
   applicatif ne la leur a pas retirée (§14). Ne l'employez jamais sur l'installation en service, hors le cas
   où la clé d'origine est définitivement perdue (§14).

4. Vérifier dans l'application : connexion, soldes des comptes, dernières opérations, un compte privé
   toujours invisible aux autres. Si quelque chose ne va pas, revenir à la base précédente :

```bash
docker/restore.sh rollback
```

| Code | Signification |
|---|---|
| 0 | fait |
| 1 | échec (chargement interrompu, renommage refusé…) : la base en service n'a pas changé |
| 2 | refus : usage, réglage, outil manquant |
| 10 | somme SHA-256 absente ou incorrecte : sauvegarde corrompue ou incomplète |
| 11 | clé privée absente ou incorrecte |
| 12 | archive illisible |
| 13 | une base d'attente existe déjà (`load --replace` la remplace) |
| 14 | pas de base d'attente valide, ou pas de base remplacée à rétablir |
| 15 | sauvegarde d'une version plus récente (de PostgreSQL ou de SimpleBudget) |
| 16 | confirmation refusée : rien n'a été modifié |
| 17 | l'application n'est pas en bonne santé après la bascule : `rollback` rétablit la base précédente |
| 18 | clé `APP_KEY` différente de celle de la sauvegarde : mise en service refusée, rien n'a été modifié |
| 19 | une autre restauration est en cours sur la même installation : rien n'a été modifié |

**Une seule restauration à la fois.** Chaque commande — `verify` comprise, qui dépose l'archive déchiffrée
au même endroit que `load` — prend un verrou propre à l'installation visée : un dossier vide
`/tmp/simplebudget-restore-<identifiant du conteneur de la base>.lock`, le même quels que soient le compte
de l'hôte et le dossier d'où le script est lancé. Une seconde commande sur la même installation est refusée
aussitôt (code 19), sans rien modifier ; deux installations différentes ne se gênent pas. Le verrou est tenu
par les processus de la commande, pas par le dossier : il disparaît avec eux, quelle que soit leur fin. Le
dossier vide peut rester dans `/tmp` ; il n'y a jamais rien à supprimer pour débloquer une restauration. Ce
verrou ne vaut que pour les commandes lancées depuis ce même hôte (`flock`, du paquet util-linux, y est
requis, comme pour la sauvegarde).

**Archive déchiffrée.** Pendant `verify` et `load`, l'archive déchiffrée n'existe que dans le conteneur de
la base (`/tmp/simplebudget-restore.dump`), lisible de son seul propriétaire (mode 0600) ; sur l'hôte, un
dossier privé (`/tmp/simplebudget-restore-work.…`, mode 0700) ne reçoit que le compte rendu de gpg, aucune
donnée. Le script supprime l'une et l'autre en sortant : réussite, refus, erreur, `Ctrl-C`, `kill`.

**Interruption ordinaire** (`Ctrl-C`, terminal perdu, `kill`). Un chargement interrompu laisse une base
d'attente **sans marque**, que `switch` refuse ; relancez `load --replace`. Une bascule ou un retour arrière
interrompu relance l'application et dit si les bases ont été échangées.

**Interruption brutale** (`kill -9`, coupure de courant, arrêt de la machine). Le script n'a rien pu
nettoyer, relancer ni dire ; rien de ce qui était en service n'a été supprimé. Vérifiez, dans cet ordre :

| Ce qui peut rester | Le constater | Que faire |
|---|---|---|
| L'application arrêtée (interruption pendant `switch` ou `rollback`) | `dc ps` : `app` absent ou arrêté | `dc up -d` |
| Un échange de bases fait, ou non (même interruption) | `dc exec db psql --username simplebudget --dbname postgres --list` : une base `<base>_replaced_<date>` à l'heure (UTC) de l'interruption existe si l'échange a eu lieu — les deux renommages se font ensemble ou pas du tout | échange fait : contrôlez l'application (étape 4), ou revenez en arrière par `docker/restore.sh rollback` ; échange non fait : la base d'attente est intacte, relancez `docker/restore.sh switch` |
| Une base d'attente sans marque (interruption pendant `load`) | `docker/restore.sh switch` répond « marque absente » (code 14) | `docker/restore.sh load --replace <fichier>`, qui met aussi fin à un chargement resté en cours dans le conteneur ; si vous renoncez, supprimez cette base (§13) |
| L'archive déchiffrée dans le conteneur de la base (interruption pendant `verify` ou `load`) | `dc exec db ls -l /tmp/simplebudget-restore.dump` | la commande `docker/restore.sh` suivante sur cette installation, quelle qu'elle soit (`verify`, `load --replace`…), supprime d'abord cette archive, sous le verrou, et le dit ; ou, aucune restauration n'étant en cours, `dc exec db rm -f /tmp/simplebudget-restore.dump` |
| Un dossier de travail sur l'hôte (compte rendu de gpg, aucune donnée) | `ls -d /tmp/simplebudget-restore-work.*` | supprimez ce dossier (`rm -r`) |
| Du verrou : rien | — | rien à faire. Un code 19 dans les instants qui suivent le `kill -9` du seul script signale qu'une commande Docker qu'il avait lancée (chargement, arrêt de l'application) se termine encore : relancez un peu plus tard |

Les bases remplacées (`<base>_replaced_<date>`) restent dans PostgreSQL et
occupent du disque : une fois la restauration validée, supprimez-les une à une, en relisant le nom (§13).
Elles ne figurent pas dans les sauvegardes suivantes.

## 11. Mise à jour et retour arrière

1. **Version installée** : elle est affichée en pied de page de l'application ; côté serveur,
   `git -C /opt/simplebudget describe --tags --always` et `dc exec app cat VERSION`.
2. **Sauvegarde préalable** : `docker/backup.sh` (§9).
3. **Vérification de la sauvegarde** : `docker/restore.sh verify <fichier>`. Elle demande la clé privée :
   faites-la sur la machine qui la détient, ou apportez la clé le temps de la vérification dans un trousseau
   temporaire (`GNUPGHOME`) que vous supprimez ensuite. À défaut, `sha256sum --check <fichier>.sha256` ne
   prouve que l'intégrité du fichier, pas qu'il se restaure.
4. **Nouvelle version** : lisez ses notes de version, puis

```bash
git -C /opt/simplebudget fetch --tags && git -C /opt/simplebudget checkout <version>
```

5. **Migrations** : elles sont appliquées par le conteneur à son démarrage ; il n'y a rien à lancer.
6. **Redémarrage** :

```bash
dc up -d --build
```

   Lancez toujours Compose **depuis le dossier de l'installation** (ou avec le même `-p <projet>`) : le nom
   du projet désigne le volume des données. Depuis un autre dossier, sans `-p`, Compose démarrerait une
   installation vide à côté de la vôtre — vos données ne seraient pas perdues, mais plus servies.
7. **Contrôles de santé** : `dc ps` (les deux services « healthy »), `dc logs --tail 50 app` (migrations
   appliquées, pas d'erreur), `dc exec app php artisan migrate:status` (aucune migration « Pending »).
8. **Données et permissions** : connectez-vous ; comparez les soldes des comptes et l'accueil à ce
   qu'ils étaient ; vérifiez avec un second utilisateur qu'un compte privé reste invisible.

**Retour arrière.** Une ancienne image **n'annule pas** les migrations : si la nouvelle version a modifié la
base, revenir au code précédent ne suffit pas et peut laisser l'application incohérente. Le retour arrière
est la restauration de la sauvegarde préalable :

```bash
git -C /opt/simplebudget checkout <version précédente> && dc up -d --build
```

puis `docker/restore.sh load <sauvegarde préalable>` et `docker/restore.sh switch` (§10). `--build` est
indispensable : la construction de la nouvelle version a repris le nom de l'image, et sans lui Compose
relancerait la nouvelle. Ce qui a été saisi depuis la mise à jour est perdu : décidez vite. Si `migrate:status` montrait, avant et après, la même liste
de migrations, la base n'a pas changé et le retour au code précédent suffit.

**Correctifs de sécurité des images.** Sans changer de version de SimpleBudget, reconstruisez de temps en
temps l'image sur des images de base à jour et récupérez la dernière image corrective de PostgreSQL 16
(même procédure : sauvegarde d'abord) :

```bash
dc build --pull
```

```bash
dc pull db
```

```bash
dc up -d
```

N'essayez jamais une mise à jour ou une restauration pour la première fois sur l'installation en service :
répétez-la sur une installation séparée chargée d'une sauvegarde (§10).

## 12. Journaux et diagnostic

Les journaux de l'application et d'Apache sortent sur la sortie du conteneur ; Docker les fait tourner
(taille bornée). Ils ne contiennent ni montant ni libellé : une erreur de base y est consignée sans les
valeurs de sa requête.

```bash
dc ps
```

```bash
dc logs --tail 100 app
```

```bash
dc logs --tail 100 db
```

```bash
dc exec app php artisan migrate:status
```

```bash
dc exec db pg_isready --username simplebudget --dbname simplebudget
```

```bash
curl --fail --silent --output /dev/null --write-out '%{http_code}\n' http://127.0.0.1:8080/up
```

| Symptôme | Cause probable | Remède |
|---|---|---|
| Compose refuse : « APP_KEY est obligatoire… » | variable absente du fichier, ou `--env-file` oublié | compléter le fichier ; utiliser l'alias `dc` |
| `app` redémarre en boucle, journal : « password authentication failed » | `DB_PASSWORD` modifié après la création du volume | remettre l'ancien mot de passe dans le fichier |
| `app` redémarre en boucle après une mise à jour, journal : erreur de migration | migration en échec | retour arrière (§11) ; conserver le journal |
| La connexion ramène à la page de connexion, ou « 419 Page expirée » | cookie `Secure` alors que la page est en HTTP | passer par l'adresse HTTPS du proxy |
| Derrière le proxy, la connexion ne part pas : le formulaire vise une adresse en `http://`, que le navigateur bloque | `TRUSTED_PROXIES` absent ou périmé (réseau Docker recréé) | §5 ; puis `dc up -d` |
| « Trop de tentatives » à la connexion pour tout le monde | même cause : tous les visiteurs ont l'adresse du proxy | §5 |
| Erreur 413 à l'import | limite de taille du proxy | §5 |
| Erreur 504 à l'import ou à l'export | délai du proxy inférieur à 120 s | §5 |
| À la connexion : « La double authentification de ce compte est illisible… » | `APP_KEY` différente de celle qui a chiffré les secrets (restauration, clé changée) | remettre la clé d'origine ; sinon §14 |
| `restore.sh` : code 15 | sauvegarde plus récente que l'application | mettre l'application à jour, puis `load --replace` |
| `restore.sh` : code 18 | la clé `APP_KEY` de l'installation n'est pas celle de la sauvegarde | remettre la clé d'origine, `dc up -d`, relancer `switch` (§10) |
| `restore.sh` : code 19 | une autre commande `restore.sh` vise la même installation, ou une commande Docker lancée par un script tué se termine encore | attendre sa fin ; il n'y a rien à supprimer (§10) |
| Disque plein | sauvegardes, bases remplacées, images Docker anciennes | `BACKUP_KEEP` ; supprimer les bases remplacées validées ; `docker image prune` |

### Volumes et temps de réponse

Mesures sur des données synthétiques (30 000 puis 100 000 opérations, un foyer de deux personnes), sur la
machine d'essai : des ordres de grandeur, pas des garanties.

| Parcours | 30 000 opérations | 100 000 opérations |
|---|---:|---:|
| Pages de consultation (registre, accueil, analyses, santé, crédits, patrimoine, foyer) | moins de 0,35 s | moins de 0,5 s |
| Charges et abonnements | 0,2 s | 0,65 s |
| Export du registre entier (18 000 puis 61 000 lignes visibles) | 2 s | 7 s |
| Export complet des données d'une personne | 6 s | 19 s |
| Import d'un relevé de 5 000 lignes : aperçu, puis confirmation | 0,6 s, puis 2,2 s | 0,7 s, puis 2,3 s |
| Détection des charges récurrentes (au plus une fois par jour et par compte, ou à la demande) | 0,5 s | moins de 1,8 s |
| Changement de foyer d'une personne | 0,5 à 0,65 s | 1,7 à 2,1 s |

La mémoire d'une requête reste sous 60 Mo, sauf l'import d'un relevé de 5 000 lignes sur un compte déjà dense
(jusqu'à 125 Mo ; limite de l'image : 512 Mo). Aucun cache n'est à régler. Deux pistes mesurées n'ont pas été
appliquées et attendent une décision ([ROADMAP.md](ROADMAP.md)) : un index pour les paiements des charges
récurrentes, et le réglage `jit = off` de PostgreSQL, qui accélère les pages profondes du registre.

## 13. Commandes destructrices

À ne jamais lancer sur une installation qui porte des données réelles sans sauvegarde vérifiée :

| Commande | Effet |
|---|---|
| `docker compose … down --volumes` (ou `-v`), `docker volume rm …_db-data` | **efface toute la base** |
| `php artisan migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe` | effacent toutes les tables |
| `php artisan migrate:rollback` | annule des migrations et peut supprimer des colonnes et leurs données |
| `php artisan key:generate`, changer `APP_KEY` | rend illisibles les secrets de double authentification, ferme toutes les sessions |
| `DROP DATABASE …` dans `psql` | supprime une base ; ne l'utilisez que pour une base remplacée (`…_replaced_…`) ou une base d'attente abandonnée (`…_restore`), nom relu |
| `docker/restore.sh load --replace` | supprime la base **d'attente** précédente (jamais la base en service) |
| `docker/restore.sh switch --allow-different-key` | met en service une sauvegarde dont les doubles authentifications seront illisibles ; essai isolé, ou dernier recours quand la clé d'origine est définitivement perdue (§10, §14) |
| Supprimer des fichiers de `BACKUP_DIR` | perte de sauvegardes ; la rotation s'en charge (`BACKUP_KEEP`) |

Supprimer une base remplacée, une fois la restauration validée :

```bash
dc exec db psql --username simplebudget --dbname postgres --command 'DROP DATABASE simplebudget_replaced_20260101t031500z'
```

`docker compose … down` (sans `--volumes`) et la suppression d'une pile dans Portainer arrêtent et suppriment
les conteneurs mais **conservent** les données.

## 14. Récupération

| Situation | Que faire |
|---|---|
| Un utilisateur a oublié son mot de passe | un administrateur applicatif le réinitialise (mot de passe provisoire) |
| Un utilisateur a perdu son appareil de double authentification | ses codes de secours ; sinon un administrateur applicatif retire sa double authentification |
| Plus aucun administrateur ne peut se connecter | créer un administrateur depuis le serveur (§8) ; l'action est consignée au journal |
| Mise à jour ratée | retour arrière par la sauvegarde préalable (§11) |
| Erreur de manipulation dans la base | restaurer la dernière sauvegarde dans une installation séparée, vérifier, puis restaurer en service (§10) |
| Volume perdu, disque ou machine hors service | nouvelle installation (§3) avec **le même fichier de variables**, puis restauration (§10) |
| `APP_KEY` perdue | la base se restaure et les mots de passe fonctionnent, mais les doubles authentifications sont illisibles, et `restore.sh switch` refuse une sauvegarde qui en contient (code 18) : voir ci-dessous |
| Clé privée des sauvegardes perdue | les sauvegardes chiffrées existantes sont définitivement illisibles : créer une nouvelle paire, remplacer la clé publique, refaire une sauvegarde aussitôt |

**Après la perte d'`APP_KEY`** : générez-en une nouvelle et démarrez. Toutes les sessions sont fermées. Les
mots de passe ne dépendent pas de cette clé. Les utilisateurs qui avaient activé la double authentification
ne peuvent plus la franchir : un administrateur applicatif sans double authentification (au besoin créé
depuis le serveur, §8) la retire à chacun sur la page « Utilisateurs et foyers », et chacun la réactive.
Si vous devez en plus restaurer une sauvegarde qui contient des doubles authentifications, `switch` la
refusera sous la nouvelle clé (code 18) : c'est le seul cas, hors essai isolé, où
`switch --allow-different-key` s'emploie sur l'installation en service (§10).
