# Architecture

État : **validée par le porteur le 2026-11-30** (AD-001 à AD-006 dans `DECISIONS.md`).
Les constats upstream cités sont détaillés dans `UPSTREAM.md`.

## 1. Stratégie de réutilisation (AD-001)

| Stratégie | Ce qu'elle apporte | Ce qu'elle coûte | Avis |
|---|---|---|---|
| A. Fork de Firefly III | Application complète immédiatement ; comptabilité, rapports, API, 2FA | Retirer la multidevise (≈ 160 fichiers) et les ventilations (≈ 150) sans tests financiers pour se protéger ; greffer la confidentialité par compte dans chaque requête écrite à la main (une seule omission = fuite de données privées) ; ajouter tout ce qui manque (sous-catégories, amortissement, valorisations, santé, détections, alertes, imports) ; base PHP ≥ 8.5 de ≈ 98 000 lignes à maintenir seul, les fusions upstream devenant impossibles | Écartée |
| B. Nouvelle interface sur le moteur Firefly III (API) | Moteur éprouvé conservé tel quel | Comptes privés impossibles à garantir dans un même utilisateur Firefly ; base annexe nécessaire pour sous-catégories, crédits, valorisations (deux sources de vérité) ; deux applications à exploiter ; chaque écriture passe par HTTP | Écartée |
| C. Nouvelle application Laravel, reprise sélective | Modèle conçu pour les 36 décisions ; confidentialité et tests dès le premier jour ; périmètre réduit au nécessaire | Écrans et rapports à écrire ; la reprise de code Firefly III est modeste (utilitaires, références de modélisation) ; l'apport de code le plus important vient d'Actual (rapprochement, parseurs, connecteur), transposé en PHP | **Recommandée** |

Raison principale : l'écart entre Firefly III et les exigences porte sur ses fondations (ventilations,
multidevise, absence d'accès par compte), pas sur des fonctions à ajouter en surface. Ce choix n'est pas une
réécriture de principe : tout composant upstream utile est repris (tableau `UPSTREAM.md` §3).

Ce à quoi la stratégie C renonce : l'interface, les rapports, l'API REST et le moteur de règles de Firefly III
(ce dernier étant de toute façon exclu par DF-010), ainsi que tout suivi automatique des évolutions upstream.

## 2. Pile technique (AD-004)

Compatibilité vérifiée le 2026-11-30 par une installation jetable : squelette Laravel, migrations et tests
PHPUnit sur PostgreSQL (colonne `bigint` relue comme entier PHP, composant Livewire, calcul décimal exact).

| Élément | Choix | Justification |
|---|---|---|
| Langage, cadre | PHP ≥ 8.3 (8.3.6 vérifié), Laravel 13 (13.44.1 vérifié) | DT-036 ; Laravel 13 exige PHP ^8.3 |
| Base | PostgreSQL 16+ (16.15 vérifié) | DT-035 |
| Interface | Blade + Livewire 4 (4.4.10) ; une feuille de style écrite à la main, aucune chaîne de construction (ni Node, ni Vite) tant que les graphiques ne l'exigent pas | Pas de frontend séparé ni d'API REST à maintenir ; Firefly III n'offre pas de composants réutilisables tels quels |
| Graphiques | Dessinés par le serveur dans les vues Blade : barres en HTML et CSS, colonnes mensuelles en SVG ; aucune bibliothèque, aucun JavaScript propre | AD-019. Apache ECharts, proposé à l'origine « ou équivalent », n'est pas nécessaire pour quatre graphiques en barres ; à réexaminer si un besoin le justifie |
| Authentification | Laravel Fortify 1.44 (identifiant, mot de passe, TOTP, codes de secours) ; ni inscription ni réinitialisation en libre-service | Natif, retenu au LOT-01 plutôt que le code 2FA de Firefly III. Sans courriel, un mot de passe oublié est réinitialisé par un administrateur |
| Calcul exact | Entiers en centimes ; `brick/math` 1.0 (déjà dépendance de Laravel, sans extension PHP) pour les taux | AD-002 ; bcmath non requis. L'API 1.0 nomme les arrondis `RoundingMode::HalfUp` (et non plus `HALF_UP`) |
| Fichiers CSV | `league/csv` 9.30 | Bibliothèque utilisée par Firefly III et Data Importer |
| Files d'attente, cache, sessions | Pilote base de données | Redis non requis |
| Tests | PHPUnit 12 sur PostgreSQL ; Playwright pour les parcours critiques | REQ-33 |
| Qualité | Pint 1.32 (`make lint`) ; Larastan 3.15 / PHPStan 2.3 en CI | PHPStan n'est distribué que par une archive GitHub que le proxy de l'environnement cloud refuse : l'y inscrire dans `composer.json` y ferait échouer toute installation. Le job `static-analysis` de la CI l'installe donc lui-même, en version épinglée ; `make lint` l'exécute là où il est installé |

