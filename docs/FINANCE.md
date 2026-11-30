# Règles et invariants financiers

Registre unique des règles financières. Chaque invariant est associé à un test indépendant dont l'attendu est
calculé sans le code testé. Les règles en vigueur (§2) sont implémentées et testées ; les autres (§5) restent
des propositions tant que le lot qui les concerne ne les a pas formalisées.

## 1. Représentation des montants (AD-002)

- Devise unique : euro. Montants stockés et additionnés en **centimes entiers** signés ; aucun flottant.
- Calculs faisant intervenir un taux ou une proportion (intérêts, parts) : décimal exact (`brick/math`), puis
  arrondi explicite au centime, demi vers le haut en valeur absolue (arrondi commercial). Aucun calcul de ce
  type n'existe encore : la règle s'appliquera au premier (LOT-06, LOT-07).
- Centimes résiduels d'une répartition : méthode du plus fort reste, départage par ordre fixe des membres ;
  la somme des parts égale toujours le montant réparti (LOT-07).

## 2. Règles en vigueur (LOT-01)

| ID | Règle | Code | Tests |
|---|---|---|---|
| R-01 | Un montant est un entier de centimes : positif = entrée sur le compte, négatif = sortie. Une saisie est convertie sans flottant ; à plus de deux décimales ou ambiguë (« 1,234.56 »), elle est **refusée**, jamais arrondie ni devinée. | `App\Finance\Money` | `MoneyTest`, `NoFloatInApplicationCodeTest` |
| R-02 | Une transaction appartient à un seul compte ; son montant et sa date de comptabilisation sont obligatoires. Un montant nul est permis et reste distinct d'une donnée absente. | `Transaction`, migration (colonnes obligatoires) | `BalanceTest` |
| R-03 | **Solde initial** : une donnée du compte (montant **et** date, ou rien), jamais une transaction ni un revenu. C'est le solde à la fin de sa date, comme sur un relevé. Solde à une date = solde initial + transactions comptabilisées **strictement après** la date du solde initial, jusqu'à cette date incluse. Les transactions antérieures ou du même jour sont conservées comme historique sans entrer dans le solde. Sans solde initial, ou avant sa date, le solde est **inconnu** (absent), jamais zéro. Une date est un jour civil, quel que soit le fuseau. | `Account::balanceOn` | `BalanceTest`, `HomePageTest` |
| R-04 | Un solde ne dépend pas de la personne qui le consulte. | `Account::balanceOn` | `BalanceTest` |
| R-05 | **Virement interne** (AD-003) : un enregistrement reliant une ou deux transactions. Deux lignes : comptes différents, montants opposés et non nuls ; leurs dates peuvent différer. Une ligne (« partiellement rapproché ») : l'autre compte n'est pas suivi ou sa ligne n'est pas encore connue. Une transaction appartient à un virement au plus ; tant qu'elle y appartient, ni son montant ni son compte ne changent et elle ne peut pas être supprimée (garde applicative, sans contrainte en base). | `Transfer`, `Transaction` | `TransferTest` |
| R-06 | **Certitude** : un virement est *certain* (confirmé) ou seulement *supposé*. Seules les lignes d'un virement certain sont exclues des revenus et des dépenses. Un virement supposé — une hypothèse de rapprochement — n'exclut rien : ses lignes comptent jusqu'à validation par l'utilisateur. Un virement saisi dans l'application (deux lignes créées ensemble) est certain. Défaire un virement conserve les lignes, qui comptent de nouveau. | `Transfer`, `Transaction::scopeCountedInFlows`, `App\Finance\Flows` | `TransferTest` |
| R-07 | **Pas de double comptabilisation** : un virement certain ne modifie ni les revenus, ni les dépenses, ni — lorsque ses deux lignes sont postérieures aux soldes initiaux des deux comptes — la somme des soldes. Un compte joint est un seul compte : il est compté une fois, en entier, pour chaque personne qui y a accès (les parts individuelles relèvent du LOT-07). | `App\Finance\Flows` | `TransferTest`, `AccountVisibilityTest` |
| R-08 | **Atomicité** : toute écriture portant sur plusieurs lignes (créer, relier, défaire un virement) réussit en entier ou ne laisse aucune trace. | `Transfer` (transaction de base de données) | `TransferTest` |
| R-09 | **Confidentialité** : une personne voit les comptes dont elle est titulaire et les comptes joints de son foyer ; transactions, soldes, totaux et virements suivent cette visibilité. Un compte joint appartient au foyer de son titulaire. La ligne d'un virement située sur un compte invisible n'existe pas pour le lecteur, qui ne peut ni la voir ni modifier ce virement. Le rôle d'administrateur ne donne aucun accès. | `VisibleToCurrentUser`, `AccountPolicy` | `AccountVisibilityTest`, `HomePageTest`, `UserAdministrationTest` |

