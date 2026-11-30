---
name: upstream
description: Analyse, compare et réutilise le code des projets de référence (Firefly III, Data Importer, Actual Budget) pour un besoin précis, en respectant licences et provenance. À utiliser avant d'écrire un composant qui existe peut-être déjà en amont.
argument-hint: <besoin ou composant recherché>
---

Besoin étudié : $ARGUMENTS

## Quand l'utiliser
Avant d'implémenter un composant non trivial (parseur, calcul, rapprochement, connecteur, écran complexe).

## Prérequis
Sources upstream présentes en lecture seule aux commits épinglés dans `docs/UPSTREAM.md`
(`make upstream` les récupère hors du dépôt, push désactivé). Ne jamais les modifier.

## Procédure
1. Consulte d'abord `docs/UPSTREAM.md` : l'analyse existante est-elle encore valable ? Ne la refais pas sans raison.
2. Recherche ciblée (Grep/Glob) dans les sources ; lis seulement les fichiers pertinents.
3. Évalue chaque candidat : taille, dépendances entraînées, tests fournis, adéquation aux 36 décisions.
4. Choisis : copie adaptée (code PHP sous AGPL), transposition en PHP (Actual, MIT), bibliothèque Composer, ou rien.
5. En cas de reprise : en-tête de copyright conservé, entrée dans `THIRD_PARTY_NOTICES.md`
   (projet, version, commit, fichier, licence, modifications), tests upstream repris s'ils existent.
6. Ajoute à `docs/UPSTREAM.md` uniquement le constat nouveau et utile.

## Commandes
`make upstream` · `git -C <source> log -1 --format=%H`

## Livrables
Recommandation brève : composant retenu ou écarté, chemin, version, licence, effort d'adaptation, risques.

## Réussite
Chaque affirmation cite un chemin de fichier ; faits lus dans le code et inférences sont distingués.

## Arrêt
Licence incompatible ou incertaine ; composant qui imposerait un service externe obligatoire ;
tout besoin d'accès bancaire réel (jamais dans ce skill).