## 3. Modèle financier (AD-002, AD-003) — règles dans FINANCE.md §2

- Une transaction = une ligne d'un compte bancaire, avec un montant signé en centimes, une catégorie au plus,
  ses dates, son libellé bancaire original conservé et ses corrections utilisateur séparées.
- Un virement interne = deux lignes (une par compte) liées entre elles. Une fois confirmé, elles ne sont ni un
  revenu ni une dépense : internes au périmètre qui les contient toutes les deux, entrée ou sortie de fonds
  pour un périmètre qui n'en contient qu'une (AD-008). C'est le reflet exact des relevés, ce qui rend les
  imports et le rapprochement des soldes directs.
- La partie double de Firefly III a été étudiée : elle impose un compte de contrepartie pour chaque opération
  (tiers et catégories de flux modélisés comme des comptes) et sert surtout la multidevise et les ventilations,
  toutes deux exclues. Elle n'est donc pas la solution la plus simple ici ; aucun second moteur comptable n'est
  créé : le registre des lignes bancaires est l'unique source des soldes et des indicateurs.
- Crédits : un échéancier (capital, intérêts, assurance par échéance) rattaché au crédit ; la mensualité payée
  reste une seule transaction, rapprochée de son échéance. Patrimoine : actifs et dettes avec valorisations datées.
- Patrimoine (AD-024, AD-025) : un état recalculé à chaque lecture — soldes des comptes, dernière valorisation
  connue des actifs saisis à la main, capital restant dû retenu des crédits. Aucun instantané, aucune écriture
  comptable, aucune opération créée par une valorisation ; trois périmètres lus par le filtre d'accès.
- Foyer (AD-024, AD-025) : une répartition est une lecture — clés datées et corrections individuelles sont
  les seules données conservées, les parts sont recalculées. Un changement de foyer passe par un seul point,
  qui dénoue ce qui deviendrait inaccessible et clôt la clé en vigueur.
- Récurrences (AD-021) : une dépense récurrente appartient à un compte et désigne des lignes du registre par leur
  libellé — elle ne les stocke pas et n'en crée jamais ; une alerte appartient à un compte et porte l'empreinte
  unique du fait qu'elle signale. Ni échéancier, ni transaction future, ni registre parallèle.
- Temps (AD-022) : le registre ne tient que ce qui s'est passé. Une ligne datée après aujourd'hui n'est jamais
  écrite ; une ligne qui l'est déjà ne compte nulle part avant son jour, par une seule condition de lecture.
- Santé (AD-022) : un remboursement est rapproché d'une dépense par une relation entre deux lignes existantes,
  avec un montant imputé — aucun mouvement, aucune ventilation. Crédits : un crédit appartient à son compte
  de prélèvement et porte un échéancier ; une mensualité payée reste une seule ligne du registre, liée à son
  échéance ; les échéances à venir ne sont pas des transactions.
- Accès : chaque compte porte son propriétaire et sa visibilité (privé ou joint au foyer). Le filtrage est
  appliqué en un point unique (scope Eloquent global + policies) et vérifié par des tests négatifs systématiques.

## 4. Imports

