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

## 2. Règles en vigueur (LOT-01, LOT-02)

| ID | Règle | Code | Tests |
|---|---|---|---|
| R-01 | Un montant est un entier de centimes : positif = entrée sur le compte, négatif = sortie. Une saisie est convertie sans flottant ; à plus de deux décimales ou ambiguë (« 1,234.56 »), elle est **refusée**, jamais arrondie ni devinée. | `App\Finance\Money` | `MoneyTest`, `NoFloatInApplicationCodeTest` |
| R-02 | Une transaction appartient à un seul compte ; son montant et sa date de comptabilisation sont obligatoires. Un montant nul est permis et reste distinct d'une donnée absente. | `Transaction`, migration (colonnes obligatoires) | `BalanceTest` |
| R-03 | **Solde initial** : une donnée du compte (montant **et** date, ou rien), jamais une transaction ni un revenu. C'est le solde à la fin de sa date, comme sur un relevé. Solde à une date = solde initial + transactions comptabilisées **strictement après** la date du solde initial, jusqu'à cette date incluse. Les transactions antérieures ou du même jour sont conservées comme historique sans entrer dans le solde. Sans solde initial, ou avant sa date, le solde est **inconnu** (absent), jamais zéro. Une date est un jour civil, quel que soit le fuseau. | `Account::balanceOn` | `BalanceTest`, `HomePageTest` |
| R-04 | Un solde ne dépend pas de la personne qui le consulte. | `Account::balanceOn` | `BalanceTest` |
| R-05 | **Virement interne** (AD-003) : un enregistrement reliant une ou deux transactions, déclaré par une personne qui en est l'auteur. Deux lignes : comptes différents, montants opposés et non nuls ; leurs dates peuvent différer. Une ligne (« partiellement rapproché »), de montant non nul : l'autre compte n'est pas suivi ou sa ligne n'est pas encore connue. Une transaction appartient à un virement certain au plus ; tant qu'elle y appartient, ni son montant ni son compte ne changent et elle ne peut pas être supprimée, pour personne. Cette garde est applicative, sans contrainte en base : elle relit le lien en base sous verrou à chaque écriture d'une ligne par son modèle, mais ne voit pas une écriture qui contourne les événements du modèle (requête directe, méthode « silencieuse »). Seul l'auteur confirme, corrige, défait ou supprime un virement, et seulement tant qu'il a accès à toutes ses lignes ; la confirmation revérifie les lignes. Corriger un virement change son montant et son libellé sur ses deux lignes à la fois, et leur date si elle est modifiée — sinon chaque ligne garde la sienne ; le supprimer supprime ses deux lignes ensemble (AD-012). | `Transfer`, `Transaction` | `TransferTest`, `TransferPrivacyTest`, `RegisterTest` |
| R-06 | **Certitude** : un virement est *certain* (confirmé) ou seulement *supposé*. Un virement supposé — une hypothèse de rapprochement — ne change rien : ses lignes restent des opérations ordinaires, comptées en revenus ou en dépenses, et ne sont pas verrouillées ; modifier le montant ou le compte d'une ligne, la supprimer ou la relier ailleurs abandonne l'hypothèse. Un virement saisi dans l'application (deux lignes créées ensemble) est certain. Défaire un virement conserve les lignes, qui redeviennent ordinaires. | `Transfer`, `Transaction`, `App\Finance\Flows` | `TransferTest`, `TransferPrivacyTest` |
| R-07 | **Pas de double comptabilisation** : dans un périmètre qui contient ses deux lignes, un virement certain ne compte ni dans les revenus, ni dans les dépenses, ni dans les entrées et sorties de fonds, quelle que soit la période. À toute date postérieure à ses deux lignes — elles-mêmes postérieures aux soldes initiaux des deux comptes —, il laisse inchangée la somme des soldes ; entre les dates de ses deux lignes, quand elles diffèrent, cette somme varie du montant en transit sans qu'aucun flux n'apparaisse. Pour deux périmètres disjoints, revenus et dépenses s'additionnent toujours ; le flux net de leur réunion égale la somme de leurs flux nets sur toute période qui contient les deux lignes de chaque virement passant de l'un à l'autre (les entrées et les sorties de fonds, prises séparément, ne s'additionnent pas : un tel virement devient interne à la réunion). Un compte joint est un seul compte : il est compté une fois, en entier, pour chaque personne qui y a accès (les parts individuelles relèvent du LOT-07). | `App\Finance\Flows` | `TransferTest`, `TransferPrivacyTest`, `AccountVisibilityTest` |
| R-08 | **Atomicité** : toute écriture portant sur plusieurs lignes (créer, relier, défaire un virement, remplacer une hypothèse, modifier ou supprimer une ligne qui en abandonne une) réussit en entier ou ne laisse aucune trace. | `Transfer`, `Transaction` (transaction de base de données) | `TransferTest` |
| R-09 | **Confidentialité** : une personne voit les comptes dont elle est titulaire et les comptes joints de son foyer ; transactions, soldes et totaux suivent cette visibilité. Un compte joint appartient au foyer de son titulaire. Une ligne inaccessible répond comme une ligne inexistante. L'enregistrement d'un virement n'est visible que de son auteur ; pour toute autre personne, la ligne qu'elle voit se comporte de la même façon, que l'autre ligne soit sur le compte privé d'autrui, sur un compte non suivi ou inconnue : même classement (R-10), mêmes réponses, mêmes refus, mêmes dates ; l'identifiant du virement n'est ni affiché ni sérialisé, et les identifiants des comptes, des lignes et des virements sont aléatoires (AD-009). Le libellé d'une ligne est celui qui a été saisi ou fourni par la banque, jamais un texte tiré de l'autre compte. Le rôle d'administrateur ne donne aucun accès. | `VisibleToCurrentUser`, `AccountPolicy`, `Transfer`, `Transaction` | `AccountVisibilityTest`, `TransferPrivacyTest`, `HomePageTest`, `UserAdministrationTest` |
| R-10 | **Périmètre** (AD-008) : les flux se calculent sur un ensemble de comptes — tous ceux que voit le lecteur, ou une partie d'entre eux (périmètre individuel, commun…) —, jamais au-delà de ce qu'il voit. Chaque ligne du périmètre relève d'un seul cas. (a) Opération ordinaire, y compris la ligne d'un virement supposé : **revenu** ou **dépense**. (b) Ligne d'un virement certain dont l'autre ligne est dans le périmètre : **interne**, comptée nulle part. (c) Ligne d'un virement certain dont l'autre ligne est ailleurs — hors du périmètre, sur un compte non suivi, ou pas encore connue : **entrée** ou **sortie de fonds**, qui n'est ni un revenu ni une dépense et reste présentée à part. Signes : revenus et entrées de fonds sont positifs ou nuls, dépenses et sorties de fonds négatives ou nulles ; la somme de ces quatre totaux et des ajustements (R-12) égale la variation des soldes du périmètre sur la période, aux réserves de R-03 et de R-07. Le classement d'un virement dépend des comptes, pas de la période : ses lignes sont internes même si une seule tombe dans la période. Exemple : Alice vire 800 € de son compte privé vers le compte joint ; pour Alice, qui voit les deux comptes, le virement est interne et son flux net est nul ; pour Bob, qui ne voit que le compte joint, c'est une entrée de fonds de 800 €. Le registre affiche la nature de chaque ligne pour son lecteur, sur l'ensemble des comptes qu'il voit : revenu, dépense, virement interne, entrée ou sortie de fonds, ajustement (R-12), ou montant nul. | `App\Finance\Flows`, `Transaction::nature` | `TransferTest`, `TransferPrivacyTest`, `RegisterTest` |
| R-11 | **Comptes** (AD-010) : seul le titulaire crée, modifie, archive ou remet en service un compte. Le caractère privé ou joint, comme le titulaire, est fixé à la création et ne change plus. Un compte archivé garde ses lignes, son solde et sa place dans tous les totaux ; il ne reçoit plus de nouvelle ligne — saisie, virement, déplacement ou ajustement, quel que soit le chemin —, mais son historique reste corrigeable : modifier, supprimer ou restaurer une de ses lignes reste possible, et change alors son solde. | `Account`, `AccountPolicy`, `Transaction`, `App\Livewire\Accounts` | `AccountsPageTest`, `RegisterTest`, `TransferTest` |
| R-12 | **Rapprochement** : un solde constaté à la banque, saisi pour une date, se compare au solde calculé à la fin de ce jour ; l'écart est le constaté moins le calculé. La comparaison n'écrit rien ; elle n'est possible qu'après la date du solde initial (ce jour-là ou avant, c'est le solde initial qu'il faut corriger) et jamais pour un jour à venir. **Ajustement** : sur demande explicite et avec un motif, l'écart est enregistré comme une ligne de nature propre, datée du jour comparé — l'écart affiché par la dernière comparaison, et lui seul : si le formulaire ou le compte a changé depuis, rien n'est écrit et le nouvel écart est montré ; ce n'est ni un revenu ni une dépense, et les flux le rapportent à part (cinquième total, signé). Un ajustement a un auteur et un historique comme toute ligne et ne fait partie d'aucun virement. Il ne se modifie pas — ni son montant, ni son compte, ni son jour, ni son libellé, qui porte le solde constaté et le motif —, quel que soit le chemin : on le supprime et on refait le rapprochement. | `App\Livewire\Accounts`, `Transaction`, `App\Finance\Flows` | `AccountsPageTest`, `RegisterTest` |
| R-13 | **Corrections tracées** (AD-011) : supprimer une ligne la retire du registre, des soldes et des totaux sans l'effacer ; elle peut être restaurée et compte alors de nouveau. Chaque création, modification (compte, montant, date ou libellé), suppression et restauration laisse une version : l'état de la ligne après l'opération, son auteur et l'instant, écrits dans la même transaction de base de données. Une ligne ne se déplace qu'entre deux comptes vus par les mêmes personnes — deux comptes privés d'un même titulaire, ou deux comptes joints d'un même foyer : entre un compte privé et un compte joint, son historique révélerait le compte privé, ou la ligne disparaîtrait sans trace du registre de l'autre membre ; on la supprime alors ici et on la saisit là. Chaque lecteur d'une ligne lit ainsi tout son historique. Les lignes d'un virement supprimé reviennent, si on les restaure, comme des lignes ordinaires. | `Transaction`, `TransactionVersion` | `RegisterTest` |

