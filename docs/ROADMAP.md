# Feuille de route et état des lots

Statuts : `à faire`, `en cours`, `terminé`, `bloqué`. Ce fichier est l'unique registre d'avancement.

## Lots principaux

| Lot | Contenu | Statut | Notes |
|---|---|---|---|
| LOT-00 | Harnais, analyse upstream, choix architectural | terminé | Décisions AD-001 à AD-006 validées le 2026-11-30. Revue indépendante : constats N1 à N3 corrigés, N4 à N8 traités dans SECURITY.md §4. |
| LOT-01 | Socle : Laravel, PostgreSQL, modèle financier, authentification, utilisateurs, foyers, permissions, invariants essentiels | terminé | Fusionné le 2026-11-30. Règles R-01 à R-10 dans FINANCE.md §2. Arbitrages AD-007 (journal et alerte d'administration) et AD-008 (virements relatifs au périmètre) ; constats I-1 à I-5 de la revue dans SECURITY.md §5. |
| LOT-02 | Comptes privés et joints, registre ligne par ligne, revenus, dépenses, virements, recherche, filtres, soldes | terminé, fusionné le 2026-12-01 | Décisions AD-009 à AD-013 ; règles R-11 à R-13 dans FINANCE.md §2. Écrans « Comptes » (création, modification, archivage, rapprochement avec ajustement) et « Transactions » (saisie, recherche, tri, filtres, pagination, correction, suppression réversible, historique). Reporté au LOT-03 : rattachement de lignes existantes et virements supposés. |
| LOT-03 | Import de fichiers : CSV, OFX, profils, prévisualisation, doublons, rapprochement, historique, annulation | terminé, fusionné le 2026-12-01 | Décisions AD-013 à AD-017 ; règles R-14 à R-16 dans FINANCE.md §2. Moteur commun (`App\Models\Import`), lecteurs CSV et OFX, écrans « Imports » (quatre étapes, historique, annulation) et « Virements » (supposés, rattachement, complétion). Rapprochement inspiré d'Actual Budget, sans code repris (UPSTREAM.md §6). Migrations incrémentales conservant les données. Aucun format bancaire n'est déclaré compatible : les en-têtes des exports des banques prioritaires restent à fournir par le porteur (sans données). |
| LOT-04 | Catégorisation, tableau de bord, comparaisons, indicateurs, graphiques | terminé, fusionné le 2026-12-02 | Validé par le porteur sur le commit `c2a81f6` (PR nº 5), règles R-17 à R-21 et limites résiduelles comprises. Décisions AD-018 et AD-019 (validées) ; règles R-17 à R-21 dans FINANCE.md §2. Catégories à deux niveaux, communes ou privées ; catégorisation locale par clé de libellé (choix manuels, puis dictionnaire) ; registre complété (catégorie, correction directe et groupée, charges fixes marquées à la main) ; tableau de bord à l'accueil et page « Analyses » ; graphiques dessinés par le serveur, sans bibliothèque. Revues financière et qualité-sécurité : aucun défaut bloquant, défauts importants corrigés, points à arbitrer dans FINANCE.md §5. |
| LOT-05 | Charges fixes, abonnements, hausses tarifaires, dépenses inhabituelles et exceptionnelles, alertes, comparaison à date égale | terminé, fusionné le 2026-12-02 | Validé par le porteur sur le commit `6e0fc0a` (PR nº 6, fusion `d42b9c8`) : règles R-22 à R-27, AD-021, arbitrages A1 à A4, seuils de détection et limites résiduelles compris. Décisions AD-020 et AD-021 (validées) ; règles R-22 à R-27 et compléments de R-20 et R-21 dans FINANCE.md §2. Dépenses récurrentes détectées dans le registre et proposées ; charges fixes et abonnements confirmés par une personne, avec paiements, coût réel, équivalents et variations de prix ; dépenses inhabituelles proposées, dépenses exceptionnelles marquées à la main ; alertes dans l'application, sans doublon ; reste à vivre avec charges fixes confirmées ; comparaison à date égale. Principes de détection inspirés d'Actual Budget, sans code repris (UPSTREAM.md §8). Aucune transaction future, aucun service externe, aucune dépendance nouvelle. Revues financière et qualité-sécurité indépendantes sur le commit `958d724` : aucun défaut bloquant ; constats importants corrigés et testés (paiement suivi une seule fois, marque manuelle, alerte de hausse, déclenchement, alerte répondue, montants limites), limites mineures documentées. |
| LOT-06 | Remboursements de santé, reste à charge, emprunts, tableaux d'amortissement | terminé, fusionné le 2026-12-03 | Validé par le porteur sur le commit `b4cd0b5` (PR nº 7, fusion `a34afb4`) : AD-023, règles R-28 à R-32, arbitrages A1 à A6 et limites résiduelles compris. Décisions AD-022 et AD-023 (validées) ; règles R-28 à R-32 dans FINANCE.md §2. Aucune transaction datée après aujourd'hui : refus à la saisie et à l'import, lignes futures existantes conservées et non comptées avant leur jour. Santé : rapprochement d'un remboursement et d'une dépense par une relation entre deux lignes, reste à charge dans le périmètre du lecteur, suivi et propositions. Crédits : prêts à taux fixe, tableau d'amortissement calculé en entiers, importé (CSV) ou corrigé, paiement des échéances par des lignes du registre, chiffres confirmés et estimés ; la mensualité reste une dépense, aucun total ne lit un crédit. Aucun composant upstream réutilisé (UPSTREAM.md §9), aucune dépendance nouvelle. |
| LOT-07 | Épargne, placements, immobilier, valorisations, répartition des dépenses communes, consolidation | terminé, fusionné le 2026-12-03 | Validé par le porteur sur le commit `7381009` (PR nº 8, fusion `7cf12bf`) : AD-025, règles R-33 à R-36, arbitrages de clôture A1 à A3, traitement conservateur des soldes inconnus et limites résiduelles compris. Les cinq arbitrages préalables sont rendus (AD-024, 2026-12-03) : arrivée et départ d'un membre du foyer ; capital restant dû ; périmètres du patrimoine ; répartition des dépenses communes ; patrimoine et mensualités de crédit. Décisions AD-024 et AD-025 (validées) ; règles R-33 à R-36 dans FINANCE.md §2. Changement de foyer dénoué dans sa transaction et transmission d'un compte joint ; capital restant dû théorique, d'après les paiements, constaté et actualisé ; patrimoine brut et net à une date par périmètre (privé, commun, accessible), actifs valorisés à la main, épargne, historique ; clés de répartition datées des dépenses des comptes joints, correction individuelle, lecture individuelle complémentaire. Aucun total existant modifié. Revues financière et qualité-sécurité ciblées faites, sans constat bloquant ; constats importants corrigés. Aucun composant upstream réutilisé (UPSTREAM.md §10), aucune dépendance nouvelle. Arbitrages de clôture rendus par le porteur le 2026-12-03 sur le commit `377d7a1` (AD-025) : choix de conception validés (A1) ; durée du changement de foyer acceptée provisoirement comme canal indirect, étude au LOT-08 (A2) ; valeurs patrimoniales inconnues distinguées somme par somme, correction ciblée avant fusion (A3). |
| LOT-08 | Exports, sauvegardes, restauration, audit, corrections, documentation utilisateur, déploiement | en cours | Mandat du 2026-12-03, dernier lot de la feuille de route fonctionnelle principale. Branche `claude/lot-08-exports-sauvegardes`. Le porteur autorise la réalisation du lot en autonomie, dans des orientations validées : exports CSV et JSON limités aux données accessibles à l'utilisateur ; sauvegardes techniques par `pg_dump`, chiffrées par un outil standard éprouvé à clés gérées séparément ; restauration technique en ligne de commande ; automatisation par le système hôte ; atomicité du changement de foyer conservée ; déploiement Docker Compose compatible Portainer ; première version stable préparée, sans publication. Les décisions prises en autonomie sont consignées (AD-026). Inscrit à la clôture du LOT-07 (AD-025, A2) : étude ciblée de réduction du canal indirect que constitue la durée d'un changement de foyer — ordre de grandeur du nombre de transactions privées à reclasser (`SECURITY.md` §3) —, l'atomicité du changement restant la référence. |

Tests et sécurité sont intégrés à chaque lot. Une version avec imports de fichiers peut être livrée avant la
synchronisation bancaire.

### Lot en cours : LOT-08

Rendre SimpleBudget installable, utilisable au quotidien, maintenable, sauvegardable, restaurable, exportable
et suffisamment documenté (DF-033, DF-034, DF-016, REQ-03, REQ-24, REQ-27) : exports CSV et JSON des données
accessibles au lecteur ; sauvegarde technique complète et restauration effectivement éprouvée ; étude du canal
de durée du changement de foyer ; audit de sécurité ciblé ; stabilisation ; déploiement Docker Compose,
Portainer et reverse proxy HTTPS ; manuels utilisateur et administrateur ; préparation d'une première version
stable, sans tag, release ni image publiés. Ni refonte générale, ni fonctionnalité reportée, ni lot bancaire.

Limites du LOT-07, validées à sa clôture (AD-025 ; `FINANCE.md` §5, `SECURITY.md` §3) : la durée d'un
changement de foyer est un canal indirect de divulgation d'un ordre de grandeur du nombre de transactions
privées à reclasser, accepté provisoirement et étudié au LOT-08 ; un compte dont le solde est inconnu rend
les dettes « incomplètes » ou « aucune dette connue », même s'il ne peut pas être à découvert (traitement
conservateur accepté) ; le passé est recalculé avec le foyer et les rapprochements d'aujourd'hui ; un foyer
vidé avant la règle de fermeture reste ouvert ; le dernier membre d'un foyer titulaire de comptes joints ne
peut ni les transmettre ni changer de foyer. Reportés : quotes-parts de propriété du patrimoine ; dépense
commune payée depuis un compte privé ; dettes entre membres.

