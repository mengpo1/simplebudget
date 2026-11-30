---
name: review
description: Revue indépendante d'un changement — code, tests, régressions, confidentialité, autorisations, sécurité, dépendances, licences, conformité aux exigences. À utiliser avant de clôturer un lot ou de proposer une publication.
argument-hint: [réf Git de base, défaut origin/main]
context: fork
agent: qa-security-reviewer
---

Base de comparaison : $ARGUMENTS (à défaut `origin/main`).

## Quand l'utiliser
Avant la clôture d'un lot, avant toute demande de push ou de PR, ou après un changement sensible
(permissions, confidentialité, imports, secrets, dépendances, harnais).

## Prérequis
Changement réalisé par un autre agent que toi ; dépôt dans un état cohérent (diff identifiable).

## Procédure
1. `git diff <base>...HEAD --stat` puis lecture du diff ; lecture ciblée du contexte nécessaire.
2. Relance toi-même `make ci` et les tests ciblés ; compare aux résultats annoncés.
3. Passe en revue : exigences et décisions concernées, autorisations et confidentialité (tests négatifs),
   validation des entrées, secrets et données réelles, tests affaiblis, dépendances et licences, provenance.
4. Pour chaque constat, construis un scénario concret et vérifie-le si possible.

## Commandes
`git diff <base>...HEAD` · `make ci` · `python3 harness/scripts/scan_secrets.py --all`

## Livrables
Constats classés `bloquant` / `important` / `mineur` avec preuve (fichier:ligne, commande, sortie) ;
liste de ce qui a été vérifié et de ce qui n'a pas pu l'être ; avis final : prêt ou non.

## Réussite
Aucun constat bloquant ouvert ; chaque résultat annoncé par l'implémenteur a été reproduit ou signalé comme non vérifié.

## Arrêt
Constat bloquant de sécurité ou de confidentialité : arrêt et remontée immédiate. Tu ne modifies aucun fichier.
