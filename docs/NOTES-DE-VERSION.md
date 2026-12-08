# Notes de version — SimpleBudget 1.0.0-rc.1

Version **candidate**, proposée comme première version stable et validée comme candidate par le porteur le
2026-12-04. Elle n'est pas publiée : aucune étiquette Git, aucune release, aucune image. Elle deviendra `1.0.0`
sur décision du porteur.

## Ce que « candidate » veut dire

Tout ce qui est annoncé ici a été vérifié sur des **données synthétiques** et des **installations d'essai** :
tests automatiques, installation neuve, sauvegarde puis restauration effective dans une installation séparée,
mise à jour depuis la version précédente, déploiement par Portainer, service derrière un reverse proxy HTTPS.
Rien n'a été vérifié sur une installation réelle ni sur des relevés bancaires réels. En particulier :

- **aucun format de banque réelle n'est validé** : l'import CSV et OFX a été essayé sur des fichiers
  synthétiques ; vérifiez toujours la prévisualisation ;
- les procédures de sauvegarde et de restauration sont à répéter une première fois avec vos propres
  sauvegardes avant d'en dépendre.

## Prérequis

- Une machine Linux avec Docker Engine et Compose v2 (essais : Docker 29, Compose 5), Git ; un accès sortant
  vers GitHub, Docker Hub et Packagist pour construire l'image.
- Un reverse proxy HTTPS devant l'application (Caddy, nginx ou autre) et un nom de domaine.
- Pour les sauvegardes et la restauration : `bash`, `gpg` (GnuPG 2), `flock`, `sha256sum` sur le serveur ; une paire de clés
  OpenPGP créée ailleurs.
- Aucun autre service : ni Redis, ni file d'attente, ni planificateur, ni service externe.

## Installation

[Manuel administrateur](MANUEL-ADMINISTRATEUR.md) : §3 (Docker Compose), §4 (Portainer), §5 (reverse proxy).
L'usage est décrit dans le [manuel utilisateur](MANUEL-UTILISATEUR.md).

## Mise à jour depuis une version de développement

La procédure générale est au §11 du manuel administrateur : sauvegarde, vérification, nouvelle version,
redémarrage, contrôles. Points propres à cette version :

- **Sauvegardez d'abord**, avec le script de cette version, qui fonctionne aussi sur une installation
  lancée par `compose.yaml` : `SIMPLEBUDGET_COMPOSE="docker compose -f compose.yaml" docker/backup.sh`.
- **Reverse proxy : déclarez `TRUSTED_PROXIES`.** Jusqu'ici l'application croyait d'office tout proxy d'un
  réseau privé. Elle n'en croit plus aucun par défaut : sans ce réglage, derrière un proxy HTTPS, la
  connexion ne fonctionne plus (manuel administrateur, §5).
- **Cookies** : `compose.yaml` ne force plus `SESSION_SECURE_COOKIE=false` ; les cookies sont `Secure` dès que
  la requête arrive en HTTPS par un proxy déclaré. Retirez cette ligne de votre fichier `.env` si elle y est.
  Avec `compose.production.yaml`, ils sont toujours `Secure` : en HTTP simple, la page de connexion
  s'affiche mais l'envoi du formulaire répond « 419 Page expirée ». Passez par l'adresse HTTPS.
- **Passer à `compose.production.yaml`** est recommandé pour des données réelles. Le projet Compose et le
  volume restent les mêmes si le nom du projet ne change pas (`-p`, ou le nom du dossier). `DB_PASSWORD`
  devient obligatoire et doit être **celui déjà fixé dans le volume** (par défaut `simplebudget` en
  développement) : changez d'abord le mot de passe du rôle dans PostgreSQL si vous voulez le renforcer. Avec un
  autre mot de passe, l'application redémarre en boucle (« password authentication failed ») sans rien
  abîmer. Le port de la base n'est plus publié : un outil de la machine qui s'y connectait cesse de
  fonctionner (les scripts de sauvegarde passent par `docker exec`).
- **Nom du projet** : lancez la nouvelle version depuis le même dossier, ou avec le même `-p <projet>`. Un
  autre nom de projet désigne un autre volume : l'application démarrerait vide, à côté de vos données.