Limites du LOT-06, validées à sa clôture (AD-023 ; `FINANCE.md` §5, `SECURITY.md` §3) : dépense privée et
remboursement commun non rapprochables ; cotisations de mutuelle hors du suivi des soins ; seuls les prêts à
taux fixe et échéances constantes sont calculés ; une échéance n'a qu'un paiement ; remboursement anticipé
sans prorata d'intérêts ; un crédit ne se supprime pas et ne change pas de compte.

Limites du LOT-05, validées à sa clôture (AD-021 ; `FINANCE.md` §5, `SECURITY.md` §3) : seuils de détection
fixes, à réexaminer lors des essais sur des relevés réels ; paiements toutes les deux ou quatre semaines ;
libellés qui changent à chaque paiement ; prix d'une récurrence suivie pour un seul montant ; deux
abonnements identiques prélevés le même jour ; hausse d'une catégorie répartie sur plusieurs comptes ;
alerte posée de nouveau après l'annulation puis la reprise d'un import ; compteur d'alertes du menu mis à
jour au chargement de page suivant.

Restent ouverts après le LOT-04 (`FINANCE.md` §5, `SECURITY.md` §3) :

- acceptés par le porteur à la clôture du LOT-04 (AD-019) : une période postérieure aux dernières données
  d'un compte n'est provisoirement pas signalée ; les autres limites résiduelles du lot ;
