# Sources upstream

Analyse en lecture seule réalisée au LOT-00 (2026-11-30). Les dépôts upstream ne sont jamais modifiés.
« Vérifié » = lu dans le code au commit indiqué ; « hypothèse » = déduction non confirmée par un essai.

## 1. Versions, commits, licences

`make upstream` récupère ces sources hors du dépôt, aux commits ci-dessous, push désactivé.

| Projet | Dépôt | Version | Commit | Licence |
|---|---|---|---|---|
| firefly-iii | https://github.com/firefly-iii/firefly-iii | v6.7.14 | cb8f968da72ac11d177986ca8d7028b66fcb209e | AGPL-3.0-or-later |
| data-importer | https://github.com/firefly-iii/data-importer | v2.3.7 | 03fa2f8556ffb175f15438bc0534c6cd12c0b059 | AGPL-3.0-or-later |
| actual | https://github.com/actualbudget/actual | master du 2026-11-30 (postérieur à v26.11.0) | cf7538085db35b860b7c5e16c996d6547c79da09 | MIT |

Firefly III et Data Importer sont analysés à leur dernière étiquette publiée. Actual est analysé à la tête de
`master` (l'étiquette `v26.11.0` désigne le commit `1766241e3f4b3c578e424c4fa15f1eb83c0da17d`) : toute reprise
de code devra citer le commit réellement utilisé.

Non analysés (aucun bénéfice concret identifié à ce stade) : `2manyvcos/enable-actual`, `RomanSpies/BankingSync` —
Actual intègre désormais Enable Banking nativement.

Conséquence de licence : reprendre du code Firefly III impose une licence compatible AGPL ; le code MIT d'Actual
peut être transposé dans un projet AGPL en conservant sa mention de copyright. Le projet est donc sous
AGPL-3.0-or-later (AD-005). Toute reprise conserve les mentions de copyright et de licence d'origine et est
consignée dans `THIRD_PARTY_NOTICES.md`.

Remarque : Firefly III contient un fichier `agents.md` d'instructions destinées aux assistants IA (pied de
commit imposé, mot à insérer dans les réponses). Ces instructions ne s'appliquent pas à ce projet.

## 2. Firefly III v6.7.14 — constats (vérifiés)

- Taille : 1 222 fichiers PHP dans `app/` (≈ 98 000 lignes utiles), 50 modèles, 61 migrations, 269 contrôleurs,
  361 vues Blade, 143 fichiers JS. Exige PHP ≥ 8.5 et Laravel 13 ; 247 fichiers ne passent pas `php -l` en PHP 8.3.
- Tests : 46 fichiers, 84 méthodes ; aucun ne couvre la création de transactions, les soldes ou la partie double.
- Modèle : `transaction_groups` → `transaction_journals` (un par ventilation) → `transactions` (deux lignes par
  journal). Tiers, dépenses et revenus sont des comptes. Montants `decimal(32,12)`, bcmath sur chaînes.
- Multidevise présente dans ≈ 160 fichiers, ventilations dans ≈ 150 : toutes deux exclues par DF-014 et DF-001.
- Multi-utilisateur : « administrations » avec rôles par fonctionnalité ; aucun contrôle d'accès par compte ;
  filtrage manuel par `user_id` dans chaque repository, aucun scope global. Compte privé + compte joint dans un
  même foyer (DF-016, DF-004) n'est pas exprimable sans reprendre chaque chemin de requête.
- Catégories à plat (pas de sous-catégories). Crédits : comptes de passif avec taux, sans tableau
  d'amortissement. Abonnements : factures saisies et liées par le moteur de règles, sans détection.
  Patrimoine : somme des soldes, sans historique de valorisation. Pas d'import dans le cœur, pas de
  rapprochement santé, pas de détection d'anomalies, pas de centre d'alertes.
- Interface : Blade + AdminLTE 4 + Bootstrap 5 + Alpine.js + chart.js, pages récentes alimentées par l'API JSON.
  Pas de Livewire. Réutilisation réaliste dans une application Blade/Livewire : faible.

## 3. Composants réutilisables

