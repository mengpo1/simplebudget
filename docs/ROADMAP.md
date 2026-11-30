# Feuille de route et état des lots

Statuts : `à faire`, `en cours`, `terminé`, `bloqué`. Ce fichier est l'unique registre d'avancement.

## Lots principaux

| Lot | Contenu | Statut | Notes |
|---|---|---|---|
| LOT-00 | Harnais, analyse upstream, choix architectural | terminé (décisions AD-001 à AD-006 en attente) | Rapport remis au porteur ; rien n'est poussé sur GitHub. Revue indépendante : « prêt », constats ouverts N1 à N8 dans SECURITY.md §4 (correctifs en attente d'accord). |
| LOT-01 | Socle : Laravel, PostgreSQL, modèle financier, authentification, utilisateurs, foyers, permissions, invariants essentiels | à faire | Démarre après validation de AD-001 à AD-005. |
| LOT-02 | Comptes privés et joints, registre ligne par ligne, revenus, dépenses, virements, recherche, filtres, soldes | à faire | |
| LOT-03 | Import de fichiers : CSV, OFX, profils, prévisualisation, doublons, rapprochement, historique, annulation | à faire | Formats réels des banques prioritaires à obtenir du porteur (en-têtes, sans données). |
| LOT-04 | Catégorisation, tableau de bord, comparaisons, indicateurs, graphiques | à faire | |
| LOT-05 | Charges fixes, abonnements, hausses tarifaires, dépenses inhabituelles et exceptionnelles, alertes | à faire | |
| LOT-06 | Remboursements de santé, reste à charge, emprunts, tableaux d'amortissement | à faire | |
| LOT-07 | Épargne, placements, immobilier, valorisations, répartition des dépenses communes, consolidation | à faire | |
| LOT-08 | Exports, sauvegardes, restauration, audit, corrections, documentation utilisateur, déploiement | à faire | |

Tests et sécurité sont intégrés à chaque lot. Une version avec imports de fichiers peut être livrée avant la
synchronisation bancaire.

## Lots bancaires (hors chemin critique)

| Lot | Contenu | Statut | Notes |
|---|---|---|---|
| BANK-01 | Analyse comparative Data Importer / Actual, fournisseur, conditions d'accès | en cours | Première comparaison faite (UPSTREAM.md §4). Reste : fournisseur et version réellement utilisés par le porteur, conditions et coûts d'Enable Banking. |
| BANK-02 | Prototype minimal et tests simulés, intégré au moteur commun | à faire | Après LOT-03 (moteur commun). |
| BANK-03 | Validation BoursoBank réelle | à faire | Exige l'accord explicite du porteur. |
| BANK-04 | Crédit Mutuel, Crédit Municipal, Caisse d'Épargne | à faire | Validation séparée par établissement. |
| BANK-05 | Planification, renouvellement, alertes, sécurité, documentation, coexistence avec les fichiers | à faire | |

Un connecteur n'est jamais déclaré opérationnel sur la seule base de tests simulés. Supprimer définitivement la
synchronisation bancaire exige une décision du porteur.

## Reporté volontairement (à créer quand le besoin existe)

| Élément | Lot prévu | Raison |
|---|---|---|
| `compose.yaml`, image Docker, `make dev`, `make test`, `make lint` applicatif | LOT-01 | Pas d'application avant la validation de l'architecture ; aucune commande simulée. |
| `make test-finance`, `make test-import`, `make test-security`, `make backup-test` | LOT-01 à LOT-08 | Ajoutées avec les tests correspondants. |
| PHPStan/Larastan, Pint, Playwright, build Docker en CI | LOT-01+ | Idem. |
| Protection de branche GitHub, propriétaires de code | dès autorisation | Modification distante non autorisée pendant le LOT-00. |
| Nix Flakes | non prévu | Aucun bénéfice concret identifié à ce stade. |
