# UX-08 — mise à jour de l'instance de production

Procédure préparée le 2026-12-24 à la demande du porteur, pour mettre en service la refonte UX (UX-01 à
UX-08) sur l'instance Docker existante, **sans réinitialiser ses données**. Elle applique au cas présent la
procédure générale du `MANUEL-ADMINISTRATEUR.md` (§9 sauvegardes, §10 restauration, §11 mise à jour et
retour arrière), qui reste la référence.

**Statut** : préparée, **non exécutée**. Claude n'intervient pas en production : c'est le porteur qui la
déroule, **après** la vérification finale de ChatGPT, la fusion de la PR 23 dans `main` par le porteur et une
CI de `main` verte. Elle n'a été répétée sur aucune installation réelle ; la version actuellement en service
n'est pas connue ici (étape 2).

## Ce que la mise à jour change, et ne change pas

- **Aucune migration** dans UX-08 : `database/migrations` est identique entre `main` avant UX-08 (`862f305`)
  et la PR 23 (vérifié par `git diff 862f305 -- database/migrations`, vide). La dernière migration du dépôt
  est `2026_12_11_000000_add_auth_generation_to_users`, ajoutée par le commit `96dfbee` du 2026-12-04 : aucune
  migration n'a été ajoutée depuis (vérifié par `git log -- database/migrations`). Si l'instance est plus ancienne, les migrations
  manquantes s'appliquent au démarrage du conteneur `app`, comme à chaque mise à jour (manuel, §11) : l'étape 2
  le dit d'avance.
- **Aucune donnée réécrite** : la refonte change les écrans, pas les règles financières ni les données ; aucune
  commande de cette procédure ne vide, ne recrée ni ne reclasse quoi que ce soit.
- **Version affichée** : `VERSION` reste `1.0.0-rc.1` ; la mise à jour se repère au commit.
- **Pour les personnes** : chacun retrouve ses comptes, opérations et catégories. Les sessions sont en base
  et `APP_KEY` ne change pas : elles devraient rester ouvertes (non vérifié sur une installation). Après une
  restauration (cas B), chacun se reconnecte : une sauvegarde ne contient pas les sessions (manuel §9).

## À ne jamais faire pendant cette mise à jour

`docker compose down -v`, `docker volume rm`, `docker volume prune`, `docker system prune --volumes`, `php artisan migrate:fresh`, `migrate:refresh`,
`migrate:reset`, `migrate:rollback` ou `db:wipe` ; lancer Compose depuis un autre dossier ou avec un autre
`-p` (une installation vide démarrerait à côté de la vôtre, manuel §11) ; changer `APP_KEY` ou
`DB_PASSWORD` (manuel §6 et §13).

## 0. Préalables

- PR 23 fusionnée par le porteur, CI de `main` verte ; noter le commit de fusion : `<cible>`.
- Clé publique des sauvegardes sur le serveur, clé privée sur une autre machine (manuel §9).
- Prévenir les utilisateurs : aucune saisie entre la sauvegarde (étape 1) et la fin des contrôles (étape 4) ;
  une saisie faite entre-temps serait perdue en cas de restauration.
- Recommandé : répéter d'abord la procédure sur une installation séparée chargée de la dernière sauvegarde
  (manuel §10, « Privilégiez une installation séparée »).

Les commandes supposent l'installation du manuel (§3) : dépôt dans `/opt/simplebudget`, variables dans
`/etc/simplebudget/production.env`.

```bash
cd /opt/simplebudget
alias dc='docker compose --env-file /etc/simplebudget/production.env -f compose.production.yaml'
export SIMPLEBUDGET_COMPOSE="docker compose --env-file /etc/simplebudget/production.env -f compose.production.yaml"
```

`SIMPLEBUDGET_COMPOSE` sert aux deux scripts, `backup.sh` et `restore.sh`. `restore.sh` demande la clé privée
(`GNUPGHOME`, manuel §10) : apportez-la seulement le temps d'une vérification ou d'une restauration.

## 1. Sauvegarde PostgreSQL préalable

```bash
BACKUP_DIR=/var/backups/simplebudget BACKUP_PUBLIC_KEY=/etc/simplebudget/backup-public.asc docker/backup.sh
```

Code de sortie **0** obligatoire, sinon s'arrêter (`/var/backups/simplebudget/backup.log` dit l'étape). Noter
le fichier produit, `simplebudget-<date>.dump.gpg`, et son `.sha256` : `<sauvegarde>`. Le script ne garde que
les `BACKUP_KEEP` dernières sauvegardes (14 par défaut) : celle-ci peut effacer la plus ancienne ; copiez-la
au besoin avant.

Vérifier qu'elle se relit (manuel §11, point 3). `verify` lit l'archive dans le conteneur `db` : le faire sur
le serveur, la clé privée apportée le temps de la vérification dans un trousseau temporaire, ou sur une
installation d'essai (manuel §10) :

```bash
export GNUPGHOME=$(mktemp -d)
gpg --import <clé privée>
docker/restore.sh verify <sauvegarde>
```

Code de sortie **0** obligatoire, sinon s'arrêter (10 empreinte, 11 clé, 12 archive illisible, 15 version
plus récente : manuel §10). Gardez le trousseau temporaire seulement si un retour arrière du cas B peut être
nécessaire ; sinon, et en tout cas après l'étape 4 :

