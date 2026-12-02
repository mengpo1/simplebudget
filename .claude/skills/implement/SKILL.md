---
name: implement
description: Spécifie brièvement, développe et teste une fonctionnalité ou une correction délimitée par une exigence ou un lot. À utiliser pour tout développement applicatif.
argument-hint: <LOT-xx / REQ-xx ou description courte>
---

Objet : $ARGUMENTS

## Quand l'utiliser
Pour implémenter un incrément rattaché à une exigence (`docs/REQUIREMENTS.md`) et à un lot (`docs/ROADMAP.md`).

## Prérequis
Lot autorisé par le porteur ; branche dédiée (jamais `main`) ; `make ci` au vert avant de commencer.

## Procédure
1. Spécification en quelques lignes : exigence visée, critères d'acceptation, invariants et permissions concernés.
2. Réutilisation : examiner les composants upstream (`/upstream`), puis les mécanismes natifs de Laravel ; réutiliser lorsque c'est pertinent ; ne développer que ce qui manque.
3. Tests d'abord pour les règles financières et les permissions (attendus calculés indépendamment ; test négatif de confidentialité).
4. Implémentation la plus simple ; migration réversible ; aucune abstraction anticipée.
5. Tests ciblés pendant l'itération, puis `make ci`.
6. Revue indépendante si le risque le justifie : `/finance-check`, `/review`.
7. Mets à jour la documentation strictement nécessaire (registre, feuille de route).

## Commandes
`make check` · `make ci` · tests ciblés du lot (cibles ajoutées au `Makefile` à mesure qu'elles existent).

## Livrables
Code, tests, migration éventuelle, compte rendu : fichiers modifiés, tests exécutés et leur résultat réel, limites.

## Réussite
Critères d'acceptation vérifiés par des tests exécutés ; invariants et permissions respectés ; `make ci` à 0.

## Arrêt
Exigence ambiguë sur une règle financière ; conflit avec une décision validée ; besoin d'une dépendance
payante, d'un service externe ou de données réelles ; changement de périmètre → arbitrage du porteur.
