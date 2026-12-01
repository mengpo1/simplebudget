# SimpleBudget

Application libre et auto-hébergée pour observer, comprendre et analyser ses finances personnelles réelles :
revenus, dépenses ligne par ligne, charges fixes, abonnements, santé, crédits, patrimoine, foyer.
Laravel et PostgreSQL ; utilisable avec de simples imports de fichiers bancaires.

**État : socle applicatif (LOT-01).** On peut se connecter, administrer les utilisateurs et les foyers, activer
la double authentification et consulter les comptes auxquels on a accès avec leur solde. La saisie des comptes et
des transactions arrive au lot suivant — voir [docs/ROADMAP.md](docs/ROADMAP.md).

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

Le conteneur tourne toujours en mode production et n'écoute que sur la machine (`APP_BIND` dans `.env`) :
placez un reverse proxy HTTPS devant lui avant de l'ouvrir au réseau.

Une fois connecté : « Comptes » pour créer vos comptes (privés ou joints, avec leur solde initial), les
archiver ou les rapprocher d'un solde constaté à la banque ; « Transactions » pour saisir dépenses, revenus et
virements, les rechercher, les filtrer et les corriger. Une opération supprimée peut être restaurée, et chaque
ligne garde son historique.

« Imports » pour alimenter le registre depuis les relevés de votre banque, en quatre étapes : le compte et
les fichiers (CSV ou OFX, 5 Mo au plus chacun) ; pour un CSV, la façon de le lire (séparateur, encodage,
format des dates et des montants, colonnes), proposée à partir du fichier et enregistrable comme profil ; la
prévisualisation, où chaque ligne est dite nouvelle, déjà présente ou à trancher, et se décide une à une ; la
confirmation, puis le rapport. Rien n'est écrit dans le registre avant la confirmation ; importer deux fois le
même relevé ne double rien ; un import confirmé peut être annulé depuis son rapport. « Virements » pour
confirmer ou écarter les virements supposés après un import, et pour relier deux opérations déjà présentes.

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

Sauvegardez la base avant une mise à jour (la sauvegarde intégrée viendra au LOT-08). Les commandes qui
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
| [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md) | Exigences |
| [docs/DECISIONS.md](docs/DECISIONS.md) | Décisions validées et décisions d'architecture |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Stratégie, pile technique, modèle |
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