- reportés alors, traités depuis : remboursements de santé et crédits (LOT-06) ; changement de foyer d'une
  personne et catégories (LOT-07, R-33) ;
- hérités du LOT-03 : la structure réelle des exports des banques prioritaires (BoursoBank, Crédit Mutuel,
  Crédit Municipal, Caisse d'Épargne), à vérifier sur leurs en-têtes sans données avant de proposer des
  profils prêts à l'emploi ; les formats QIF, QFX, XLSX et CAMT, à n'ajouter que sur besoin établi ; le
  départage des transactions identiques après deux annulations successives, dette technique à réexaminer
  lors des essais réels (AD-017).

Méthode : avant d'écrire un composant, examiner d'abord les composants upstream, puis les mécanismes natifs de
Laravel ; réutiliser quand c'est pertinent ; ne développer que ce qui manque (`CLAUDE.md`, règle 1). Avant un
commit de finalisation ou un push, `make ci` est lancé seul et son code de sortie lu ; le commit vient
ensuite, dans une commande à part. Après chaque publication de commits, les résultats de la CI GitHub sont
consultés — en particulier le job `static-analysis` (PHPStan/Larastan), qui ne peut pas être exécuté dans
l'environnement cloud — et une erreur est corrigée avant de poursuivre : les erreurs d'analyse statique ne
s'accumulent pas d'un commit à l'autre, et aucun contrôle n'est désactivé ni contourné pour les faire taire.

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
| `make test-finance`, `make test-import`, `make test-security`, `make backup-test` | selon le besoin | `make test` suffit tant que la suite s'exécute en quelques secondes. |
| Playwright dans le dépôt et la CI (parcours critiques) | selon le besoin | Les parcours des LOT-02 et LOT-03 ont été vérifiés dans un navigateur par un script hors dépôt (au LOT-03, il a révélé un conflit de nom avec une fonction de Livewire que les tests côté serveur ne voient pas) ; les tests Livewire couvrent les mêmes actions côté serveur. Une suite intégrée demanderait Node et un job de CI de plus. |
| Rapprochement d'une dépense de santé privée avec un remboursement reçu sur un compte joint | selon le besoin | Reporté par le porteur (AD-022) : l'imputation privée d'un remboursement commun serait révélée par le contrôle du montant encore disponible. |
| Quotes-parts individuelles de propriété des biens, comptes et dettes communs | selon le besoin | Reporté par le porteur (AD-024, C) : le patrimoine se lit en privé, en commun ou en accessible ; la clé de répartition des dépenses ne dit rien de la propriété. |
| Dépense commune payée depuis un compte privé | selon le besoin | Reporté par le porteur (AD-024, D6) : aucune transaction privée n'est partagée, ni d'office ni volontairement ; seules les lignes des comptes joints se répartissent. |
| Rattachement manuel d'un nouveau tarif à une récurrence existante | selon le besoin | Reporté par le porteur à la clôture du LOT-05 (AD-021, A2) : une récurrence distinguée par son montant ne suit pas un changement de prix ; le nouveau montant est proposé comme une récurrence à confirmer. À ajouter si les essais sur des relevés réels le demandent. |
| Protection de branche GitHub, propriétaires de code | dès décision du porteur | Réglage du dépôt distant, non couvert par les autorisations données. |
| Nix Flakes | non prévu | Aucun bénéfice concret identifié à ce stade. |
