# SimpleBudget

Application libre et auto-hébergée pour observer, comprendre et analyser ses finances personnelles réelles :
revenus, dépenses ligne par ligne, charges fixes, abonnements, santé, crédits, patrimoine, foyer.
Laravel et PostgreSQL ; utilisable avec de simples imports de fichiers bancaires.

**État : comptes, registre, imports, catégories, analyses, charges fixes, abonnements, santé, crédits,
patrimoine, finances du foyer, exports, sauvegarde et restauration (LOT-01 à LOT-08) — version candidate
`1.0.0-rc.1`, vérifiée sur des données synthétiques seulement.** On peut se connecter, administrer les utilisateurs et les foyers, tenir ses comptes,
importer ses relevés, classer ses opérations, comprendre ses dépenses réelles mois par mois et année par
année, suivre ses charges fixes et ses abonnements, vérifier ce que l'application trouve d'inhabituel,
rapprocher ses remboursements de santé de ses dépenses, suivre ses crédits avec leur tableau
d'amortissement, lire son patrimoine brut et net à une date — comptes, épargne, actifs valorisés à la main,
crédits —, répartir les dépenses des comptes joints entre les membres du foyer et exporter ses données en
CSV ou en JSON. Ce n'est pas un outil de budget prévisionnel ni d'enveloppes : aucune opération future
n'est créée, ni acceptée. Suite : [docs/ROADMAP.md](docs/ROADMAP.md).

## Démarrer

Prérequis : Git, make, Python 3, PHP 8.3 ou plus, Composer, Docker avec Compose.

```bash
make bootstrap
```

Vérifie les outils, installe les hooks Git et les dépendances PHP, crée `.env` avec une clé d'application.

```bash
make dev
```

Construit et lance l'application et PostgreSQL : http://localhost:8080. Dans un autre terminal, créez le premier
administrateur (il n'y a pas d'inscription publique) :

```bash
docker compose exec app php artisan app:create-admin admin "Votre nom" --household="Nom du foyer"
```

L'option `--household` rattache cet administrateur à son foyer (créé au besoin) : depuis l'application, un
administrateur ne peut pas modifier son propre foyer. Les actions sensibles de l'administration (mot de passe
réinitialisé, double authentification retirée, foyer ou rôle modifié, compte désactivé) sont consignées dans un
journal que la personne concernée consulte sur sa page « Sécurité ».

Le conteneur tourne toujours en mode production et n'écoute que sur la machine (`APP_BIND` dans `.env`).
`make dev` sert à essayer et à développer : ses identifiants par défaut sont connus de tous.

**Pour une installation réelle**, utilisez `compose.production.yaml` (secrets obligatoires, base non publiée)
derrière un reverse proxy HTTPS, et mettez en place les sauvegardes chiffrées : tout est décrit, commandes
comprises, dans le [manuel administrateur](docs/MANUEL-ADMINISTRATEUR.md) (Docker Compose, Portainer, reverse
proxy, sauvegarde, restauration, mise à jour, diagnostic). L'usage quotidien est dans le
[manuel utilisateur](docs/MANUEL-UTILISATEUR.md).

Une fois connecté : « Gestion des comptes » pour créer vos comptes (privés ou joints, avec leur solde initial), les
archiver ou les rapprocher d'un solde constaté à la banque ; « Opérations » pour saisir dépenses, revenus et
virements, les rechercher, les filtrer et les corriger. Une opération supprimée peut être restaurée, et chaque
ligne garde son historique.

« Importer » pour alimenter le registre depuis les relevés de votre banque, en quatre étapes : le compte et
les fichiers (CSV ou OFX, 5 Mo au plus chacun) ; pour un CSV, la façon de le lire (séparateur, encodage,
format des dates et des montants, colonnes), proposée à partir du fichier et enregistrable comme profil ; la
prévisualisation, où chaque ligne est dite nouvelle, déjà présente ou à trancher, et se décide une à une ; la
confirmation, puis le rapport. Rien n'est écrit dans le registre avant la confirmation ; importer deux fois le
même relevé ne double rien ; un import confirmé peut être annulé depuis son rapport. L'onglet « Virements à
confirmer » d'« Opérations » pour confirmer ou écarter les virements supposés après un import, et pour relier
deux opérations déjà présentes.

