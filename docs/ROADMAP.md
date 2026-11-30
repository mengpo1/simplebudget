# Feuille de route et état des lots

Statuts : `à faire`, `en cours`, `terminé`, `bloqué`. Ce fichier est l'unique registre d'avancement.

## Lots principaux

| Lot | Contenu | Statut | Notes |
|---|---|---|---|
| LOT-00 | Harnais, analyse upstream, choix architectural | terminé | Décisions AD-001 à AD-006 validées le 2026-11-30. Revue indépendante : constats N1 à N3 corrigés, N4 à N8 traités dans SECURITY.md §4. |
| LOT-01 | Socle : Laravel, PostgreSQL, modèle financier, authentification, utilisateurs, foyers, permissions, invariants essentiels | à faire | Non lancé : attend l'autorisation du porteur. Périmètre proposé ci-dessous. |
| LOT-02 | Comptes privés et joints, registre ligne par ligne, revenus, dépenses, virements, recherche, filtres, soldes | à faire | |
| LOT-03 | Import de fichiers : CSV, OFX, profils, prévisualisation, doublons, rapprochement, historique, annulation | à faire | Rapprochement transposé d'Actual Budget. En-têtes des exports des banques prioritaires fournis ultérieurement par le porteur (sans données). |
| LOT-04 | Catégorisation, tableau de bord, comparaisons, indicateurs, graphiques | à faire | |
| LOT-05 | Charges fixes, abonnements, hausses tarifaires, dépenses inhabituelles et exceptionnelles, alertes | à faire | |
| LOT-06 | Remboursements de santé, reste à charge, emprunts, tableaux d'amortissement | à faire | |
| LOT-07 | Épargne, placements, immobilier, valorisations, répartition des dépenses communes, consolidation | à faire | |
| LOT-08 | Exports, sauvegardes, restauration, audit, corrections, documentation utilisateur, déploiement | à faire | |

Tests et sécurité sont intégrés à chaque lot. Une version avec imports de fichiers peut être livrée avant la
synchronisation bancaire.

### Périmètre proposé du LOT-01

1. Squelette Laravel 13 + Livewire 4 + PostgreSQL dans le dépôt ; `compose.yaml` (application et base) ; cibles
   `make dev`, `make test`, `make lint` ; Pint, PHPUnit sur PostgreSQL, Larastan ; CI étendue en conséquence.
2. Règles financières formalisées simplement dans FINANCE.md §4 (soldes initiaux, transactions signées, virements
   internes et partiellement rapprochés, remboursements, crédits, répartitions communes, ajustements de
   rapprochement, confidentialité privé/joint), avec les tests des invariants INV-01 à INV-04, INV-16 et INV-18.
3. Modèle minimal : utilisateurs, foyers (un par utilisateur), comptes (propriétaire, privé ou joint, solde
   initial), transactions signées en centimes, lien entre les deux lignes d'un virement.
4. Authentification : identifiant et mot de passe, double authentification facultative, aucune inscription
   publique, utilisateurs créés et désactivés par un administrateur, limitation des tentatives.
5. Permissions : filtrage d'accès aux comptes en un point unique, tests négatifs systématiques ; le rôle
   d'administrateur ne donne pas accès aux finances.
6. Garde-fous de test : aucune requête réseau sortante possible, base de test dédiée.

Hors périmètre : écrans des comptes et des transactions (LOT-02), imports (LOT-03).

## Lots bancaires (hors chemin critique)

| Lot | Contenu | Statut | Notes |
|---|---|---|---|
| BANK-01 | Analyse comparative Data Importer / Actual, fournisseur, conditions d'accès | en cours | Première comparaison faite (UPSTREAM.md §4) ; Enable Banking prioritaire (AD-006). Reste : conditions et coûts d'Enable Banking ; fournisseur, versions et éventuel compte GoCardless du porteur, fournis ultérieurement (non bloquant). |
| BANK-02 | Prototype minimal et tests simulés, intégré au moteur commun | à faire | Après LOT-03 (moteur commun). |
| BANK-03 | Validation BoursoBank réelle | à faire | Exige l'accord explicite du porteur. |
| BANK-04 | Crédit Mutuel, Crédit Municipal, Caisse d'Épargne | à faire | Validation séparée par établissement. |
| BANK-05 | Planification, renouvellement, alertes, sécurité, documentation, coexistence avec les fichiers | à faire | |

Un connecteur n'est jamais déclaré opérationnel sur la seule base de tests simulés. Supprimer définitivement la
synchronisation bancaire exige une décision du porteur.

## Reporté volontairement (à créer quand le besoin existe)

| Élément | Lot prévu | Raison |
|---|---|---|
| `compose.yaml`, image Docker, `make dev`, `make test`, `make lint` applicatif | LOT-01 | Pas d'application avant le LOT-01 ; aucune commande simulée. |
| `make test-finance`, `make test-import`, `make test-security`, `make backup-test` | LOT-01 à LOT-08 | Ajoutées avec les tests correspondants. |
| PHPStan/Larastan, Pint, Playwright, build Docker en CI | LOT-01+ | Idem. |
| Protection de branche GitHub, propriétaires de code | dès décision du porteur | Réglage du dépôt distant, non couvert par les autorisations données. |
| Nix Flakes | non prévu | Aucun bénéfice concret identifié à ce stade. |