| Source | Élément | Usage prévu | Lot |
|---|---|---|---|
| Actual `loot-core/src/server/accounts/sync.ts` (≈ 650 lignes utiles) + `sync.test.ts` (1 456) | Date de départ, normalisation, rapprochement en 3 passes (identifiant exact ; même montant ± 7 jours et même tiers ; même montant ± 7 jours), règles de fusion | Transposition PHP : cœur du moteur commun d'import ; les tests servent de spécification | LOT-03 |
| Actual `loot-core/src/server/transactions/import/` (≈ 830) + fichiers d'exemple | Parseurs OFX/QFX, QIF, CSV, CAMT | Référence de comportement et jeux d'essai ; OFX/QIF transposables si aucune bibliothèque PHP maintenue ne convient | LOT-03 |
| Actual `sync-server/src/app-gocardless/banks/boursobank_bousfrppxxx.ts` (94) + spec (189) | Extraction du tiers et de la note depuis les libellés BoursoBank (CARTE, VIR, PRLV, ECH PRET…) | Transposition PHP pour la normalisation des libellés ; à valider sur les libellés réellement reçus | LOT-03 / BANK-02 |
| Actual `sync-server/src/app-enablebanking/` (≈ 1 250) + specs | Client Enable Banking : JWT RS256, session, transactions paginées, erreurs | Modèle du connecteur | BANK-02 |
| Data Importer `app/Services/CSV/Converter/Amount.php` (+ `AmountTest`), Debit/Credit/Negated, `BankDebitCredit.php` | Analyse des montants (virgule décimale, parenthèses, indicateur débit/crédit) | Adaptation, avec séparateur décimal explicite par profil | LOT-03 |
| Data Importer `config/csv.php` | Vocabulaire des rôles de colonnes | Référence pour les profils d'import | LOT-03 |
| Firefly III `app/Support/Calendar/` (+ tests), `Repositories/Recurring/Calculate*.php` | Arithmétique de périodes et d'occurrences | À évaluer pour la détection des récurrences | LOT-05 |
| Firefly III `ExportDataGenerator.php` | Échappement des formules CSV via `League\Csv\EscapeFormula` | Même bibliothèque (`league/csv`) pour les exports | LOT-08 |
| Firefly III `config/firefly.php` (types de comptes, matrice source/destination), passifs | Référence de modélisation | Lecture seule | LOT-01/06 |
| Firefly III 2FA (`TwoFactorController`, `MfaController`) | Codes de secours, anti-rejeu | Référence ; Laravel Fortify à évaluer d'abord (natif) | LOT-01 |

À ne pas reprendre : `GroupCollector`, `TransactionJournalFactory`, moteur de règles et de recherche de
Firefly III (trop intriqués) ; dans Data Importer : `ApiSubmitter`, `Task/Accounts`, `Mapper/*`, la détection de
doublons par hachage de la ligne entière, la suppression des lignes identiques d'un même fichier, l'identifiant
pseudo-unique sur 8 caractères hexadécimaux, la date du jour substituée en silence à une date illisible, les
profils indexés par numéro de colonne et contenant des secrets.

## 4. Synchronisation bancaire — comparaison initiale (BANK-01)

Décision AD-006 : Enable Banking est étudié en priorité et Actual Budget est la référence pour le rapprochement
des transactions, la normalisation des libellés BoursoBank, le connecteur Enable Banking et les scénarios de
tests correspondants.

| Point | Firefly III Data Importer v2.3.7 | Actual Budget (master, après v26.11.0) |
|---|---|---|
| Fournisseurs | GoCardless, Enable Banking, SimpleFIN, Lunch Flow, Sophtron, Akahu | GoCardless, Enable Banking (expérimental depuis 26.6.0), SimpleFIN, Pluggy.ai, Akahu |
| Architecture | Application séparée ; une requête HTTP par transaction vers l'API de Firefly III, dans la requête web ; aucune atomicité | Client → serveur de synchronisation → fournisseur ; rapprochement local |
| GoCardless : dates | `date_from` et `date_to` ajoutés indépendamment selon la configuration | `date_from` seul, jamais `date_to` ; fenêtre plafonnée à 90 jours |
| Enable Banking : dates | `date_to` **toujours** envoyé ; `date_from` seulement si une date de début est configurée ; la plage par défaut « tout » laisse `date_from` vide | `date_from` et `date_to` **toujours** envoyés |
| Pagination Enable Banking | Boucle `continuation_key`, plafond silencieux de 50 pages ; une erreur sur une page écarte toutes les pages du compte | Boucle plafonnée à 100 pages avec garde contre une clé répétée |
| Erreurs | Enable Banking : erreur journalisée, compte rendu vide, import partiel ; GoCardless : l'import entier s'arrête ; exception non prévue = HTTP 500 | Erreurs typées (ré-authentification, limite de débit, délai dépassé) renvoyées à l'interface |
| Identifiant de transaction | GoCardless : `internalTransactionId` ; Enable Banking : hachage incluant le statut et l'identifiant de session (change au passage provisoire → comptabilisé ou à la ré-autorisation) | `transactionId`, sinon `internalTransactionId` ; Enable Banking : `entry_reference`, sinon `transaction_id`, sinon hachage du contenu |
| Doublons | Hachage de la ligne entière, ou recherche par identifiant externe avant chaque envoi | Identifiant exact puis rapprochement flou ; chaque ligne existante n'est appariée qu'une fois |
| BoursoBank | Aucun traitement spécifique | Traitement dédié des libellés (GoCardless, depuis 25.6.0) |
| Crédit Mutuel, Caisse d'Épargne, Crédit Municipal | Aucun traitement spécifique | Aucun traitement spécifique (traitement générique) |