« Catégories » pour adapter la nomenclature fournie (catégories et sous-catégories de dépenses et de revenus,
communes au foyer ou privées), en créer, les renommer, les archiver. Chaque opération reçoit une catégorie
automatiquement quand son libellé est reconnu — par vos choix précédents pour le même libellé, sinon par un
dictionnaire local — et reste « non catégorisée » dans le doute ; tout se passe sur votre installation, sans
service externe. Dans « Opérations », la catégorie se corrige d'un clic, pour une ligne ou pour plusieurs
lignes cochées ; un choix fait à la main n'est jamais remplacé, pas même par un nouvel import. Les charges
fixes se marquent de la même façon, ligne par ligne.

L'« Accueil » résume une période (mois ou année en cours ou précédents, ou dates libres) sur tous
vos comptes ou sur ceux que vous cochez : revenus encaissés, dépenses effectuées, entrées et sorties de fonds,
ajustements, et trois indicateurs distincts — solde des flux, liquidités disponibles, reste à vivre après
charges fixes. « Analyses » compare deux mois ou deux années, catégorie par catégorie, et montre l'évolution
mensuelle ; une période incomplète est toujours signalée, et chaque chiffre mène aux opérations qui le
composent. Un remboursement se classe dans la catégorie de la dépense qu'il rembourse : il la diminue alors,
au lieu de compter comme un revenu ; c'est à vous de le dire une première fois, les suivants suivent.

### Mettre à jour

Depuis le LOT-03, une mise à jour conserve les données : les migrations s'ajoutent à la base existante.

```bash
git pull
```

```bash
docker compose up -d --build
```

Le conteneur applique les migrations en attente à son démarrage. Sur le poste, sans conteneur applicatif :

```bash
php artisan migrate
```

Après la mise à jour vers le LOT-04, chaque foyer reçoit la nomenclature de catégories, et les comptes
d'épargne sortent des liquidités disponibles (réglable dans « Gestion des comptes »). Les opérations déjà présentes
ne sont pas classées d'office : dans « Opérations », le bouton « Classer automatiquement » le fait pour
toutes celles que personne n'a classées à la main.

Après la mise à jour vers le LOT-05, les charges fixes déjà marquées à la main restent marquées. À la première
ouverture de l'accueil, de « Charges et abonnements » ou de « Alertes », l'application lit le registre de
chaque compte et **propose** les dépenses récurrentes qu'elle y trouve : rien ne compte comme charge fixe ou
comme abonnement tant qu'une personne ne l'a pas confirmé. Les alertes ne portent que sur les 90 derniers
jours, et se lisent dans l'application seulement.

Après la mise à jour vers le LOT-06, aucune opération ne peut plus être datée après aujourd'hui, à la saisie
comme à l'import. Celles qui le sont déjà sont conservées : le registre les signale et les liste par un
filtre, et elles ne comptent dans aucun solde ni total avant leur jour. Les remboursements de santé et les
crédits ne changent aucun total existant : un remboursement associé à une dépense est seulement classé en Santé, et
une mensualité reste la dépense qu'elle était.