## 3. Invariants

| ID | Invariant | Test |
|---|---|---|
| INV-01 | Aucun flottant binaire dans les calculs monétaires métier. | `NoFloatInApplicationCodeTest`, `MoneyTest` |
| INV-02 | Représentation exacte des montants. | `MoneyTest` |
| INV-03 | Arrondis définis et appliqués de façon uniforme. | `MoneyTest` (aucun arrondi au LOT-01 : toute saisie à arrondir est refusée) ; LOT-06 pour les taux |
| INV-04 | Atomicité des opérations financières. | `TransferTest` |
| INV-05 | Cohérence des soldes (solde calculé = solde initial + somme des lignes ; écart avec le solde constaté signalé). | `BalanceTest` pour le calcul ; `AccountsPageTest` pour l'écart avec le solde constaté ; `RegisterTest` après chaque correction |
| INV-06 | Idempotence des imports. | LOT-03 |
| INV-07 | Conservation des références sources. | LOT-03 |
| INV-08 | Absence de double comptabilisation des virements. | `TransferTest`, `TransferPrivacyTest` |
| INV-09 | Absence de double comptabilisation des comptes joints. | `AccountVisibilityTest`, `TransferPrivacyTest` |
| INV-10 | Cohérence entre imports de fichiers et imports bancaires. | LOT-03 / BANK-02 |
| INV-11 | Cohérence des répartitions communes (somme des parts = montant). | LOT-07 |
| INV-12 | Distinction entre capital, intérêts et liquidités. | LOT-06 |
| INV-13 | Distinction entre flux et patrimoine. | LOT-07 |
| INV-14 | Distinction entre remboursement médical et revenu ordinaire. | LOT-06 |
| INV-15 | Distinction entre opérations provisoires et définitives. | LOT-03 |
| INV-16 | Distinction entre montant nul et donnée absente. | `BalanceTest`, `HomePageTest` |
| INV-17 | Traçabilité des corrections. | `RegisterTest`, `AccountsPageTest` |
| INV-18 | Confidentialité des données (aucune fuite d'un compte privé, y compris par agrégat). | `AccountVisibilityTest`, `TransferPrivacyTest`, `RegisterTest`, `AccountsPageTest`, `HomePageTest`, `UserAdministrationTest` |

## 4. Indicateurs (définitions du porteur)

1. **Reste à vivre après charges fixes** = revenus encaissés − charges fixes payées.
2. **Solde des flux** = entrées − sorties financières pertinentes.
3. **Liquidités disponibles** = soldes des comptes retenus comme disponibles.

Ces trois indicateurs sont toujours affichés séparément (DF-021). Ils se calculent sur un périmètre (R-10) ; une
entrée de fonds n'y est pas un revenu ordinaire.

## 5. Règles à formaliser aux lots suivants (propositions)

| Sujet | Proposition | Lot |
|---|---|---|
| Lignes restaurées d'un virement supprimé | Elles reviennent comme deux opérations ordinaires, un revenu et une dépense (R-13), et aucun écran ne permet de les relier avant les imports : pour corriger un virement, le modifier plutôt que le supprimer. | LOT-03 |
| Ligne de montant nul | Aucun écran n'en crée ; une ligne nulle venue d'un import ne pourrait pas être corrigée par le formulaire actuel, qui exige un montant positif. | LOT-03 |
| Entrées de fonds, sorties de fonds et ajustements dans les indicateurs | Jamais ajoutés aux revenus ni aux dépenses (R-10, R-12). Leur place dans chacun des trois indicateurs (§4) — notamment un apport au compte joint vu par l'autre membre — est à fixer avec le tableau de bord. | LOT-04 |
| Virement dont l'auteur n'a plus accès à une ligne | Il reste certain et personne ne peut le défaire (R-05) ; à traiter avec le départ d'un membre du foyer. | LOT-07 |
| Virement à cheval sur deux périodes | Aujourd'hui interne dans chacune (R-10) : aucun flux, alors que la somme des soldes varie entre les deux dates (R-07). À confirmer ou à remplacer par une sortie puis une entrée datées, avec les comparaisons de périodes. | LOT-04 |
| Sens de « revenu » et « dépense » | Aujourd'hui toute ligne ordinaire positive ou négative : un remboursement d'achat y est un revenu, et une ligne du jour du solde initial compte dans les flux sans entrer dans le solde (R-03). À préciser avec les catégories. | LOT-04 / LOT-06 |
| Ligne d'un compte joint liée par un autre membre | Le premier membre qui confirme un virement sur une ligne en décide ; un autre ne peut ni le défaire ni y substituer le sien (R-05, R-09), et une hypothèse cède à la plus récente (R-06). Validé par le porteur, sous réserve de réévaluation si la règle gêne l'utilisation des comptes joints. | à l'usage |
| Compléter un virement à une ligne | Quand l'autre ligne arrive, il faut défaire puis relier, en deux écritures ; une opération unique est à prévoir avec les imports. | LOT-03 |
| Rattacher des lignes existantes ; virements supposés | Les règles existent (R-05, R-06) ; leurs écrans — relier deux lignes déjà saisies, proposer, confirmer ou écarter un virement supposé — viennent avec les imports (AD-012). | LOT-03 |
| Historique des modifications d'un compte | Seules les lignes ont un historique (R-13) : un changement de nom ou de solde initial d'un compte n'est pas conservé. À décider si le besoin apparaît. | à décider |
| Correspondances de virement issues des imports | Une correspondance trouvée automatiquement n'est qu'un virement supposé (R-06), sauf identifiant bancaire commun aux deux lignes. | LOT-03 |
| Transaction supprimée puis réimportée | La suppression conserve la référence source : un import ultérieur la reconnaît et ne la recrée pas, sauf restauration explicite. | LOT-03 |
| Opération provisoire devenant définitive | Même transaction mise à jour, jamais deux lignes. | LOT-03 / BANK-02 |
| Mouvements d'épargne | Virements internes : ni dépense ni perte patrimoniale ; ils réduisent les liquidités disponibles si le compte d'épargne n'est pas retenu comme disponible. | LOT-04 |
| Période incomplète | Signalée comme telle ; jamais comparée comme une période complète sans avertissement. | LOT-04 |
| Mensualité de crédit | Sortie de liquidités pour son montant total ; seuls intérêts et assurance sont des coûts ; le capital diminue la dette. | LOT-04 / LOT-06 |
| Remboursement de santé | Jamais un revenu ordinaire ; réduit le coût médical net ; reste daté de son encaissement. | LOT-06 |
| Échéancier de crédit | Mensualité constante ; intérêts arrondis au centime ; dernière échéance ajustée ; écarts corrigeables à la main ; échéancier calculé affiché comme estimation. | LOT-06 |
| Arrivée ou départ d'un membre du foyer | Répartitions passées figées. Le sort des comptes joints du membre reste à définir : d'ici là, l'administration refuse de changer le foyer du titulaire d'un compte joint. | LOT-07 |
