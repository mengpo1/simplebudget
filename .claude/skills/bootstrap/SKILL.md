---
name: bootstrap
description: Initialise et vérifie l'environnement de développement (outils, versions, hooks Git, contrôles du harnais). À utiliser au début du travail sur une nouvelle machine, un nouveau clone ou un nouveau conteneur.
---

## Quand l'utiliser
Première session sur un clone, changement de machine, ou doute sur l'état de l'environnement.

## Prérequis
Git, make et python3. Aucune modification de la configuration globale n'est faite ni requise.

## Procédure
1. `make bootstrap` : inventaire des outils et installation des hooks Git (config du dépôt uniquement).
2. `make ci` : contrôles statiques et autotests du harnais.
3. Lis `docs/ROADMAP.md` pour connaître le lot en cours.
4. Signale tout outil manquant ou version inadaptée ; n'installe rien globalement sans accord.

## Commandes
`make bootstrap` · `make ci`

## Livrables
Un état bref : système, versions des outils, hooks installés, résultat de `make ci`, écarts constatés.

## Réussite
`make bootstrap` et `make ci` se terminent avec le code 0 ; les écarts éventuels sont listés.

## Arrêt
Outil requis manquant, ou `make ci` en échec : rapporte la sortie exacte, ne contourne pas le contrôle.