- **Une opération de schéma** depuis la dernière version de développement (fin du lot 7) : au premier
  démarrage, une colonne vide est ajoutée aux utilisateurs (`users.auth_generation`, la génération des accès
  d'un compte). Aucune donnée existante n'est modifiée ; personne n'est déconnecté par cette opération.
  Depuis une version plus ancienne, les migrations manquantes sont appliquées au démarrage, comme à chaque
  mise à jour.
- **Politique de sécurité de contenu** : le navigateur n'exécute plus que les scripts de l'application. Une
  extension de navigateur qui injecte des scripts dans la page peut être bloquée.
- **« Rester connecté »** : les connexions mémorisées par une version antérieure (400 jours) ne sont plus
  reconnues. Chacun se reconnecte une fois ; la case vaut désormais 30 jours au plus, et plus du tout pour
  un compte protégé par la double authentification.

Une ancienne image n'annule pas les migrations : le retour arrière est la restauration de la sauvegarde
préalable (manuel administrateur, §11). Pour revenir au code précédent, reconstruisez (`--build`) : la
nouvelle image a repris le nom de l'ancienne.

## Limites connues

Les limites sont tenues à jour dans [FINANCE.md](FINANCE.md) §5 et [SECURITY.md](SECURITY.md) §3. Les
principales, pour décider d'installer :

- **Administrateur du serveur** : qui a la main sur l'hôte et la base lit tout ; les données ne sont pas
  chiffrées dans PostgreSQL. Seules les sauvegardes le sont.
- **Administrateur applicatif** : il ne lit aucune finance d'autrui, mais il peut réinitialiser un mot de
  passe ou retirer une double authentification, donc prendre la place d'une personne ; l'action est
  consignée dans le journal de cette personne.
- **Durée d'un changement de foyer** : elle dépend du nombre d'opérations privées à reclasser, et un
  administrateur applicatif qui la chronomètre peut en déduire un ordre de grandeur. Réduite dans cette
  version, pas supprimée.
- **Imports** : un compte par fichier ; formats QIF, QFX, XLSX et CAMT non lus ; aucun profil de banque prêt
  à l'emploi. Le séparateur de milliers d'un CSV est proposé d'après les montants du fichier, ou demandé
  quand ils ne permettent pas de trancher. Une ligne dont la date ou le montant ne se lit pas n'est jamais
  importée : elle est annoncée avant la confirmation, un import sans elle demande une acceptation explicite,
  et elle reste à saisir à la main (manuel utilisateur §4).
- **Calculs** : seuls les prêts à taux fixe et à échéances constantes sont calculés ; les seuils de détection
  des charges récurrentes et des dépenses inhabituelles sont fixes ; une période postérieure aux dernières
  données d'un compte n'est pas signalée comme incomplète.
- **Session** : « Rester connecté sur cet appareil » vaut 30 jours au plus et n'existe pas pour un compte
  protégé par la double authentification ; sans elle, l'appareil rouvre l'accès sans mot de passe pendant ce
  délai. Se déconnecter ne ferme pas les sessions des autres appareils (changer de mot de passe ou confirmer
  une double authentification le fait).
- **Restauration** : la mise en service d'une sauvegarde est refusée quand la clé `APP_KEY` de l'installation
  est constatée différente de celle de la sauvegarde ; elle ne peut l'être que si la sauvegarde contient au
  moins une double authentification — sinon la clé est dite « non vérifiable » et c'est à vous de la
  comparer. Une seule restauration à la fois par installation, depuis un même serveur.
- **Exploitation** : une sauvegarde qui échoue ne prévient personne d'elle-même ; les bases remplacées par
  une restauration sont à supprimer à la main ; Portainer en mode Swarm ou Kubernetes n'a pas été essayé.
- **Dépôt** : la protection de la branche `main` sur GitHub n'est pas configurée (réglage du dépôt, à la main
  du porteur).
- **Navigateur** (depuis la refonte de l'interface, après la version candidate) : le panneau « Plus » de la
  barre du bas et le menu de l'utilisateur reposent sur l'attribut `popover` — Chrome ou Edge 114, Safari 17,
  Firefox 125, ou plus récents. Sur un navigateur plus ancien, ces deux menus ne s'ouvrent pas à la demande
  (comportement non essayé). L'interface n'a été vérifiée que dans Chromium, sans téléphone réel ni lecteur
  d'écran réel ([DESIGN.md](DESIGN.md) §9).

## Fonctionnalités reportées

Hors de cette version, volontairement ([ROADMAP.md](ROADMAP.md)) : synchronisation bancaire (lots BANK,
indépendants) ; budget prévisionnel et enveloppes ; espèces ; quotes-parts de propriété du patrimoine ;
dépense commune payée depuis un compte privé ; dettes entre membres ; crédits à taux variable ou à échéances
non constantes ; rapprochement d'une dépense de santé privée avec un remboursement reçu sur un compte joint ;
rattachement manuel d'un nouveau tarif à une récurrence ; application mobile native ; partie double.

## Images de base

L'image applicative est construite sur place depuis `php:8.3-apache` et `composer:2` ; la base est
`postgres:16`. Les étiquettes suivent les versions correctives : reconstruisez régulièrement pour recevoir
les correctifs de sécurité (manuel administrateur, §11). Empreintes relevées lors des essais du 2026-12-04,
pour qui veut reproduire exactement :

| Image | Version | Empreinte |
|---|---|---|
| `php:8.3-apache` | PHP 8.3.37 | `sha256:28e8ffe3a7265b554113c252d42f1367edcc7f2d4d925f87c31b8529e1e58fcd` |
| `composer:2` | — | `sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365` |
| `postgres:16` | PostgreSQL 16.16 | `sha256:ce81150802644ddfac1db4da9e63be6f2a3818aa6ee98a7a28838aeea65dc37a` |

## Licences

SimpleBudget est distribué sous licence AGPL-3.0-or-later. Cette version n'ajoute aucune dépendance. Les 98
paquets PHP de production sont sous licences MIT, BSD, Apache-2.0 (ou, pour deux d'entre eux, au choix BSD ou
GPL), compatibles ; `composer audit` ne signalait aucune vulnérabilité connue le 2026-12-04. Le code repris
d'autres projets et sa provenance sont dans [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md). Les outils
appelés par les scripts d'exploitation (`pg_dump`, `pg_restore`, GnuPG, Docker) ne sont pas redistribués.