Moteur commun unique (AD-015 ; règles R-14 à R-16 de FINANCE.md). Une source — aujourd'hui un fichier CSV
(`CsvReader`, lu selon un `CsvProfile` déclaré par l'utilisateur) ou OFX (`OfxReader`), demain une API
bancaire — ne fait qu'une chose : produire un `Statement`, des lignes lues exactement ou déclarées invalides,
et le solde du relevé s'il en donne un. Tout le reste est commun et tient dans le modèle `Import` : brouillon
privé, comparaison avec le registre (`Matcher` : certain, probable, ambigu, nouveau, supprimé précédemment),
décisions ligne par ligne, confirmation atomique sous verrou du compte, traçabilité (import, lignes, données
d'origine conservées), annulation contrôlée, proposition de virements supposés. Il n'y a pas de cadre de
connecteurs : une synchronisation bancaire fournira le même `Statement`. Les migrations sont incrémentales et
conservent les données (AD-014). La catégorisation viendra au LOT-04.
Les imports de fichiers sont sur le chemin critique ; la synchronisation bancaire ne l'est pas.

## 5. Déploiement

Deux fichiers Compose, une même image applicative (Apache et PHP 8.3, `Dockerfile`) et PostgreSQL 16.
`compose.yaml` sert au développement et à la CI : valeurs par défaut, base joignable depuis la machine
seulement (`127.0.0.1`) pour les tests. `compose.production.yaml` (AD-026) est autonome : `APP_KEY`,
`APP_URL` et `DB_PASSWORD` obligatoires, aucun port de la base publié, aucun montage de l'hôte, cookies
`Secure`, rotation des journaux, construction possible depuis l'adresse Git du dépôt (Portainer). Les données
sont dans un volume ; rien d'autre ne persiste dans les conteneurs. Au démarrage, le conteneur applique les
migrations puis met la configuration en cache ; il refuse de démarrer sans clé d'application. Journaux sur
la sortie standard. Le reverse proxy HTTPS est fourni par l'hébergeur et déclaré par `TRUSTED_PROXIES` ;
l'application pose elle-même ses en-têtes de sécurité, sauf `Strict-Transport-Security`. Aucun worker ni
planificateur : les sauvegardes sont lancées par le système hôte (`docker/backup.sh` : `pg_dump` chiffré par
OpenPGP pour une clé publique), la restauration se fait en ligne de commande (`docker/restore.sh` : base
d'attente, puis renommage confirmé, base remplacée conservée). Procédures et commandes :
`docs/MANUEL-ADMINISTRATEUR.md`.

## 6. Index des modules

| Module | Rôle | Code | Tests |
|---|---|---|---|
| Registre | Comptes, transactions signées, virements, soldes ; identifiants UUID (AD-009), suppression réversible et historique des lignes (AD-011) | `app/Models/{Account,Transaction,TransactionVersion,Transfer}.php`, `app/Models/Concerns/IdentifiedByUuid.php`, `app/Enums/Transaction*.php`, migration `create_finance_tables` | `tests/Feature/Finance` |
| Écrans de gestion | Comptes (création, modification, archivage, rapprochement) et registre des transactions (saisie, recherche, tri, filtres, pagination, correction), en Livewire | `app/Livewire/{Accounts,Transactions}.php`, `resources/views/livewire` | `tests/Feature/Accounts`, `tests/Feature/Transactions` |
| Imports | Lecture des relevés CSV et OFX, comparaison avec le registre, brouillons, confirmation, historique, annulation, profils (AD-015) | `app/Imports/`, `app/Models/{Import,ImportRow,ImportProfile}.php`, `app/Enums/{RowMatch,RowOutcome}.php`, migration `create_import_tables` | `tests/Unit/Imports`, `tests/Feature/Imports`, `tests/Feature/MigrationsPreserveDataTest.php`, fichiers synthétiques de `tests/Fixtures/statements` |
| Écrans d'import et de virements | Les quatre étapes d'un import, son rapport et son annulation ; virements supposés, rattachement de deux lignes, virement à une ligne complété ou défait | `app/Livewire/{Imports,ImportPage,Transfers}.php`, `resources/views/livewire` | `tests/Feature/Imports/ImportPagesTest.php`, `tests/Feature/Transactions/TransfersPageTest.php` |
| Montants et flux | Conversion texte ↔ centimes ; revenus, dépenses, entrées et sorties de fonds d'un périmètre sur une période | `app/Finance/{Money,Flows}.php` | `tests/Unit/Finance`, `tests/Feature/Finance`, `tests/Feature/Privacy/TransferPrivacyTest.php` |
| Catégories | Catégories à deux niveaux, communes à un foyer ou privées ; nomenclature initiale ; clé de libellé, dictionnaire local et catégorisation automatique ; choix manuel et marque « charge fixe » d'une ligne (AD-018, AD-019) | `app/Categories/`, `app/Models/Category.php`, `app/Enums/Category{Kind,Source}.php`, `app/Models/Transaction.php`, migration `create_category_tables` | `tests/Unit/Categories`, `tests/Feature/Categories`, `tests/Feature/Imports/ImportCategoriesTest.php` |
| Analyses | Périodes ; totaux et indicateurs, sommes par catégorie et par mois, liquidités disponibles, périodes incomplètes, comparaisons et variations — par requêtes sur le registre, sans stockage à part | `app/Finance/{Period,Analysis}.php` | `tests/Unit/Finance/{PeriodTest,VariationTest}.php`, `tests/Feature/Finance/AnalysisTest.php` |
| Écrans de synthèse | Tableau de bord de l'accueil, analyses (comparaisons, répartition, évolution mensuelle), catégories ; choix des comptes commun aux deux synthèses | `app/Livewire/{Dashboard,Analyses,Categories}.php`, `app/Livewire/Concerns/ChoosesAccounts.php`, `resources/views/livewire/{dashboard,analyses,categories}.blade.php`, `resources/views/livewire/partials/{perimeter,ranked-bars,columns}.blade.php` | `tests/Feature/Finance/SynthesisPagesTest.php`, `tests/Feature/Categories/CategoryPagesTest.php` |
| Récurrences et alertes | Détection locale des dépenses récurrentes, des hausses de tarif et des dépenses inhabituelles ; charges fixes et abonnements décidés par une personne ; alertes dans l'application ; recalcul par compte quand son registre a changé (AD-020, AD-021) | `app/Recurring/{Patterns,Detector,Overview,Payment}.php`, `app/Models/{Recurrence,Alert}.php`, `app/Enums/{Frequency,RecurrenceState,AlertType,AlertState}.php`, migration `create_recurrence_tables` | `tests/Unit/Recurring`, `tests/Feature/Recurring`, `tests/Feature/MigrationsPreserveDataTest.php` |
| Écrans des charges et des alertes | Charges fixes et abonnements (propositions, confirmation, refus, correction, suivi manuel, arrêt, paiements, variations de prix), alertes (explication, réponse), marque « exceptionnelle » du registre, comparaison à date égale des analyses | `app/Livewire/{Recurrences,Alerts}.php`, `resources/views/livewire/{recurrences,alerts}.blade.php`, `resources/views/livewire/partials/recurrence-form.blade.php` | `tests/Feature/Recurring/RecurringPagesTest.php`, `tests/Feature/Finance/SynthesisPagesTest.php` |
| Santé | Rapprochement des remboursements de santé avec les dépenses, reste à charge dans le périmètre du lecteur, suivi (attendu, terminé, organisme), propositions (AD-022, AD-023) | `app/Models/{Reimbursement,HealthFollowup}.php`, `app/Health/Coverage.php`, `app/Enums/HealthPayer.php`, `app/Livewire/Health.php`, `resources/views/livewire/health.blade.php`, migration `create_health_tables` | `tests/Feature/Health` |
| Crédits | Prêts à taux fixe, tableau d'amortissement calculé en entiers, importé (CSV) ou corrigé, paiement des échéances par des lignes du registre, chiffres rapprochés et estimés, capital restant dû théorique, d'après les paiements, constaté et actualisé (AD-022 à AD-024) | `app/Loans/{Amortisation,Overview,ScheduleImport}.php`, `app/Models/{Loan,LoanInstalment,LoanObservation}.php`, `app/Livewire/Loans.php`, `resources/views/livewire/loans.blade.php`, `resources/views/livewire/partials/loan-*.blade.php`, migration `create_loan_tables` | `tests/Unit/Loans`, `tests/Feature/Loans` |
| Patrimoine et épargne | Actifs hors comptes bancaires valorisés à la main, patrimoine brut, dettes et patrimoine net par périmètre (privé, commun, accessible), évolution, historique mensuel et annuel, mouvements de l'épargne — recalculés à chaque lecture (AD-024, AD-025) | `app/Wealth/{NetWorth,Savings}.php`, `app/Models/{Asset,AssetValuation}.php`, `app/Enums/AssetType.php`, `app/Livewire/Wealth.php`, `resources/views/livewire/wealth.blade.php`, migration `create_asset_tables` | `tests/Unit/Wealth`, `tests/Feature/Wealth` |
| Foyer | Changement de foyer en un point (dénouement des relations inaccessibles, catégories, clôture de la clé), transmission d'un compte joint, clés de répartition datées, corrections individuelles, parts au plus fort reste, lecture individuelle complémentaire (AD-024, AD-025) | `app/Households/{Transition,Split,Sharing}.php`, `app/Models/{SplitKey,SplitKeyShare,TransactionSplit,TransactionSplitShare}.php`, `app/Enums/SplitKeyReason.php`, `app/Livewire/HouseholdPage.php`, `app/Livewire/Concerns/EntersShares.php`, migrations `settle_household_changes`, `create_split_tables` | `tests/Unit/Households`, `tests/Feature/Households` |
| Exports | Registre en CSV et en JSON (lignes cochées ou filtrées), données financières d'une personne en JSON versionné ; téléchargement direct en flux, lecture cohérente, mêmes filtres d'accès que les écrans, cellules de texte du CSV neutralisées (AD-026) | `app/Exports/`, `app/Http/Controllers/ExportController.php`, `app/Finance/RegisterFilter.php`, `resources/views/exports.blade.php`, `docs/EXPORTS.md` | `tests/Feature/Exports` |
| Sauvegarde et restauration | Archive `pg_dump` chiffrée, somme, journal, rotation ; vérification, chargement dans une base d'attente, bascule par renommage, retour arrière ; hors de l'application (AD-026) | `docker/backup.sh`, `docker/restore.sh` | `docker/backup-restore-test.sh` (deux installations jetables, hors `make ci`) |
| Réponses HTTP | En-têtes de sécurité et politique de sécurité de contenu sur toute réponse ; proxies de confiance déclarés ; état d'écran falsifié refusé | `app/Http/Middleware/SetSecurityHeaders.php`, `config/{trustedproxy,livewire}.php`, `bootstrap/app.php` | `tests/Feature/SecurityHeadersTest.php`, `tests/Feature/Auth` |
| Accès | Filtrage unique par titulaire et foyer, autorisations | `app/Models/Scopes/VisibleToCurrentUser.php`, `app/Policies/AccountPolicy.php` | `tests/Feature/Privacy` |
| Authentification | Connexion, double authentification, mot de passe (Fortify), compte désactivé ou mot de passe provisoire | `app/Providers/FortifyServiceProvider.php`, `app/Http/Middleware/EnsureAccountIsUsable.php`, `config/fortify.php` | `tests/Feature/Auth` |
| Administration | Utilisateurs et foyers (Livewire), premier administrateur | `app/Livewire/Admin/Users.php`, `app/Console/Commands/CreateAdmin.php` | `tests/Feature/Admin`, `tests/Feature/Console` |
| Journal d'administration | Actions sensibles en ajout seul (AD-007), lues par la seule personne concernée, qui en est alertée à l'accueil | `app/Models/AdminAction.php`, `app/Enums/AdminActionType.php`, migration `create_admin_actions_table`, `resources/views/components/admin-actions.blade.php` | `tests/Feature/Admin/AdminJournalTest.php` |
| Interface | Cadre commun à toutes les pages (`DESIGN.md` : menu latéral ou barre du bas, en-tête, lien d'évitement ; trois lectures propres au lecteur — alertes à traiter, opérations à catégoriser, noms de ses comptes), composants Blade de base (`x-button`, `x-card`, `x-field`, `x-table`, `x-badge`, `x-message`, `x-result`, `x-icon`), pages d'erreur en français, accueil (alerte d'administration, comptes visibles et soldes), sécurité du compte et journal ; une feuille de style à jetons, aucun JavaScript ajouté ni à construire | `resources/views` (dont `components/`, `errors/`), `public/css/app.css` | `tests/Feature/Interface/{Layout,Components,ErrorPages}Test.php`, `tests/Feature/Privacy/{HomePage,NavigationPrivacy}Test.php` |
| Données de démonstration | Jeu synthétique pour le développement local | `database/seeders/DemoSeeder.php` | — |