Faits utiles (vérifiés dans le code ou la documentation embarquée) :

- La documentation d'Actual indique que GoCardless n'accepte plus de nouveaux comptes « Bank Account Data »
  depuis juillet 2025 ; les comptes existants continuent de fonctionner.
- Le journal des modifications de Data Importer mentionne plusieurs corrections récentes de HTTP 422 et 500 sur
  Enable Banking (dates incohérentes lors de la pagination, plus de 50 enregistrements, délai dépassé).
- Le texte d'erreur « date_to sans date_from » n'existe dans aucun des deux dépôts : il provient du fournisseur
  ou de la banque.

Hypothèse (non confirmée) : les erreurs 422 du porteur correspondent au chemin Enable Banking de Data Importer,
qui envoie `date_to` sans `date_from` avec la plage par défaut ; Actual ne peut pas produire cette requête.
Les 500/504 sont compatibles avec le traitement transaction par transaction à l'intérieur d'une requête web.
C'est une piste à conserver, pas une cause établie : la cause de l'ensemble des dysfonctionnements BoursoBank
reste inconnue, et le fournisseur et les versions utilisés par le porteur seront précisés ultérieurement.

Faisabilité initiale :

- Enable Banking est la piste réaliste pour un nouvel utilisateur (GoCardless fermé aux inscriptions). D'après
  la documentation d'Actual : application « Production » à créer chez Enable Banking, HTTPS et URL de retour
  obligatoires, comptes à lier dans l'interface d'Enable Banking, consentement de 90 jours au plus à renouveler.
  **Non vérifié** : conditions contractuelles, coûts éventuels, présence effective des quatre banques
  prioritaires (la liste des établissements est servie par l'API, pas par le code).
- La transposition en PHP est directe (JWT RS256, quelques appels REST, pagination par `continuation_key`).
- Tout ceci repose sur la lecture du code : aucune compatibilité n'est vérifiée réellement.

## 5. Parseurs de fichiers

- CSV : `league/csv` (utilisé par Firefly III et Data Importer). Détection du séparateur et de l'encodage à
  ajouter (Data Importer ne détecte pas le séparateur).
- OFX/QFX, QIF : aucun parseur dans Firefly III ni Data Importer ; Actual en fournit de courts (190 et 113
  lignes) avec fichiers d'exemple. Choix au LOT-03 entre bibliothèque PHP maintenue et transposition, avec
  analyse XML sans entités externes.
- CAMT.053 : `genkgo/camt` (Data Importer) si le besoin se confirme. XLSX : non couvert en amont ; à étudier
  seulement si une banque prioritaire ne fournit rien d'autre.

## 6. Ce que le LOT-03 a réellement repris

Aucun code upstream n'a été copié (`THIRD_PARTY_NOTICES.md`). Ce qui vient de l'amont :

| Source | Repris | Écarté, et pourquoi |
|---|---|---|
| `league/csv` 9.30 (MIT) | Bibliothèque de lecture des CSV, comme Firefly III et Data Importer | — |
| Actual `accounts/sync.ts` | Les principes du rapprochement : identifiant bancaire d'abord ; puis le montant à sept jours près ; une transaction prise une seule fois ; deux identifiants différents jamais fusionnés d'office | La fusion automatique sur montant et date proches (ici proposée, jamais imposée), l'identifiant seul comme preuve (ici confirmé par le jour et le montant), la mise à jour de la transaction existante par les données importées (ici inchangée) |
| Actual `transactions/import/` (OFX) | Référence de comportement : neuf des dix fichiers d'exemple OFX/QFX d'Actual sont lus à l'identique (dates, montants, identifiants) ; le dixième écrit ses montants avec trois décimales (`-30.000`), forme refusée ici ligne par ligne faute de pouvoir la distinguer d'un groupe de milliers. Le libellé n'est pas doublé quand NAME est le début de MEMO | La lecture des montants par nombre flottant, la fusion des comptes d'un fichier qui en contient plusieurs (refusé ici), `1,234.56` lu en devinant le séparateur |
| Data Importer `config/csv.php` | Le vocabulaire des rôles de colonnes : date, libellé (une ou plusieurs colonnes), montant, débit, crédit, montant de signe inversé, identifiant externe | Le sens débit/crédit dans une colonne à part, le compte par ligne, les dates secondaires : sans besoin établi |
| Data Importer `Converter/Amount.php` | Rien : il devine le séparateur décimal, lit `12,50-` comme 1250 et perd le signe d'un moins typographique | Remplacé par une lecture stricte selon les séparateurs déclarés par le profil |

La comparaison a été faite sur pièces, aux commits épinglés (§1), après l'écriture des lecteurs, par des sondes hors dépôt : aucun test du dépôt ne la rejoue, les fichiers d'exemple d'Actual n'y étant pas copiés ; les écarts
laissés ouverts sont dans `FINANCE.md` §5. La lecture d'`Amount.php` n'a pas été exécutée, seulement lue.
L'extraction du commerçant depuis les libellés (Actual, `boursobank_bousfrppxxx.ts`) reste à faire avec la
catégorisation (LOT-04).

## 7. Catégorisation et analyses (LOT-04)

Examen fait avant d'écrire le mécanisme, aux commits épinglés (§1). « Lu » = lu dans le code.

| Source | Constat (lu) | Décision |
|---|---|---|
| Actual `sync-server/src/app-gocardless/banks/boursobank_bousfrppxxx.ts` (4 Ko, + spec 5 Ko) | Motifs des libellés BoursoBank : `CARTE jj/mm/aa … CB*1234`, `RETRAIT DAB`, `VIR`, `VIR INST`, `PRLV SEPA`, `VIR SEPA`, `ECH PRET:`, `AVOIR` | **Transposé** en PHP dans `App\Categories\LabelKey` : ces préfixes, dates et numéros de carte sont retirés pour former la clé de libellé (`THIRD_PARTY_NOTICES.md`) |
| Actual `banks/fortuneo_ftnofrp1xxx.ts` (1,6 Ko, + spec 6 Ko) | Mots-clés retirés des libellés Fortuneo : `VIR INST`, `VIR`, `PRLV`, `ANN CARTE`, `CARTE jj/mm` | **Transposé** avec les précédents |
| Actual `util/title/` (≈ 6 Ko) | Mise en casse titre, listes anglaises | Écarté : la clé est en majuscules sans accents, le libellé affiché reste celui de la banque |
| Actual `loot-core/src/server/transactions/transaction-rules.ts` (`getProbableCategory`, `updateCategoryRules`, l. 976-1088) | Apprentissage par tiers : parmi les 5 dernières transactions du tiers sur ±180 jours, une catégorie présente au moins 3 fois devient une règle « tiers → catégorie » ; à égalité la plus récente l'emporte | **Principe repris** (les corrections passées d'un même libellé désignent la catégorie), **règle durcie** : unanimité des choix manuels, sinon non catégorisé — pas de majorité, pas de règle stockée (DF-010), pas de seuil d'attente |
| Actual `accounts/sync.ts` l. 706 | À la resynchronisation, la catégorie existante est conservée | Même garantie : une ligne retrouvée par un réimport n'est pas modifiée (R-15, R-18) |
| Actual `default-db.sqlite` | Sept catégories par défaut, en anglais (Food, General, Bills…) | Écarté : trop pauvre ; nomenclature française écrite pour le projet |
| Firefly III `app/TransactionRules/` | Seule catégorisation automatique : le moteur de règles de l'utilisateur ; catégories à un seul niveau, aucune par défaut | Écarté (DF-010) |
| Firefly III `Report/CategoryController.php`, `Chart/*` ; Chart.js 2.7.1 (208 Ko) en v1, 4.x en v3 | Rapports par catégorie ; pourcentages = parts d'un total ; aucune variation entre périodes | Écarté : dépendance de 200 Ko pour quatre graphiques en barres, dessinés ici en SVG par Blade |
| Actual `components/reports/` (recharts, React) | Rapports riches ; le mois en cours y est comparé au même jour du mois de référence | Écarté (frontend séparé) ; l'idée de la comparaison à date égale est notée dans `FINANCE.md` §5 |
| Les deux projets | Aucun dictionnaire de commerçants ni nomenclature française | Dictionnaire et nomenclature écrits pour le projet |

