---
name: harness-check
description: Valide et entretient le harnais de développement (instructions, agents, skills, protections, autotests, CI). À utiliser après toute modification du harnais ou en cas de doute sur une protection.
---

## Quand l'utiliser
Après une modification de `harness/`, `.claude/`, `.github/workflows/`, du `Makefile` ou de `CLAUDE.md` ;
après une mise à jour de Claude Code ; en début de lot si le dernier contrôle est ancien.

## Prérequis
Git, make, python3. Pour le contrôle réel dans Claude Code : `claude` installé et authentifié (consomme des tokens).

## Procédure
1. `make ci` : structure, secrets, tests affaiblis, autotests des protections.
2. `make claude-check` (à la demande) : chargement réel des instructions, des 4 agents et des 7 skills,
   refus réel d'un force-push par le garde-fou, dans une copie jetable du projet.
3. Compare les protections actives au tableau de `docs/SECURITY.md` ; mets-le à jour si une limite change.
4. Corrige les défauts sans ajouter de mécanisme : un contrôle ajouté doit avoir son autotest.

## Commandes
`make ci` · `make claude-check` · `python3 harness/scripts/check_harness.py`

## Livrables
État bref : contrôles exécutés et leur résultat, contrôles non exécutés (et pourquoi), défauts corrigés, limites.

## Réussite
`make ci` à 0 ; `make claude-check` à 0 lorsqu'il est exécutable ; aucun contrôle déclaré sans avoir été exécuté.

## Arrêt
Une protection ne peut être rétablie simplement, ou sa modification affaiblirait un contrôle : arbitrage du porteur.