Après la mise à jour vers le LOT-07, la migration dénoue ce que d'anciens changements de foyer avaient laissé
hors de portée (virements scindés, remboursements de santé dissociés), sans supprimer ni modifier aucune
opération. Le patrimoine se lit dans « Patrimoine » : un actif saisi sans valorisation a une valeur inconnue,
jamais nulle, et le total est alors dit incomplet — ou « inconnu », sans montant, quand rien de ce qu'il additionne
n'est connu. Les dépenses des comptes joints restent « non réparties »
tant qu'un membre n'a pas défini la clé du foyer dans « Foyer » : aucune clé n'est appliquée d'office. Aucun
total existant ne change, à une exception près : une personne qui avait changé de foyer avant le LOT-07
retrouve le classement de ses lignes privées, et ses totaux par catégorie changent donc une fois. Un foyer
quitté par son dernier membre n'accueille plus que cette personne : pour quelqu'un d'autre, créez un autre
foyer.

Après la mise à jour vers le LOT-08 (version `1.0.0-rc.1`), une installation placée derrière un reverse proxy
doit déclarer ce proxy par `TRUSTED_PROXIES` : plus aucun proxy n'est cru par défaut, et sans ce réglage la
connexion en HTTPS ne fonctionne plus. Les autres points sont dans les
[notes de version](docs/NOTES-DE-VERSION.md).

Sauvegardez la base avant une mise à jour (`docker/backup.sh`, manuel administrateur §9 et §11). Les commandes qui
effacent la base (`docker compose down -v`, `php artisan migrate:fresh`) sont réservées aux essais sur des
données jetables. Seule une base créée avant le LOT-02 reste incompatible (les identifiants des comptes et des
opérations avaient changé de forme) et doit être recréée.

Pour développer ou explorer avec des données synthétiques, lancez plutôt l'application sur le poste
(`APP_ENV=local`), la base restant fournie par Docker Compose :

```bash
docker compose up -d db
```

```bash
php artisan migrate && php artisan db:seed --class=DemoSeeder && php artisan serve
```

## Tester

```bash
docker compose up -d db
```

```bash
make ci
```

`make ci` enchaîne les contrôles statiques (`make check`), les autotests du harnais (`make test-harness`) et les
tests de l'application sur la base PostgreSQL dédiée (`make test`). L'analyse statique PHPStan/Larastan et la
construction de l'image Docker sont exécutées par la CI GitHub.

## Documentation

| Document | Contenu |
|---|---|
| [docs/MANUEL-UTILISATEUR.md](docs/MANUEL-UTILISATEUR.md) | Manuel utilisateur |
| [docs/MANUEL-ADMINISTRATEUR.md](docs/MANUEL-ADMINISTRATEUR.md) | Installation, sauvegarde, restauration, mise à jour, diagnostic |
| [docs/NOTES-DE-VERSION.md](docs/NOTES-DE-VERSION.md) | Version courante : prérequis, mise à jour, limites connues |
| [CHANGELOG.md](CHANGELOG.md) | Journal des modifications |
| [docs/EXPORTS.md](docs/EXPORTS.md) | Formats des exports CSV et JSON |
| [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md) | Exigences |
| [docs/DECISIONS.md](docs/DECISIONS.md) | Décisions validées et décisions d'architecture |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Stratégie, pile technique, modèle |
| [docs/DESIGN.md](docs/DESIGN.md) | Refonte de l'interface : structure, design system, maquettes, critères de réception |
| [docs/FINANCE.md](docs/FINANCE.md) | Invariants et règles financières |
| [docs/UPSTREAM.md](docs/UPSTREAM.md) | Projets de référence et réutilisation |
| [docs/SECURITY.md](docs/SECURITY.md) | Menaces, protections et limites |
| [docs/ROADMAP.md](docs/ROADMAP.md) | Lots et avancement |

Le développement est assisté par Claude Code : instructions dans [CLAUDE.md](CLAUDE.md), agents et skills dans
`.claude/`, protections et autotests dans `harness/`. Les contrôles (`make ci`) fonctionnent sans Claude Code.

## Licence

Copyright © 2026 mengpo1. Logiciel libre distribué selon les termes de la licence publique générale GNU Affero,
version 3 ou toute version ultérieure ([AGPL-3.0-or-later](LICENSE)), sans aucune garantie.
Composants tiers : [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
