---
name: finance-check
description: Valide les invariants et les calculs financiers touchés par un changement (montants exacts, arrondis, soldes, virements, répartitions, crédits, patrimoine, remboursements de santé). À utiliser après toute modification d'une règle ou d'un calcul financier.
argument-hint: [réf Git de base, défaut origin/main]
context: fork
agent: finance-reviewer
---

Base de comparaison : $ARGUMENTS (à défaut `origin/main`).

## Quand l'utiliser
Un changement touche un calcul monétaire, un indicateur, un solde, un rapprochement ou un invariant de `docs/FINANCE.md`.

## Prérequis
Changement terminé par un autre agent que toi ; tests exécutables localement.

## Procédure
1. `git diff <base>...HEAD --stat` puis lecture ciblée des fichiers financiers modifiés.
2. Associe chaque changement aux invariants INV-xx de `docs/FINANCE.md`.
3. Pour chacun : trouve le test, recalcule l'attendu indépendamment, exécute le test, relève la sortie.
4. Cherche les cas limites non couverts (centimes résiduels, nul/absent, virements, comptes joints, période incomplète).
5. Cherche tout flottant dans un calcul monétaire (`float`, `(float)`, `floatval`, `round(` sans mode explicite).

## Commandes
`git diff <base>...HEAD` · tests financiers du projet (`make test-finance` dès qu'elle existe) · `make check`

## Livrables
Tableau invariant → `conforme` / `non conforme` / `non vérifié`, avec preuve (fichier:ligne, commande, sortie,
calcul de contrôle), et liste des tests manquants.

## Réussite
Chaque conclusion est appuyée par un test exécuté ou un calcul de contrôle reproductible.

## Arrêt
Règle financière ambiguë ou contradictoire : ne tranche pas, formule la question pour le porteur.
Tu ne modifies aucun fichier.