```bash
rm -rf "$GNUPGHOME"; unset GNUPGHOME
```

Copier la sauvegarde et son `.sha256` hors du serveur avant d'aller plus loin.

## 2. État avant la mise à jour

```bash
git rev-parse HEAD | tee /root/sb-avant-commit.txt          # <précédente>
git status --short                                          # doit être vide
dc ps                                                       # app et db « healthy »
dc exec app php artisan migrate:status | tee /root/sb-avant-migrations.txt
```

Noter aussi, dans l'application, quelques repères : soldes de « Gestion des comptes », revenus et dépenses
du mois de l'accueil, nombre d'opérations à catégoriser. Puis :

```bash
git fetch origin main
git log --oneline <précédente>..<cible> -- database/migrations
```

Cette liste est celle des migrations qui seront appliquées, et **c'est elle qui choisit le retour arrière**
(étape 5) : vide si l'instance contient déjà le commit `96dfbee` (2026-12-04), ce qui est le cas attendu.

## 3. Mise à jour

```bash
git checkout <cible>
dc up -d --build
```

Le conteneur `app` est reconstruit et recréé. Le volume de la base n'est pas touché ; le conteneur `db` n'est
recréé que si sa définition a changé (instance plus ancienne), ses données restant dans le volume.

## 4. Contrôles

```bash
dc ps                                                       # les deux services « healthy »
dc logs --tail 50 app                                       # pas d'erreur au démarrage
dc exec app php artisan migrate:status | diff /root/sb-avant-migrations.txt -
```

Le `diff` est vide si la liste de l'étape 2 l'était ; sinon, il ne doit montrer que ces migrations, passées à
« Ran ». Aucune ne doit rester « Pending ».

Dans l'application :

1. Connexion ; l'accueil s'affiche, ses revenus et dépenses du mois sont ceux de l'étape 2 (si l'instance
   précédait UX-05, un mois sans donnée ne s'affiche plus « 0,00 € » : AD-036, ce n'est pas un écart).
2. « Gestion des comptes » : mêmes soldes qu'à l'étape 2.
3. « Opérations », onglet « À catégoriser » : titre « Par libellé (du plus fréquent au plus rare) » et son
   ⓘ ; sous un groupe, le choix d'une catégorie annonce ce qu'il fera, avant validation. Ne rien valider
   pour ce contrôle.
4. Un ⓘ de l'accueil s'ouvre et se referme.
5. Avec un second utilisateur : un compte privé de l'autre reste invisible, ses montants aussi.

Si un contrôle échoue : retour arrière.

## 5. Retour arrière

**Cas A — aucune migration appliquée** (liste de l'étape 2 vide) : la base n'a pas changé de structure, le
code précédent suffit, et rien de ce qui a été saisi depuis n'est perdu.

```bash
git checkout <précédente>
dc up -d --build
```

`--build` est indispensable : la nouvelle image a repris le nom de l'ancienne (manuel §11).

**Cas B — des migrations ont été appliquées, ou les données paraissent fausses** : revenir au code précédent
comme au cas A, puis restaurer la sauvegarde préalable, en deux temps (manuel §10) :

```bash
docker/restore.sh load <sauvegarde>
docker/restore.sh switch
```

`switch` affiche la cible et l'état de `APP_KEY`, puis demande de taper le nom de la base : lisez ces lignes
avant de confirmer (un état `DIFFÉRENTE` refuse la bascule ; `NON VÉRIFIABLE` demande de comparer vous-même
`APP_KEY`, manuel §10). `--confirm=<projet>/<base>` ne sert qu'aux usages sans terminal. La
base remplacée n'est pas supprimée : elle reste à côté, et `docker/restore.sh rollback` la remet en service.
Ce qui a été saisi entre la sauvegarde et la restauration est perdu : décider vite. Refaire ensuite les
contrôles de l'étape 4 sur la version précédente.

## Variante Portainer

Sauvegarde et vérification comme à l'étape 1, avec `backup.sh` et `restore.sh` copiés sur l'hôte et les
conteneurs désignés par leur nom (`SIMPLEBUDGET_DB_CONTAINER=simplebudget-db-1`, et pour `restore.sh`
`SIMPLEBUDGET_APP_CONTAINER=simplebudget-app-1`, manuel §4, point 8). État avant : noter la *Repository
reference* en service (`<précédente>`) et `docker exec simplebudget-app-1 php artisan migrate:status` ; la
liste des migrations à appliquer se lit sur GitHub, ou par `git log` dans un clone. Mise à jour : *Repository
reference* `refs/heads/main` (ou le commit `<cible>`), puis *Pull and redeploy* ; contrôles de l'étape 4 avec
`docker exec`. Retour arrière : référence précédente et *Pull and redeploy* (cas A), puis `restore.sh` comme
au cas B. Supprimer la pile conserve le volume, mais ne le faites pas : ce n'est pas nécessaire.

## Limites

Non exécutée, non répétée ; la version en service et sa disposition exacte (Compose ou Portainer, noms des
dossiers et des fichiers) ne sont pas connues ici : adapter les chemins avant de commencer. Les réserves de la
réception (Q4, VoiceOver, NVDA) restent ouvertes après la mise en service.
