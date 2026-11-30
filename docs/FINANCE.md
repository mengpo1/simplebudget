# Règles et invariants financiers

Registre unique des règles financières. Chaque invariant doit être associé à un test indépendant dont l'attendu
est calculé sans le code testé. Colonne « Test » : identifiant du test une fois écrit, sinon lot prévu.

## 1. Représentation des montants (AD-002)

- Devise unique : euro. Montants stockés et additionnés en **centimes entiers** ; aucun flottant.
- Calculs faisant intervenir un taux ou une proportion (intérêts, parts) : décimal exact (`brick/math`), puis
  arrondi explicite au centime.
- Arrondi par défaut proposé : au centime le plus proche, demi vers le haut en valeur absolue (arrondi commercial).
- Centimes résiduels d'une répartition : méthode du plus fort reste, départage par ordre fixe des membres ;
  la somme des parts égale toujours le montant réparti.
- Un montant nul (0) et une donnée absente (`null`) sont deux états distincts, en base comme à l'affichage.

## 2. Invariants

| ID | Invariant | Test |
|---|---|---|
| INV-01 | Aucun flottant binaire dans les calculs monétaires métier. | LOT-01 |
| INV-02 | Représentation exacte des montants. | LOT-01 |
| INV-03 | Arrondis définis et appliqués de façon uniforme. | LOT-01 |
| INV-04 | Atomicité des opérations financières. | LOT-01 |
| INV-05 | Cohérence des soldes (solde calculé = solde initial + somme des lignes ; écart avec le solde constaté signalé). | LOT-02 |
| INV-06 | Idempotence des imports. | LOT-03 |
| INV-07 | Conservation des références sources. | LOT-03 |
| INV-08 | Absence de double comptabilisation des virements. | LOT-02 |
| INV-09 | Absence de double comptabilisation des comptes joints. | LOT-02 |
| INV-10 | Cohérence entre imports de fichiers et imports bancaires. | LOT-03 / BANK-02 |
| INV-11 | Cohérence des répartitions communes (somme des parts = montant). | LOT-07 |
| INV-12 | Distinction entre capital, intérêts et liquidités. | LOT-06 |
| INV-13 | Distinction entre flux et patrimoine. | LOT-07 |
| INV-14 | Distinction entre remboursement médical et revenu ordinaire. | LOT-06 |
| INV-15 | Distinction entre opérations provisoires et définitives. | LOT-03 |
| INV-16 | Distinction entre montant nul et donnée absente. | LOT-01 |
| INV-17 | Traçabilité des corrections. | LOT-02 |
| INV-18 | Confidentialité des données (aucune fuite d'un compte privé, y compris par agrégat). | LOT-01 |

## 3. Indicateurs (définitions du porteur)

1. **Reste à vivre après charges fixes** = revenus encaissés − charges fixes payées.
2. **Solde des flux** = entrées − sorties financières pertinentes.
3. **Liquidités disponibles** = soldes des comptes retenus comme disponibles.

Ces trois indicateurs sont toujours affichés séparément (DF-021).

## 4. Règles à formaliser (propositions)

Le LOT-01 formalise simplement, sans moteur comptable parallèle, les règles sur : soldes initiaux, transactions
signées, virements internes, virements partiellement rapprochés, remboursements, crédits, répartitions communes,
ajustements de rapprochement, confidentialité entre comptes privés et joints. Les lignes ci-dessous sont des
propositions de départ ; tant qu'une règle n'est pas validée, elle n'est pas implémentée comme définitive.

| Sujet | Proposition | Lot |
|---|---|---|
| Solde initial | Donnée du compte (montant et date), pas une transaction ; solde calculé = solde initial + somme des lignes postérieures. | LOT-01 |
| Virements internes | Deux transactions liées (AD-003), exclues des revenus, des dépenses et du solde des flux ; sans effet sur le patrimoine. | LOT-01 |
| Virement partiellement rapproché | Une seule des deux lignes est connue (autre compte non suivi ou pas encore importé) : la ligne reste typée virement, signalée « contrepartie manquante », jamais comptée en dépense ou en revenu. | LOT-01 |
| Ajustement de rapprochement | Transaction typée « ajustement », motivée et tracée, créée seulement à la demande de l'utilisateur pour aligner le solde calculé sur le solde constaté. | LOT-01 |
| Mouvements d'épargne | Virements internes : ni dépense ni perte patrimoniale ; ils réduisent les liquidités disponibles si le compte d'épargne n'est pas retenu comme disponible. | LOT-04 |
| Mensualité de crédit | Sortie de liquidités pour son montant total ; seuls intérêts et assurance sont des coûts ; le capital diminue la dette. Traitement dans le reste à vivre et le solde des flux à trancher. | LOT-04 / LOT-06 |
| Remboursement de santé | Jamais un revenu ordinaire ; réduit le coût médical net ; reste daté de son encaissement. | LOT-06 |
| Transaction supprimée puis réimportée | La suppression conserve la référence source : un import ultérieur la reconnaît et ne la recrée pas, sauf restauration explicite. (Actual fait l'inverse par défaut.) | LOT-03 |
| Opération provisoire devenant définitive | Même transaction mise à jour, jamais deux lignes. | LOT-03 / BANK-02 |
| Compte joint | Compté une fois au niveau du foyer ; la part de chacun n'est qu'analytique. | LOT-02 / LOT-07 |
| Échéancier de crédit | Mensualité constante ; intérêts de l'échéance arrondis au centime ; dernière échéance ajustée pour solder le capital ; écarts avec la banque corrigeables à la main ; échéancier calculé affiché comme estimation. | LOT-06 |
| Arrivée ou départ d'un membre du foyer | Les répartitions passées restent figées ; la répartition par défaut ne change que pour l'avenir. | LOT-07 |
| Période incomplète | Signalée comme telle ; jamais comparée comme une période complète sans avertissement. | LOT-04 |