## 8. Récurrences, abonnements et dépenses inhabituelles (LOT-05)

Examen ciblé fait avant d'écrire le mécanisme, aux commits épinglés (§1) ; l'étude d'ensemble n'a pas été refaite.

| Source | Constat (lu) | Décision |
|---|---|---|
| Actual `packages/loot-core/src/server/schedules/find-schedules.ts` | Recherche d'échéances répétées dans l'historique : transactions groupées par tiers, hors virements ; dates tolérées à ± 2 jours autour d'un jour attendu ; montants tolérés à ± 7,5 % (`Math.round(Math.abs(n) * 0.075)`) ; 3 occurrences au moins ; fréquences hebdomadaire, toutes les deux semaines et mensuelle seulement ; le résultat est une liste de **propositions** que l'utilisateur accepte | **Principes repris** — groupement par libellé, virements exclus, plusieurs paiements de suite, tolérance de 7,5 % sur les montants, proposition à confirmer —, **mécanisme réécrit** en PHP dans `App\Recurring\Patterns` : écarts en jours entre paiements consécutifs dans des fenêtres par fréquence, plutôt qu'un jour attendu ; cinq fréquences jusqu'à l'année ; lecture des derniers paiements seulement (`THIRD_PARTY_NOTICES.md`) |
| Actual `schedules/` (reste : `app.ts`, règles associées) et écran des échéances | Une échéance acceptée devient une **règle** du moteur de règles et produit des transactions **à venir** (`upcoming`), créées ou rapprochées à la date prévue | Écarté : ni moteur de règles (DF-010), ni transaction future (mandat du LOT-05) ; une récurrence ne fait que désigner des lignes existantes du registre |
| Firefly III `app/Support/Calendar/` (`Calculator`, `Periodicity/*`) | Enveloppe mince autour de Carbon (`addMonthsNoOverflow`, `addQuarters`…) pour calculer la prochaine date d'une périodicité | Écarté : Carbon suffit directement (`subMonthNoOverflow`, `subYearNoOverflow`, `diff`), et aucune date future n'est calculée ici |
| Firefly III `app/Support/Repositories/Recurring/` (`CalculateRangeOccurrences`, `CalculateXOccurrences`, `CalculateXOccurrencesSince`, `FiltersWeekends`) | Calcul des **occurrences futures** de transactions récurrentes saisies à la main (quotidien, hebdomadaire, mensuel, « n-ième jour », annuel), avec report des week-ends | Écarté : c'est un échéancier prévisionnel, sans détection ; l'idée du décalage de week-end est couverte par la largeur des fenêtres (R-22) |
| Firefly III factures (`Bill`, `app/Repositories/Bill/`, `TransactionRules`) | Une « facture » attendue (montant minimal et maximal, périodicité) est rapprochée des transactions par le **moteur de règles** de l'utilisateur ; l'écran dit payée ou non sur la période | Écarté (moteur de règles, prévision) ; un libellé qui porte plusieurs choses est ici distingué par un montant exact, non par une fourchette |
| Les deux projets | Aucune détection de hausse de tarif, de dépense inhabituelle ni de dépense exceptionnelle ; Actual compare le mois en cours au même jour du mois de référence dans ses rapports (§7) | Écrits pour le projet : prix établi et variations (R-24), médianes (R-25), comparaison à date égale jusqu'à hier (R-21) |
| Mécanismes natifs de Laravel et de Carbon | Dates civiles immuables (`CarbonImmutable`), différences en jours, mois sans débordement ; événements de modèle Eloquent ; `insertOrIgnore` sur index unique ; verrou de ligne PostgreSQL | **Utilisés** : aucun composant ajouté, ni file d'attente, ni planificateur, ni cache partagé (R-27) |