## 3. Invariants

| ID | Invariant | Test |
|---|---|---|
| INV-01 | Aucun flottant binaire dans les calculs monétaires métier. | `NoFloatInApplicationCodeTest`, `MoneyTest` |
| INV-02 | Représentation exacte des montants. | `MoneyTest` |
| INV-03 | Arrondis définis et appliqués de façon uniforme. | `MoneyTest` (aucun arrondi au LOT-01 : toute saisie à arrondir est refusée) ; LOT-06 pour les taux |
| INV-04 | Atomicité des opérations financières. | `TransferTest` |
| INV-05 | Cohérence des soldes (solde calculé = solde initial + somme des lignes ; écart avec le solde constaté signalé). | `BalanceTest` pour le calcul ; écart avec le solde constaté au LOT-02 |
| INV-06 | Idempotence des imports. | LOT-03 |
| INV-07 | Conservation des références sources. | LOT-03 |
| INV-08 | Absence de double comptabilisation des virements. | `TransferTest` |
| INV-09 | Absence de double comptabilisation des comptes joints. | `AccountVisibilityTest` |
| INV-10 | Cohérence entre imports de fichiers et imports bancaires. | LOT-03 / BANK-02 |
| INV-11 | Cohérence des répartitions communes (somme des parts = montant). | LOT-07 |
| INV-12 | Distinction entre capital, intérêts et liquidités. | LOT-06 |
| INV-13 | Distinction entre flux et patrimoine. | LOT-07 |
| INV-14 | Distinction entre remboursement médical et revenu ordinaire. | LOT-06 |
| INV-15 | Distinction entre opérations provisoires et définitives. | LOT-03 |
| INV-16 | Distinction entre montant nul et donnée absente. | `BalanceTest`, `HomePageTest` |
| INV-17 | Traçabilité des corrections. | LOT-02 |
| INV-18 | Confidentialité des données (aucune fuite d'un compte privé, y compris par agrégat). | `AccountVisibilityTest`, `HomePageTest`, `UserAdministrationTest` |

## 4. Indicateurs (définitions du porteur)

1. **Reste à vivre après charges fixes** = revenus encaissés − charges fixes payées.
2. **Solde des flux** = entrées − sorties financières pertinentes.
3. **Liquidités disponibles** = soldes des comptes retenus comme disponibles.

Ces trois indicateurs sont toujours affichés séparément (DF-021).

## 5. Règles à formaliser aux lots suivants (propositions)

| Sujet | Proposition | Lot |
|---|---|---|
| **Virement vu par qui n'en voit qu'une ligne** (à trancher avant le LOT-02) | Aujourd'hui un virement certain est exclu des flux pour toute personne qui en voit une ligne, et qui ne voit pas l'autre ne peut pas le modifier — ce refus révèle l'existence de la ligne cachée. Proposition : un virement n'est *interne* que pour qui en voit toutes les lignes ; pour les autres, la ligne visible est une opération ordinaire (un apport au compte joint compte alors comme une entrée pour l'autre membre), sans aucune action possible sur le virement. | LOT-02 |
| Ajustement de rapprochement | Transaction typée « ajustement », motivée et tracée, créée seulement à la demande de l'utilisateur pour aligner le solde calculé sur le solde constaté. | LOT-02 |
| Correspondances de virement issues des imports | Une correspondance trouvée automatiquement n'est qu'un virement supposé (R-06), sauf identifiant bancaire commun aux deux lignes. | LOT-03 |
| Transaction supprimée puis réimportée | La suppression conserve la référence source : un import ultérieur la reconnaît et ne la recrée pas, sauf restauration explicite. | LOT-03 |
| Opération provisoire devenant définitive | Même transaction mise à jour, jamais deux lignes. | LOT-03 / BANK-02 |
| Mouvements d'épargne | Virements internes : ni dépense ni perte patrimoniale ; ils réduisent les liquidités disponibles si le compte d'épargne n'est pas retenu comme disponible. | LOT-04 |
| Période incomplète | Signalée comme telle ; jamais comparée comme une période complète sans avertissement. | LOT-04 |
| Mensualité de crédit | Sortie de liquidités pour son montant total ; seuls intérêts et assurance sont des coûts ; le capital diminue la dette. | LOT-04 / LOT-06 |
| Remboursement de santé | Jamais un revenu ordinaire ; réduit le coût médical net ; reste daté de son encaissement. | LOT-06 |
| Échéancier de crédit | Mensualité constante ; intérêts arrondis au centime ; dernière échéance ajustée ; écarts corrigeables à la main ; échéancier calculé affiché comme estimation. | LOT-06 |
| Arrivée ou départ d'un membre du foyer | Répartitions passées figées. Le sort des comptes joints du membre reste à définir : d'ici là, l'administration refuse de changer le foyer du titulaire d'un compte joint. | LOT-07 |