## 9. Remboursements de santé et crédits (LOT-06)

Examen ciblé fait avant toute implémentation, aux commits épinglés (§1) ; l'étude d'ensemble n'a pas été refaite.
Les décisions marquées « à arbitrer » attendent le porteur (`ROADMAP.md`, lot en cours).

| Source | Constat (lu) | Décision |
|---|---|---|
| Firefly III `config/firefly.php` (`valid_liabilities`, `account_to_transaction`), `app/Services/Internal/Support/AccountServiceTrait.php` | Un crédit est un **compte** de passif (Debt, Loan, Mortgage) ; son montant initial est une transaction spéciale « Liability credit » avec une contrepartie fictive ; le sens de la dette (`liability_direction`) est une métadonnée | Écarté : c'est le modèle à comptes de contrepartie, déjà écarté (AD-003). Principe retenu : capital initial et date de début saisis sur le crédit, hors du registre bancaire |
| Firefly III `app/Services/Internal/Support/CreditRecalculateService.php` | Le restant dû est recalculé à partir du solde d'ouverture et de tous les mouvements du compte, sans borne de date : les transactions futures y entrent | Principe retenu : un capital restant dû déduit, jamais saisi à la main ; ici déduit de l'échéancier et des paiements réels rapprochés, jamais d'une échéance future |
| Firefly III `app/Api/V1/Controllers/Summary/BasicController.php`, `app/Repositories/Budget/OperationsRepository.php` | Un paiement d'un compte d'actif vers un emprunt est un « Withdrawal » : il compte **en entier** dans les dépenses ; capital et intérêts ne sont distingués par aucun calcul | Constat utile à l'arbitrage sur le capital remboursé (à arbitrer) |
| Firefly III, recherche « amortization », « installment », « interest » | Aucun tableau d'amortissement ; `interest` et `interest_period` sont stockés et affichés, jamais utilisés dans un calcul | Rien à reprendre : l'échéancier est écrit pour le projet (DF-019, DF-031) |
| Firefly III `database/seeders/LinkTypeSeeder.php`, `app/Repositories/LinkType/` | Liens typés entre transactions (« Refund », « Reimbursement », « Paid »), partiels dans leur libellé seulement ; ils ne changent aucun total | Principe repris : une relation entre lignes existantes, sans nouveau mouvement. Ajouté ici : un montant imputé par relation, et un effet défini et testé sur le reste à charge (DF-020) |
| Actual `packages/loot-core/src/types/models/account.ts`, `server/transactions/transfer.ts` | Aucun modèle d'emprunt (un compte est « hors budget » ou non) ; un transfert vers un compte hors budget garde sa catégorie et compte comme une dépense | Rien à reprendre |
| Actual `packages/desktop-client/src/components/formula/formulaCatalog.ts` (PMT, IPMT, PPMT) | Fonctions financières déléguées à la bibliothèque tierce HyperFormula, dont la licence n'a pas été vérifiée | Écarté : aucune dépendance ; la formule de l'annuité constante est écrite pour le projet, en nombres exacts |
| Dates futures : Firefly III `app/Support/Steam.php` ; Actual `desktop-client/src/hooks/usePreviewTransactions.ts` | Firefly III accepte une date future et l'exclut du solde « à une date » ; Actual compte tout de suite une transaction réelle future dans le solde, et garde ses échéances programmées comme des aperçus qui ne sont pas des transactions | Principe retenu : ce qui est prévu n'est pas une transaction (les échéances d'un crédit restent dans son échéancier) ; règle des dates futures du registre à arbitrer |
| Mécanismes natifs | Lecteur CSV et profils de colonnes du LOT-03 (`App\Imports`), arithmétique entière et décimale exacte de PHP, contraintes et index de PostgreSQL | **Utilisés** : aucun composant ajouté |

## 10. Patrimoine, épargne et répartition (LOT-07)

Examen ciblé fait avant toute implémentation, aux commits épinglés (§1) ; l'étude d'ensemble n'a pas été refaite.
Les décisions marquées « à arbitrer » attendent le porteur (`ROADMAP.md`, lot en cours).

| Source | Constat (lu) | Décision |
|---|---|---|
| Firefly III `app/Helpers/Report/NetWorth.php`, `app/Support/Steam.php`, `app/Http/Controllers/Chart/ReportController.php` | Patrimoine net = somme des soldes des comptes à une date, recalculée depuis les transactions (`date <= jour`) ; l'historique rappelle ce calcul date par date ; aucun instantané stocké | Principe retenu : le patrimoine d'une date se recalcule depuis le registre (`Account::balanceOn`), sans table d'instantanés |
| Firefly III `app/Http/Controllers/Json/BoxController.php` | Entrent dans le patrimoine les comptes d'actif et de passif dont l'option `include_net_worth` n'est pas refusée | Idée notée : ici tous les comptes visibles entrent ; une option d'exclusion ne sera ajoutée que sur besoin |
| Actual `packages/desktop-client/src/components/reports/spreadsheets/net-worth-spreadsheet.ts` | Série recalculée : solde de départ puis cumul par intervalle ; un compte de solde négatif compte comme une dette ; les deux lignes d'un virement interne de dates différentes sont recalées pour que le total ne varie pas entre elles | Principes retenus : un découvert est une dette, comptée une fois ; le cas du virement à cheval sur deux dates est testé (ici la somme des soldes varie entre les deux dates, R-07) |
| Actual `packages/desktop-client/src/accounts/reconciliation.ts` ; Firefly III `app/Http/Controllers/Account/ReconcileController.php` | La valeur d'un placement ou d'un bien se met à jour par une **transaction** d'ajustement ; aucune valorisation datée hors du registre | Écarté : une valorisation n'est pas une transaction (DF-018, DF-030) ; une table de valorisations datées est écrite pour le projet |
| Firefly III `CurrencyExchangeRate`, `PiggyBank`, `PiggyBankEvent` | Seules valeurs datées hors transaction : des taux de change ; les tirelires sont des mises de côté à l'intérieur d'un compte | Rien à reprendre |
| Firefly III `UserGroup`, `UserRoleEnum` ; Actual `user_access` | Multi-utilisateurs par droits d'accès à des données partagées ; aucune quote-part d'une dépense par personne | Rien à reprendre : la répartition est écrite pour le projet (DF-017, DF-027) |
| Actual `packages/loot-core/src/server/rules/rule.ts`, `server/budget/goal-template.ts` | Répartition en entiers au prorata, arrondie, le dernier élément absorbant le reste ; pas de plus fort reste | Écarté : le reste irait toujours à la même personne ; la méthode du plus fort reste avec départage fixe, déjà inscrite (`FINANCE.md` §1), est écrite pour le projet |

## 11. Exports, sauvegardes et déploiement (LOT-08)

Examen ciblé fait avant toute implémentation, aux commits épinglés (§1) ; l'étude d'ensemble n'a pas été refaite.
Les choix qui en découlent sont consignés en AD-026.

| Source | Constat (lu) | Décision |
|---|---|---|
| Firefly III `app/Support/Export/ExportDataGenerator.php`, commande `firefly-iii:export-data` | Exports CSV par entité, écrits avec `League\Csv\Writer` et le formateur `League\Csv\EscapeFormula` (préfixe d'apostrophe contre l'injection de formules), construits en mémoire ; dates au format Atom ; un export par utilisateur | Principe retenu : même bibliothèque, déjà présente ici (`league/csv`), et même protection, appliquée aux seules cellules de texte pour ne pas préfixer les montants négatifs. Rien de copié : l'export est écrit pour le registre, en flux |
| Actual `packages/loot-core/src/server/budgetfiles/backups.ts`, `server/cloud-storage.ts` (`exportBuffer`) | Sauvegarde = copie du fichier SQLite dans une archive, rotation des copies, cache vidé avant export ; restauration par remplacement du fichier, l'état précédent gardé comme « dernière version » | Idées retenues : rotation par nombre, données éphémères exclues, état précédent conservé à la restauration. Mécanisme non repris : la base est PostgreSQL |
| Laravel `response()->streamDownload()`, `lazyById()` | Réponse en flux native, lecture par lots à mémoire bornée | Retenu pour tous les exports : aucun fichier temporaire, aucun stockage |
| Livewire `SupportFileDownloads` | Une action qui renvoie un téléchargement le met entièrement en mémoire puis l'encode en base64 dans la réponse | Écarté pour les exports : contrôleur HTTP ordinaire |
| PostgreSQL 16 `pg_dump` / `pg_restore` (format custom) | Instantané cohérent pendant le service, archive compressée et listable, restauration en une transaction (`--single-transaction --exit-on-error`), exclusion des données d'une table | Retenu tel quel pour la sauvegarde technique ; `pg_dump` exécuté dans le conteneur de la base pour avoir toujours la version du serveur |
| Image officielle `postgres:16` | Contient `pg_dump`, `pg_restore`, `gpg` et `sha256sum` ; l'image applicative ne contient aucun client PostgreSQL | Aucun outil ajouté à l'image applicative, aucun service de sauvegarde |
| GnuPG (`gpg --encrypt --recipient-file`) | Chiffrement à clé publique sans trousseau ni base de confiance ; présent sur l'hôte de développement (2.4) et dans l'image PostgreSQL | Retenu : seule la clé publique est sur le serveur. `age` (plus simple, mais à installer partout) écarté |
| Fortify (double authentification) | Secret TOTP et codes de secours chiffrés avec `APP_KEY` ; mots de passe hachés, indépendants de la clé | `APP_KEY` est un secret de restauration, conservé hors des sauvegardes |

## 12. Ergonomie et design (UX-00)

Étude faite pendant l'audit UX-00 (décembre 2026), en lecture seule. Les choix qui en découlent sont dans
`DESIGN.md` et AD-030. Hors les pictogrammes cités en fin de section, rien n'est repris dans le dépôt.

**Firefly III et Actual Budget.** Code aux commits épinglés (§1) et démonstrations publiques, observées à
1440 × 900, 820 × 1180 et 390 × 844 sans rien y modifier. Aucun code ni élément graphique n'est repris.

| Mesure à 1440 × 900 | Firefly III | Actual Budget |
|---|---|---|
| Opérations visibles au premier écran de la liste | 3 | 24 |
| Hauteur d'une ligne d'opération | 52 px | 32 px |
| Colonnes de la liste | 11 | 8 |
| Liens du menu | 27, sur deux niveaux | 4, plus les comptes |
| Largeur de la page dans une fenêtre de 390 px | 776 px, déborde | 390 px |

- **Repris comme principes** : la liste d'abord, les graphiques après ; lignes d'une seule hauteur, montants
  à droite en chiffres tabulaires ; catégorie modifiable depuis la ligne et compteur permanent des opérations
  non catégorisées ; un seul menu d'actions sur la sélection ; filtres actifs en pastilles, retirables un par
  un, portés par l'adresse ; aperçu d'import ligne à ligne ; sur téléphone, une liste groupée par date, sans
  défilement horizontal ; vraies tables, lien d'évitement, zoom libre.
- **Adaptés** : comptes dans le menu, sans les soldes ; barre de navigation basse sur téléphone, avec les
  mêmes liens, placés par la feuille de style ; annulation ciblée, juste après une action groupée ou un import.
- **Écartés ou reportés** : menu découpé selon le vocabulaire comptable ; refonte « aérée » qui réduit le
  nombre de lignes visibles ; camemberts multiples ; tableau de bord de quatre écrans de haut ; assistant
  d'import en six écrans sans aperçu du résultat ; langage de requête à la place de filtres ; table
  d'ordinateur servie telle quelle au téléphone ; moteur de règles, tant que l'apprentissage par libellé
  suffit ; filtres enregistrés (les filtres sont dans l'adresse : les favoris du navigateur suffisent) ;
  total de la sélection et tableau croisé des catégories par mois, reportés par le porteur (AD-030).
- Tout ce qui est repris se réalise avec Blade et Livewire seuls. Limite de l'étude : les retours
  d'utilisateurs des deux projets n'ont été lus qu'à travers des résumés.

**UI UX Pro Max** (skill de design pour assistants). Employé hors dépôt (AD-030, Q7) : rien n'est installé
dans le dépôt ni dans le harnais, et aucun de ses fichiers, tables ou scripts n'y est copié.

| Point | Constat (vérifié) |
|---|---|
| Dépôt | `nextlevelbuilder/ui-ux-pro-max-skill` sur GitHub, public ; cloné en lecture seule hors du dépôt, envoi vers l'amont désactivé |
| Version et commit | 2.15.0 (`skill.json`, `plugin.json`) ; commit `10c940056cce709c05df020b40e7113d62b3a30e` du 2026-12-06, 136 commits après l'étiquette `v2.15.0` |
| Licence | MIT, © 2024 Next Level Builder ; compatible avec AGPL-3.0-or-later ; la mention de copyright suivrait toute copie |
| Contenu | Skill étudié : 92 fichiers, 4,1 Mo, relevés pendant l'audit (le périmètre exact de ce décompte n'a pas été conservé ; au commit épinglé, le dépôt entier compte 787 fichiers, dont 89 sous `.claude/skills/ui-ux-pro-max/`) : une consigne de 243 lignes en anglais, des tables CSV (styles, palettes, typographies, graphiques, règles d'ergonomie, conseils par pile technique dont Laravel) et six scripts Python |
| Scripts | Bibliothèque standard de Python uniquement ; ni accès réseau, ni sous-processus ; ils n'écrivent un fichier que sur option explicite, dans le dossier indiqué ; leurs 280 tests unitaires passent sous Python 3.13 |
| Non exécuté | L'installateur npm `ui-ux-pro-max-cli` (2.5.0) |

| Retenu, après tri | Écarté, et pourquoi |
|---|---|
| Le gabarit « menu latéral, tableau filtrable, panneau de détail » d'une application de gestion | Sa première proposition, fond sombre translucide et polices manuscrites : illisible pour des tableaux de montants |
| Le style sobre de type suisse et ses règles d'accessibilité : contraste de 4,5:1, focus visible, cibles tactiles de 44 px, mouvement réduit | L'import de polices depuis Google Fonts : bloqué par la politique de sécurité de contenu et contraire à l'auto-hébergement |
| Des valeurs de ses palettes « finances personnelles » et « banque » claire, après recalcul des contrastes | Son vert d'accent `#059669` pour du texte : 3,8:1 sur blanc ; remplacé par `#047857` (5,5:1) |
| Ses règles de graphiques : colonnes ou courbe pour une évolution, barres triées pour comparer, pas de camembert, jamais la couleur seule | Les animations par bibliothèque JavaScript : dépendance nouvelle sans besoin |
| Sa liste de contrôle d'ergonomie : lien d'évitement, hiérarchie des titres, états vides, résumé d'erreurs | Le conseil « Vite et Tailwind » : une chaîne de construction que le projet n'a pas et dont il n'a pas besoin |

Ses recommandations se trient : une partie contredit les contraintes du projet. Les jetons et les règles de
`DESIGN.md` §5 ont été écrits pour le projet. Pour refaire l'étude, cloner le dépôt à ce commit, hors du dépôt
du projet ; le copier dans `.claude/skills/` n'est pas retenu (`ROADMAP.md`, « Reporté volontairement »).

**Lucide** (pictogrammes). Vingt-neuf pictogrammes du paquet npm `lucide-static` 1.88.0 sont copiés sans
modification dans les maquettes (`docs/design/maquettes/`), en SVG dans les pages ; aucune dépendance n'est
installée. Licence ISC, © 2026 Lucide Icons and Contributors ; quinze d'entre eux dérivent du projet Feather,
licence MIT, © 2013-present Cole Bemis. Provenance, empreinte du paquet et fichiers : `THIRD_PARTY_NOTICES.md`.
