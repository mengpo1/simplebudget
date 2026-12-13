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
| LOT-08 | Exports, sauvegardes, restauration, audit, corrections, documentation utilisateur, déploiement | terminé, fusionné le 2026-12-04 | Validé définitivement par le porteur le 2026-12-04 sur le commit `96dfbee` (PR nº 9, fusion `5eb3afc`) : décisions AD-026 à AD-029, choix de réalisation du dernier correctif et limites résiduelles compris. Étapes de cette validation, le même jour : sous réserve de trois corrections ciblées, apportées (AD-028), puis sous réserve d'un dernier correctif, apporté (AD-029). Mandat du 2026-12-03, dernier lot de la feuille de route fonctionnelle principale, réalisé en autonomie dans des orientations validées ; décisions prises en autonomie (AD-026, AD-027) validées par le porteur sous réserve des corrections de clôture (AD-028). Branche `claude/lot-08-exports-sauvegardes`. **Exports** CSV et JSON du registre et export JSON des données accessibles au lecteur, en flux, bornés par le filtre d'accès (`EXPORTS.md`). **Sauvegarde technique** par `pg_dump`, chiffrée par OpenPGP pour une clé publique (`docker/backup.sh`) ; **restauration** en ligne de commande, en deux temps, la base remplacée étant conservée (`docker/restore.sh`). **Restauration réelle** d'un jeu synthétique représentatif de tous les lots dans une installation neuve et isolée : 127 attendus indépendants sur 127, 152 pages identiques, permissions, authentification et double authentification vérifiées ; archive corrompue, clé incorrecte et restauration interrompue refusées sans toucher la base en service ; mise à jour depuis `7cf12bf` et retour arrière par restauration vérifiés. **Canal de durée du changement de foyer** étudié, réduit et non supprimé (`SECURITY.md` §3). **Audit de sécurité ciblé** indépendant : aucun constat bloquant ; constats importants corrigés (proxies de confiance, cookies, en-têtes de sécurité, fichier Compose de production), constats mineurs corrigés ou documentés. **Déploiement** : `compose.production.yaml`, procédure Portainer essayée (construction depuis le dépôt), configurations de référence nginx et Caddy essayées, procédure de mise à jour et de retour arrière. **Performance** mesurée sur 30 000 et 100 000 opérations synthétiques : trois corrections simples (export du registre en temps linéaire, compteur d'alertes de l'en-tête, lecture groupée sur la page du foyer), sans cache ni opération de schéma. **Manuels** utilisateur et administrateur, journal des modifications, notes de version ; version candidate `1.0.0-rc.1` validée par le porteur, sans étiquette, release ni image publiée. Aucune règle financière validée modifiée ; aucune dépendance nouvelle ; harnais et CI non modifiés. Revues finales qualité-sécurité et financière ciblées, indépendantes : aucun constat bloquant ; le constat important (bascule de restauration interrompue) et les constats mineurs simples sont corrigés. **Clôture** (2026-12-04, AD-028) : onze arbitrages du porteur consignés ; trois corrections ciblées — sessions (« rester connecté » limité à 30 jours et exclu avec un second facteur, révocations à la désactivation, à la réactivation et à la confirmation d'un second facteur), restauration (bascule refusée sur une clé `APP_KEY` constatée différente, verrou par installation, archives déchiffrées temporaires), exports (ligne datée dans le futur signalée) ; contrôle indépendant ciblé des corrections de sessions et d'exports ; essai automatique de sauvegarde et de restauration porté de 67 à 108 contrôles. **Validation** (2026-12-04, AD-029) : arbitrages et corrections validés par le porteur, dérogation `--allow-different-key` comprise ; dernier correctif — la connexion en attente du code du second facteur suit la génération des accès du compte, renouvelée à chaque révocation (une migration, une colonne vide), et non plus sa date de modification. |

Tests et sécurité sont intégrés à chaque lot. Une version avec imports de fichiers peut être livrée avant la
synchronisation bancaire.

**La feuille de route principale est achevée** (2026-12-04) : ses neuf lots, du LOT-00 au LOT-08, sont
terminés, validés par le porteur et fusionnés dans `main`.

### Phase en cours : validation utilisateur de la version `1.0.0-rc.1` et refonte de l'interface

Le dernier lot de la feuille de route principale, le LOT-08, a été validé définitivement par le porteur le
2026-12-04, avec les décisions AD-026 à AD-029 : commit final `96dfbee`, PR nº 9 fusionnée dans `main`, commit
de fusion `5eb3afc`. Le projet est alors passé à l'installation et à la validation par l'utilisateur de la
version candidate `1.0.0-rc.1` (fichier `VERSION`).

Le porteur a ensuite mandaté une refonte de l'interface, par lots (« Refonte de l'interface », plus bas).
L'audit UX-00 est clos et validé définitivement le 2026-12-07 (AD-030) ; sa clôture documentaire est
fusionnée (PR nº 11). Le porteur a mandaté le même jour deux interventions à part (« Maintenance et corrections
ciblées », plus bas) : une mise à jour de sécurité de dépendances, fusionnée (PR nº 12), puis la correction
ciblée des imports, **IMPORT-01** (AD-031), validée et fusionnée le 2026-12-08 (PR nº 13, commit de fusion
`8e82b7f`) ; le porteur a confirmé sa validation définitive le 2026-12-09. Le même jour, il a mandaté le lot
UX-01 depuis `main` et confirmé son périmètre. **Le lot UX-01 est terminé** : validé par le porteur le
2026-12-10 avec six arbitrages de clôture (AD-032, `DESIGN.md` §10.1), il est fusionné dans `main` le
2026-12-11 (PR nº 14, commit de fusion `eaca48d`), après une seconde maintenance de sécurité des dépendances
verrouillées (PR nº 15, plus bas) ; les trois jobs de la CI réussissent sur `main` après la fusion. **Le
porteur a mandaté le lot UX-02 le 2026-12-11, depuis ce commit : il est réalisé (AD-033, `DESIGN.md` §10.2),
ses arbitrages de clôture sont rendus (Q1 à Q4) et ses corrections finales sont apportées dans la même PR
(C01 à C04 et C06 ; C05 est reportée à UX-03). Le lot UX-02 est terminé** : la PR nº 16 est définitivement
validée et fusionnée dans `main` le 2026-12-12 (commit de fusion `d355baf`). **Le porteur a mandaté le lot
UX-03 le 2026-12-12, depuis ce commit, avec trois arbitrages fonctionnels (Q1 à Q3) et l'autorisation de
corriger l'ordre des verrous de la catégorisation : il est réalisé (AD-034, `DESIGN.md` §10.3), ses arbitrages
de clôture sont rendus (C01 à C06) et ses corrections finales sont apportées dans la même PR. Le lot UX-03 est
terminé** : la PR nº 17 est fusionnée dans `main` le 2026-12-12 (commit de fusion `bf3b3fc`), ce qui vaut
clôture définitive du lot et validation d'AD-034, consignées à la demande du porteur dans le mandat de UX-04.
**Le porteur a mandaté le lot UX-04 le 2026-12-12, depuis ce commit : il est réalisé (AD-035, `DESIGN.md`
§10.4), corrigé selon le mandat du 2026-12-13 et fusionné dans `main` le 2026-12-13 (PR nº 19, commit de fusion
`f9188f5`, trois jobs réussis sur `main`), ce qui vaut clôture définitive du lot et validation d'AD-035,
consignées à la demande du porteur dans le mandat de UX-05.** **Le porteur a mandaté le lot UX-05 le 2026-12-13,
depuis ce commit : il est réalisé (AD-036, `DESIGN.md` §10.5), validé (AD-036 telle quelle, R-21 réécrite pour le
classement par écart) et fusionné dans `main` le 2026-12-13 (PR nº 20, commit de fusion `9fa4550`), ce qui vaut
clôture définitive du lot, consignée à la demande du porteur dans le mandat de UX-06.** **Le porteur a mandaté le
lot UX-06 le 2026-12-13, depuis ce commit : il est réalisé (AD-037, `DESIGN.md` §10.6) ; la PR est en brouillon, en attente de la revue du porteur ; il n'est pas fusionné.**
Après la fusion
de UX-03, le job `checks` de la CI a été annulé sur `main` par sa limite de 15 minutes, sans test en échec ; le
porteur a autorisé, dans une PR distincte limitée à ce réglage, de porter cette limite à 30 minutes (PR nº 18,
plus bas). Pendant cette phase :

- seuls les lots mandatés sont développés, une branche et une PR par lot ;
- aucune intervention sur l'installation de production ;
- les lots bancaires ne sont pas engagés : leur état, plus bas, est inchangé ;
- aucune étiquette, release ni image n'est publiée ; le passage de `1.0.0-rc.1` à `1.0.0` reste une décision
  du porteur ;
- le harnais et la CI ne sont pas modifiés, hors le contrôle ciblé autorisé pour UX-01 (AD-030, Q6) et la
  limite de durée du job `checks` autorisée avec UX-04 (PR nº 18) ;
- les limites résiduelles documentées sont conservées (`FINANCE.md` §5, `SECURITY.md` §3, `DESIGN.md` §9, et
  ci-dessous) ;
- l'audit et les maquettes n'ont employé que des données synthétiques et une installation d'essai isolée ;
  aucun résultat d'essai sur une installation réelle ou sur des relevés réels n'est consigné dans ce dépôt.

### Dernier lot terminé : LOT-08

Rendre SimpleBudget installable, utilisable au quotidien, maintenable, sauvegardable, restaurable, exportable
et suffisamment documenté (DF-033, DF-034, DF-016, REQ-03, REQ-24, REQ-27) : exports CSV et JSON des données
accessibles au lecteur ; sauvegarde technique complète et restauration effectivement éprouvée ; étude du canal
de durée du changement de foyer ; audit de sécurité ciblé ; stabilisation ; déploiement Docker Compose,
Portainer et reverse proxy HTTPS ; manuels utilisateur et administrateur ; préparation d'une première version
stable, sans tag, release ni image publiés. Ni refonte générale, ni fonctionnalité reportée, ni lot bancaire.

Inventaire des défauts et limites examinés au LOT-08 (audit `C-xx`, restauration réelle, parcours) :

- **bloquant** : aucun ;
- **important, corrigé** : proxies de confiance trop larges (C-01) ; cookies sans `Secure` derrière HTTPS
  (C-03) ; valeurs par défaut de développement inacceptables en production — rôle, mot de passe et port de la
  base (C-04, `compose.production.yaml`) ; absence d'en-têtes de sécurité (C-05) ; scripts de sauvegarde
  inutilisables sans les variables de la pile, sans explication ; clé `APP_KEY` différente après une
  restauration, non signalée, avec erreur 500 pour les personnes protégées par un second facteur ;
  procédure de mise à jour absente et ses pièges (manuel administrateur §11, notes de version) ; export du
  registre en temps quadratique (11 s pour 18 000 lignes, 2 s après correction) ; bascule ou retour arrière
  de restauration interrompu, qui laissait l'application arrêtée sans un mot (revue finale) ;
- **mineur, corrigé** : état d'écran forgé (C-06) ; limites documentées inexactes (C-07) ; rotation des
  journaux en production (C-09) ; contexte de construction de l'image (C-10) ; test de concurrence
  intermittent — observation corrigée, assertions inchangées (C-12) ; bannières de version, `robots.txt`
  (C-14) ; version installée illisible ; texte de confirmation erroné sur « Réactiver » en Administration ;
  export des lignes cochées sous la politique de sécurité de contenu ; coût fixe du compteur d'alertes sur
  chaque page d'un gros registre ; une requête par part corrigée sur la page du foyer ; en-têtes de
  sécurité absents des réponses « requête trop grosse » et « maintenance » ; contrôle de la clé qui arrêtait
  la restauration sur un échec de lecture ; relance de l'application annoncée sans être vérifiée ; précisions
  des manuels et de `EXPORTS.md` demandées par les revues finales ;
- **mineur, documenté** (`SECURITY.md` §3) : verrou de Livewire par adresse (C-02) ; hôte de la requête non
  contrôlé (C-13) ; forgeries qui répondent encore par une erreur du serveur ; bases remplacées qui
  s'accumulent ; échec de sauvegarde sans alerte ; parcours qui restent lents sur de gros volumes — export
  complet, import de 5 000 lignes, détection des charges récurrentes, changement de foyer (manuel
  administrateur §12) ; nature exportée valable pour l'ensemble des comptes du lecteur, envoi d'un export
  interrompu (`EXPORTS.md`) ;
- **corrigé à la clôture, à la demande du porteur** (2026-12-04, AD-028) : « rester connecté » limité à
  30 jours, refusé par le serveur au-delà et sans effet pour un compte protégé par un second facteur ;
  sessions et « rester connecté » révoqués à la désactivation d'un compte, à sa réactivation, au mot de
  passe posé par un administrateur et à la confirmation d'un second facteur, connexion en attente du code
  comprise (C-08) ; bascule de restauration refusée quand la clé `APP_KEY` est constatée différente de
  celle de la sauvegarde, clé « différente » distinguée de « non vérifiable », dérogation explicite pour
  les essais isolés ; verrou contre deux restaurations simultanées sur une même installation ; archive
  déchiffrée laissée par un arrêt brutal supprimée par la commande suivante, récupération documentée ;
  ligne datée dans le futur signalée dans les exports CSV et JSON (R-28) ;
- **validé par le porteur, avec un dernier correctif** (2026-12-04, AD-029) : les onze arbitrages et les
  corrections ci-dessus ; la dérogation `--allow-different-key`, y compris en dernier recours quand la clé
  `APP_KEY` d'origine est définitivement perdue ; connexion en attente du code du second facteur comparée
  à la génération des accès du compte — identifiant aléatoire persistant, renouvelé à chaque révocation
  (une colonne ajoutée aux utilisateurs, vide) — et non plus à sa date de modification : le cas d'une
  désactivation suivie d'une réactivation dans la même seconde est fermé ;
- **validé définitivement par le porteur** (2026-12-04) : le LOT-08, le commit `96dfbee`, les décisions
  AD-026 à AD-029 et les choix de réalisation du dernier correctif — empreinte de la connexion en attente
  réunissant la génération des accès, le mot de passe et le second facteur attendu ; PR nº 9 fusionnée dans
  `main` (commit de fusion `5eb3afc`) ; limites résiduelles documentées conservées ;
- **arbitré par le porteur à la clôture** (2026-12-04, AD-028) : canal de durée du changement de foyer —
  optimisation et atomicité conservées, risque résiduel documenté accepté ; foyers vidés avant la règle de
  fermeture (C-11) — reportés, sans modification automatique des données ; index des paiements des charges
  récurrentes et réglage `jit = off` de PostgreSQL — non retenus ; publication d'une image (GHCR) —
  reportée après la fusion ; protection de la branche `main` — configurée séparément par le porteur ;
  `1.0.0-rc.1` — validée comme version candidate ; information du manuel utilisateur sur les pouvoirs
  indirects de l'administrateur applicatif — conservée ; faux positifs du garde du harnais — corrections
  reportées ; AD-026 et AD-027 — validées sous réserve des corrections ci-dessus ;
- **reste reporté, non demandé** : fermeture des sessions des autres appareils à une déconnexion
  volontaire et seconde limite de tentatives par identifiant (C-08) ; passage de la version candidate à
  `1.0.0`, sur décision du porteur.

Limites du LOT-07, validées à sa clôture (AD-025 ; `FINANCE.md` §5, `SECURITY.md` §3) : la durée d'un
changement de foyer est un canal indirect de divulgation d'un ordre de grandeur du nombre de transactions
privées à reclasser, accepté provisoirement, réduit au LOT-08 et non supprimé (AD-027) ; un compte dont le solde est inconnu rend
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

## Maintenance et corrections ciblées

Interventions mandatées à part par le porteur, hors des lots, le 2026-12-07 puis le 2026-12-10 : une branche
et une PR chacune, fusion par le porteur.

| Intervention | Contenu | Statut | Notes |
|---|---|---|---|
| Maintenance de sécurité des dépendances | `composer.lock` seul : `web-auth/webauthn-lib` 5.3.18, `spomky-labs/pki-framework` 1.6.4, `spomky-labs/cbor-php` 3.5.0, pour les avis de sécurité signalés par `composer audit`. | terminé, fusionné le 2026-12-07 | PR nº 12, fusion `f42d1f9`. `composer.json` inchangé, aucune autre dépendance mise à jour, aucun code applicatif modifié, aucune exception d'audit ; `composer audit --locked` sans avis. Limite : aucun test n'exerce WebAuthn, qui n'est pas activé dans l'application. |
| Maintenance de sécurité des dépendances, seconde intervention | `composer.lock` seul : `nesbot/carbon` 3.15.2, `laravel/framework` 13.46.0, `guzzlehttp/guzzle` 8.6.5, `guzzlehttp/psr7` 3.6.1, pour les avis de sécurité signalés par `composer audit` le 2026-12-10. | terminé, fusionné le 2026-12-11 | PR nº 15, fusion `fb6f413`, mandatée le 2026-12-10 quand l'audit de la CI a refusé une PR qui ne touchait pas aux dépendances. `composer.json` inchangé, aucune autre dépendance mise à jour, aucun code applicatif modifié, ni harnais ni CI, aucune exception d'audit. Après la mise à jour, l'audit a encore signalé deux avis pendant quelques heures, pour une version que les avis publiés par GitHub ne visaient pas ; l'écart, signalé en amont par d'autres, a disparu de la base des avis le soir même : aucun avis n'a été ignoré ni contourné, et `composer audit --locked` n'en signale plus. Vérifié par `make ci` et par les trois jobs de la CI, avant et après la fusion. |
| IMPORT-01 | Correction du défaut constaté pendant UX-00 (`FINANCE.md` §5) : le séparateur de milliers d'un CSV est proposé d'après tous les montants du fichier quand ils ne laissent aucun doute, demandé sinon, et les profils enregistrés ne sont pas réécrits ; la prévisualisation annonce les lignes invalides (nombre, motifs, accès direct, retour aux réglages, totaux dits hors lignes invalides), à part des lignes ignorées et des doublons ; un import partiel exige une acceptation explicite, donnée sur la prévisualisation affichée ; un relevé sans ligne valide ne se confirme pas ; le rapport et l'historique comptent à part cinq résultats — créées, rapprochées, doublons certains, ignorées, invalides ; un relevé OFX sans opération se confirme s'il donne un solde daté, et est refusé à la lecture sinon. | terminé — choix et arbitrages validés par le porteur le 2026-12-08, correctif (d) et (g) fait à sa demande ; PR nº 13 fusionnée dans `main` le 2026-12-08, commit de fusion `8e82b7f` ; validation définitive confirmée par le porteur le 2026-12-09, les trois derniers choix de réalisation compris | Décision AD-031 ; règles R-14, R-16 et R-28 précisées, R-15 inchangée. Ni migration, ni changement du modèle de données, du rapprochement, de l'annulation ou de l'import des échéanciers de crédit ; ni harnais ni CI. Défaut reproduit sur le relevé synthétique de 40 lignes avant correction (38 lignes importées sans avertissement, solde inférieur de 890,00 €), puis lu en entier après validation des séparateurs proposés. Vérifié par les tests (`InvalidLinesTest`, `CsvSnifferTest`, `CsvReaderTest`, `ImportEngineTest`, `ImportPagesTest`, `FutureDatedLinesTest`), par un parcours en navigateur hors dépôt sur une base jetable, et par une revue indépendante (lecture financière ; parcours, confidentialité et tests) dont les constats sont corrigés dans le lot. La marque de la prévisualisation change désormais à chaque lecture du fichier. Arbitrages rendus par le porteur le 2026-12-08 : AD-031, (a) à (g) ; le correctif qui en découle — cinq résultats distingués d'après les résultats déjà enregistrés, relevé sans opération ni solde daté refusé — est couvert par des tests de régression et n'a pas fait l'objet d'une nouvelle revue générale, à la demande du porteur. Aucun essai sur un relevé réel. |
| Délai du job `checks` de la CI | `.github/workflows/ci.yml`, job `checks` seul : `timeout-minutes` de 15 à 30, avec sa justification en commentaire. Aucun autre changement de CI ni du harnais ; aucun test retiré, désactivé ou allégé. | PR nº 18 fusionnée par le porteur dans `main` (`4d6dd5f`), trois jobs réussis sur `main` (`checks` en 12 min 28 s, audit des dépendances compris) ; `main` intégré ensuite dans la branche de UX-04 par une fusion normale | Autorisée par le porteur dans le mandat de UX-04 (§2), le 2026-12-12 : la suite prend 13 à 14 minutes et `checks` a été annulé par la limite de 15 minutes sur la PR nº 17 puis sur `main` après sa fusion (`bf3b3fc`), sans aucun test en échec. L'étude de la durée de la suite est reportée à UX-08. |

## Refonte de l'interface (lots UX)

Mandat du porteur ; arbitrages définitifs du 2026-12-07 (AD-030). Référence commune des lots : `DESIGN.md`
(structure, principes des écrans, design system, maquettes, critères de réception, vérification, limites).
Chaque lot livre des écrans utilisables et laisse l'application entièrement fonctionnelle. Aucun ne modifie
une règle financière, le modèle de données, une migration, une permission ou une adresse. L'ordre suit la
fréquence d'usage : navigation, registre et catégorisation avant l'accueil.

| Lot | Contenu | Fini quand | Statut |
|---|---|---|---|
| UX-00 | Audit de l'interface de la `1.0.0-rc.1` sur une installation isolée et un jeu synthétique (25 écrans à trois tailles, douze tâches mesurées, accessibilité) ; étude de l'ergonomie de Firefly III et d'Actual Budget et du skill UI UX Pro Max, hors dépôt (`UPSTREAM.md` §12) ; design system ; maquettes ; feuille de route ; objectifs mesurables. Aucune ligne de code applicatif modifiée. | Arbitrages rendus et consignés : `DESIGN.md`, `design/`, AD-030. | terminé — validé définitivement par le porteur le 2026-12-07 |
| UX-01 | Fondations : design system CSS commun (feuille de style à jetons) ; nouvelle structure générale de l'application (menu latéral, barre du bas sur tablette et téléphone) ; navigation responsive regroupée ; composants Blade de base (bouton, carte, champ, tableau, pastille, message) ; accessibilité, focus et navigation au clavier ; pages d'erreur en français ; messages de résultat visibles à proximité des actions ; contrôle ciblé du harnais (AD-030, Q6). Avec la navigation viennent deux lectures nouvelles, chacune avec son test négatif : la liste « Mes comptes » (noms seuls) et le compteur d'opérations à catégoriser du menu. « Virements » garde un accès visible tant que son onglet n'existe pas (UX-02). Toutes les routes, les permissions et les fonctionnalités sont préservées ; le contenu métier du registre, de l'accueil et des autres écrans n'est pas encore refondu. | Tous les écrans s'affichent dans la nouvelle structure aux trois tailles, sans défilement horizontal, et les contrôles automatiques d'accessibilité ne signalent plus de défaut de structure. Résultats, captures, mesures avant et après et limites sont présentés au porteur. | terminé — réalisé le 2026-12-08, complété le 2026-12-09 d'après le mandat du porteur (tableaux en pile avec le nom de leurs colonnes sur téléphone, avertissements d'IMPORT-01 dans le design system, contrôle de ce que les pages affichent), **validé par le porteur le 2026-12-10**, fusionné dans `main` le 2026-12-11 (PR nº 14, commit de fusion `eaca48d`) — tous les écrans dans la nouvelle structure aux trois tailles ; aucun débordement horizontal sur quinze écrans à dix-sept largeurs ; aucune page signalée par axe-core sur 75 (8 avant) ; les quatorze parcours de l'audit aboutissent aux trois tailles ; aucun montant, pourcentage ni date perdu sur 46 pages lues aux trois tailles, 45 routes inchangées ; six critères de réception sur huit atteints sans réserve, un atteint selon une lecture validée par le porteur (arrêts de tabulation), un en écart déclaré et accepté provisoirement (cibles dans les lignes de tableau, à traiter en UX-02 et UX-07) ; sur téléphone, les pages retrouvent à peu près leur longueur d'avant le lot : `DESIGN.md` §10.1. Choix du lot validés et six arbitrages de clôture rendus (AD-032, 14) : sept dérogations du contrôle du harnais explicitement autorisées, sans autre extension ; tableaux en pile sur téléphone ; cibles acceptées provisoirement, objectifs conservés ; messages de résultat en haut de la fenêtre ; lecture du lien d'évitement ; `popover` et navigateurs annoncés. Limites résiduelles validées sans être des objectifs abandonnés. Revue indépendante en trois passes, constats traités dans le lot. Vérifié dans Chromium seul, sur données synthétiques. |
| UX-02 | Registre des opérations : lignes sur une seule hauteur ; saisie repliée derrière un bouton, avec un champ de catégorie ; nombre d'opérations en tête (nouveaux totaux reportés) ; recherche, période et filtres en pastilles ; menu d'actions par ligne ; barre de sélection ; détail de ligne avec le libellé bancaire complet ; liste sur deux lignes sur téléphone ; onglets (toutes, à catégoriser, virements à confirmer, charges fixes, datées dans le futur). Repris de UX-01 (AD-032, A2 et A3) : cibles interactives des lignes du registre portées aux objectifs initiaux ; longueur de la page réduite sur téléphone. | Retrouver une opération par son libellé ou son montant demande une saisie et aucun défilement. | terminé — réalisé le 2026-12-11, depuis `main` (`eaca48d`) : choix du lot en AD-033, mesures et écarts en `DESIGN.md` §10.2 ; **arbitrages du porteur rendus le 2026-12-11** (Q1 à Q4) ; corrections finales C01 à C04 et C06 apportées et contre-relues, C05 reportée à UX-03 ; **définitivement validé et fusionné dans `main` le 2026-12-12** (PR nº 16, commit de fusion `d355baf`) |
| UX-03 | Catégorisation : catégorie modifiable depuis la ligne, avec recherche ; file « À catégoriser » regroupée par libellé ; écran des catégories réorganisé. R-18 conservée intégralement : conséquences annoncées avant la validation, résultat affiché sur place. Repris de UX-02 (C05) : le message « N autre(s) opération(s) ont suivi » de la catégorisation d'une ligne ou d'une sélection, qui compte aussi les opérations reclassées sans prendre la catégorie, est corrigé d'après les trois cas de l'annonce de la saisie (AD-033, 3). | Classer une opération demande deux gestes, et un mois d'opérations non classées se traite libellé par libellé. | réalisé le 2026-12-12, depuis `main` (`d355baf`), sur mandat du porteur du même jour : arbitrages Q1 à Q3 (N choix manuels ; montant par groupe ; provenance de la suggestion sans décompte), message de la catégorie apprise de l'autre genre, ordre des verrous de la catégorisation corrigé ; choix du lot en AD-034, mesures, coûts, écarts et limites en `DESIGN.md` §10.3 ; arbitrages rendus après la PR le 2026-12-12 (C01 à C06) et corrections finales dans la même PR — avertissements R-19 sur les trois parcours de catégorisation, catégories archivées gardées au retour aux règles, écarts de gestes acceptés sans que les objectifs soient dits atteints (AD-034, 12 et 13) ; terminé : PR nº 17 fusionnée dans `main` le 2026-12-12 (commit de fusion `bf3b3fc`), clôture définitive et validation d'AD-034 consignées avec le mandat de UX-04 |
| UX-04 | Accueil : cinq indicateurs prioritaires en tête, leurs écarts pour une période terminée, liste « À traiter », graphique des douze mois à deux séries, catégories classées, comptes, bande de suivis. Définitions derrière une aide, mentions obligatoires toujours visibles ; noms, définitions et liens des indicateurs inchangés (DF-021, R-20). | La réponse à « où en suis-je ce mois-ci ? » tient dans le premier écran, y compris sur téléphone. | réalisé le 2026-12-12, depuis `main` (`bf3b3fc`), sur mandat du porteur du même jour : choix du lot en AD-035 ; mesures avant et après, comparaison financière, écarts et limites en `DESIGN.md` §10.4 — cinq indicateurs dans le premier écran sur ordinateur et tablette, pas sur téléphone (écart documenté) ; PR nº 19 **fusionnée** le 2026-12-13 (`f9188f5`) : clôture définitive et validation d'AD-035 ; `main` intégré après la fusion de la PR nº 18 (limite du job `checks` à 30 minutes) ; AD-035 validée par le porteur le 2026-12-13 sous réserve des corrections finales, réalisées : compteurs « À traiter » sur tous les comptes visibles et R-20 précisée (C01), écart en euros sur l'accueil (C02), écarts de densité sur téléphone acceptés (C03) |
| UX-05 | Analyses et comparaisons : bascule mois ou année ; choix de la période comparée et du mode « à date égale » par boutons ; tableau des écarts en euros et en pourcentage, trié par écart ; lien de chaque montant vers ses opérations. R-21 inchangée (AD-030, Q8). Inscrit par le porteur avec les corrections finales de UX-04 (2026-12-13) : harmoniser les analyses annuelles avec les états du graphique de l'accueil — aucune donnée, données partielles, mois à venir, absence de données distincte d'un zéro réel (AD-035, 5). | Comparer un mois au précédent ou à l'an passé se fait sans calcul mental ni changement d'écran. | réalisé le 2026-12-13, depuis `main` (`f9188f5`), sur mandat du porteur du même jour : choix du lot en AD-036 ; mesures avant et après, comparaison des chiffres, écarts et limites en `DESIGN.md` §10.5 — parcours principal à 2 gestes et 0,70 écran sur ordinateur, 2,40 sur téléphone (objectif atteint) ; séquence complète à 5 gestes (objectif : 4) et 7,5 écrans sur téléphone (écart documenté) ; mois sans donnée ou à venir distingués d'un zéro réel (AD-035, 5) ; AD-036 validée par le porteur le 2026-12-13 telle quelle, R-21 réécrite pour le classement par écart ; terminé : PR nº 20 **fusionnée** dans `main` le 2026-12-13 (commit de fusion `9fa4550`), ce qui vaut clôture définitive du lot, consignée à la demande du porteur dans le mandat de UX-06 |
| UX-06 | Imports : parcours en étapes visibles (fichier, colonnes, vérification, rapport) ; résumé chiffré avant confirmation ; lignes douteuses isolées, une décision par ligne ; derniers réglages du compte repris ; reprise d'un import interrompu depuis l'accueil. Le moteur d'import n'est pas modifié. L'avertissement sur les lignes invalides, l'acceptation explicite d'un import partiel, la proposition du séparateur de milliers et le décompte des cinq résultats existent depuis IMPORT-01 (AD-031) : UX-06 les conserve, textes et règles compris, et ne change que leur présentation. | Un relevé habituel s'importe sans lire d'aide, et rien n'est enregistré avant la confirmation. | réalisé le 2026-12-13, depuis `main` (`9fa4550`), sur mandat du porteur du même jour : choix du lot en AD-037 (prise en autonomie, lecture directe des réglages repris choisie par le porteur, soumise au porteur avec la PR) ; mesures avant et après, écarts et limites en `DESIGN.md` §10.6 — relevé suivant d'un compte déjà utilisé : 5 gestes et 0 écran sur ordinateur (objectif atteint), 6 gestes sur tablette et téléphone (le geste de plus ouvre le menu « Plus », écart documenté), 0,75 écran sur téléphone ; reprise d'un brouillon : 3 gestes ; PR en brouillon, en attente de la revue du porteur ; carte de décision en attente sur la reprise de la déclaration d'identifiant unique |
| UX-07 | Écrans de suivi et d'organisation — charges et abonnements, alertes, santé, crédits, patrimoine, foyer, comptes, exports, sécurité, administration : mêmes composants, formulaires repliés, densité réduite, ce qui attend une décision en tête de chaque écran. Repris de UX-01 (AD-032, A2 et A3) : cibles interactives des lignes de tableau de ces écrans portées aux objectifs initiaux ; longueur des pages réduite sur téléphone. | Plus aucun écran n'utilise l'ancienne feuille de style. | à faire |
| UX-08 | Finitions et validation : passe complète d'accessibilité (WCAG 2.2, niveau AA) ; vérification sur téléphone et tablette réels ; essais dans Safari et Firefox et vérification de l'accessibilité avec un lecteur d'écran (AD-032, A6) ; textes et états vides ; mise à jour des manuels ; essais par les utilisateurs ; nouvelle mesure des tâches de l'audit ; décision sur l'entrée des essais en navigateur dans le dépôt et la CI ; étude et stabilisation du test `LedgerOracleTest::test_a_random_register_adds_up_like_a_plain_reading_of_its_rows`, dont le nombre d'assertions varie d'une exécution à l'autre (arbitrage du 2026-12-12, C06 ; éléments reportés) ; inscrits par le porteur avec le mandat de UX-04 (2026-12-12) : étude des doubles versions d'historique, harmonisation des formulations R-19, étude de la stabilité de `LedgerOracleTest`, étude de la durée de la suite de tests ; inscrit avec les corrections finales de UX-04 (2026-12-13, C03) : étude de la réduction de l'emprise de l'avis « Actions récentes vous concernant » (DF-023) sur l'accueil, sans retirer d'information obligatoire ni changer les règles de confidentialité. | Les tâches mesurées sont refaites, et chaque objectif chiffré est dit atteint ou manqué. | à faire |

Règles communes aux lots UX (`DESIGN.md` §1 et §8) : une branche, une PR et une revue indépendante
proportionnée par lot ; `make ci` puis les trois jobs de la CI GitHub après chaque push ; aucun force-push,
aucune fusion par l'assistant ; les tests qui vérifient un texte affiché sont mis à jour avec l'écran, jamais
affaiblis, et les attendus financiers ne bougent pas ; toute lecture de données financières à un endroit
nouveau arrive avec son test négatif de confidentialité ; les écrans sont vérifiés à 1440 × 900, 820 × 1180
et 390 × 844, et mesurés avant et après sur le même jeu synthétique. Les critères de réception sont les
objectifs mesurables de `DESIGN.md` §7 : tout écart est signalé explicitement.

Clôture de UX-01 (AD-032, 14) : la réduction de la longueur des pages sur téléphone est traitée dans le lot
de chaque écran, de UX-02 à UX-07 ; les objectifs de `DESIGN.md` §7 restent ceux du départ, et les limites
résiduelles du lot ne sont pas des objectifs abandonnés.

Réalisation de UX-02 (AD-033, `DESIGN.md` §10.2) : les objectifs de densité du registre et de taille de ses
cibles sont atteints aux trois tailles, et les reprises de UX-01 (AD-032, A2 et A3) sont refermées pour le
registre. Deux écarts sur téléphone sont rapportés : la première saisie d'une session à plusieurs comptes
coûte six gestes au lieu de quatre, et retrouver puis recatégoriser une opération quatre au lieu de trois
(cible partagée avec UX-03). Le détail d'une ligne ne porte pas de note : une opération n'a pas ce champ, et
le créer demanderait une migration.

Clôture de UX-02 (AD-033, arbitrages du porteur du 2026-12-11) : l'annonce de R-18 à la saisie est validée
et distingue trois cas (Q1) ; les catégories de l'autre genre restent disponibles, avec un avertissement
vérifié par le serveur (Q2) ; le compte habituel n'est retenu que pendant la session, et l'écart de six
gestes est accepté (Q3) ; l'absence de note et les autres écarts documentés sont acceptés, sans que les
objectifs de `DESIGN.md` §7 soient abandonnés (Q4). Des six corrections demandées, cinq sont apportées dans
la même PR (C01 à C04, et la vérification de concurrence C06) ; la sixième, la correction du message « ont
suivi » de la catégorisation d'une ligne ou d'une sélection, défaut antérieur au lot, connu et accepté
provisoirement, est **reportée explicitement à UX-03** (C05). La PR nº 16 est définitivement validée et
fusionnée le 2026-12-12 (commit de fusion `d355baf`).

Mandat de UX-03 (porteur, 2026-12-12) et derniers arbitrages : toutes les opérations explicitement
sélectionnées et classées deviennent des choix manuels — « Classer les N opérations » constitue N choix
manuels, les autres opérations suivant selon R-18 (Q1) ; chaque groupe de la file présente son libellé, son
sens, son nombre d'opérations, son montant total, ses dates, ses comptes et le choix de catégorie, les
montants étant calculés en centimes entiers sur les seules opérations visibles du groupe — le montant par
groupe est autorisé, les nouveaux totaux du registre et de sa sélection restent reportés (Q2) ; une
suggestion présente sa provenance, sans décompte des opérations qui y ont contribué, sans nouvel algorithme
(Q3). La catégorisation automatique de l'autre genre reste sans confirmation ni avertissement préalable :
c'est le message d'après l'enregistrement qui nomme la catégorie apprise et la nature réelle de l'opération.
Le traitement de l'ordre des verrous du moteur de catégorisation est autorisé, pour cette seule correction.
L'incident du garde rencontré pendant UX-02 est consigné définitivement (`DESIGN.md` §10.2) ; la correction
du faux positif reste reportée. Réalisation : AD-034 et `DESIGN.md` §10.3. Ni UX-04 ni les lots bancaires ne
sont commencés.

Arbitrages rendus après la PR de UX-03 (porteur, 2026-12-12) : l'avertissement R-19 validé dans UX-02 est
étendu à la catégorisation d'une ligne, de lignes cochées et d'un groupe de la file, annoncé avant la
validation et vérifié par le serveur, sans avertissement global sur une sélection de sens différents (C01) ;
les catégories archivées sont préservées selon R-17 et R-18 — rendre aux règles une opération qu'elles
classaient déjà ne lui retire pas sa catégorie archivée, le retrait explicite d'un choix manuel restant
possible et annoncé (C02) ; les deux écarts de gestes mesurés sont acceptés, les objectifs initiaux restant
dans la documentation sans être dits atteints (C03) ; l'ordre commun des verrous est validé, ses limites
résiduelles acceptées, la garde de 250 ms conservée (C04) ; l'incident du harnais est consigné
définitivement, sans modification du garde ni du harnais, le traitement du faux positif restant reporté
(C05) ; l'étude du test au nombre d'assertions variable est inscrite dans UX-08, sans le modifier dans UX-03
(C06). Aucune règle financière validée n'est modifiée. Réalisation : AD-034 (12, 13) et `DESIGN.md` §10.3, «
Corrections finales ».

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
| `make test-finance`, `make test-import`, `make test-security` | selon le besoin | `make test` suffit tant que la suite s'exécute en quelques secondes. |
| Playwright dans le dépôt et la CI (parcours critiques) | décision à UX-08 | Les parcours des LOT-02 et LOT-03 ont été vérifiés dans un navigateur par un script hors dépôt (au LOT-03, il a révélé un conflit de nom avec une fonction de Livewire que les tests côté serveur ne voient pas) ; les tests Livewire couvrent les mêmes actions côté serveur. Une suite intégrée demanderait Node et un job de CI de plus. Pendant la refonte de l'interface, les essais en navigateur restent des scripts hors dépôt, rejoués et rapportés à chaque lot ; leur entrée dans le dépôt et la CI se décide en UX-08 (AD-030, Q6). |
| Rapprochement d'une dépense de santé privée avec un remboursement reçu sur un compte joint | selon le besoin | Reporté par le porteur (AD-022) : l'imputation privée d'un remboursement commun serait révélée par le contrôle du montant encore disponible. |
| Quotes-parts individuelles de propriété des biens, comptes et dettes communs | selon le besoin | Reporté par le porteur (AD-024, C) : le patrimoine se lit en privé, en commun ou en accessible ; la clé de répartition des dépenses ne dit rien de la propriété. |
| Dépense commune payée depuis un compte privé | selon le besoin | Reporté par le porteur (AD-024, D6) : aucune transaction privée n'est partagée, ni d'office ni volontairement ; seules les lignes des comptes joints se répartissent. |
| Rattachement manuel d'un nouveau tarif à une récurrence existante | selon le besoin | Reporté par le porteur à la clôture du LOT-05 (AD-021, A2) : une récurrence distinguée par son montant ne suit pas un changement de prix ; le nouveau montant est proposé comme une récurrence à confirmer. À ajouter si les essais sur des relevés réels le demandent. |
| Protection de branche GitHub, propriétaires de code | à configurer par le porteur | Réglage du dépôt distant, que le porteur configure séparément (AD-028, 5) ; non couvert par les autorisations données. |
| Essai de sauvegarde et de restauration dans le `Makefile` ou la CI (`make backup-test`) | selon le besoin | `docker/backup-restore-test.sh` se lance directement : il construit deux installations Docker et dure plusieurs minutes ; le `Makefile` et la CI ne sont pas modifiés au LOT-08 (AD-027). |
| Publication d'une image (GHCR) et installation sans construction | après la fusion du LOT-08 | Reportée par le porteur après la fusion (AD-028, 4). Aucune image n'est publiée (AD-026) : chaque installation construit la sienne. Publier demande un choix de registre, de visibilité, d'étiquettes et de signature. |
| Suppression du canal de durée du changement de foyer | non retenue | Le porteur conserve l'optimisation et l'atomicité et accepte le risque résiduel documenté (AD-028, 1). Supprimer le canal demanderait de modifier R-17, R-33 et AD-018 (AD-027, 6) ; il est réduit, pas supprimé. |
| Reprise des foyers vidés avant la règle de fermeture | reporté par le porteur | Reportée à la clôture du LOT-08 (AD-028, 3) : aucune modification automatique des données. Une reprise par le journal administratif reste possible ; elle écrirait dans des foyers existants (AD-027, 7). |
| Fermeture des sessions des autres appareils à la déconnexion volontaire, liste des sessions ouvertes, seconde limite de tentatives par identifiant | selon le besoin | Non demandées à la clôture du LOT-08, qui a limité « rester connecté » et ajouté les révocations sans gestionnaire de sessions (AD-028, correction 1 ; AD-027, 8). |
| Index des paiements des charges récurrentes ; réglage `jit = off` de PostgreSQL | non retenus | Écartés par le porteur à la clôture du LOT-08 (AD-028, 8). Mesurés et non appliqués : l'index accélère la page des charges au-delà de 30 000 opérations mais allonge le changement de foyer ; `jit = off` accélère les pages profondes du registre (AD-027, 12). |
| Corrections des faux positifs du garde du harnais | reporté par le porteur | Reportées à la clôture du LOT-08 (AD-028, 10) : la règle qui protège le dossier des données réelles refuse quelques commandes inoffensives (texte contenant une mention entre crochets suivie d'astérisques, ou le nom de la règle). Aucun refus n'a été contourné ; le harnais n'est pas modifié. Un autre faux positif a été rencontré pendant UX-02, sur la règle qui réserve au porteur les commandes de base de données forcées ou visant la production : elle lit le texte entier de la commande, et refuse une commande de test inoffensive dont le texte réunit le nom de l'outil de commande de Laravel, un accès à la base écrit en PHP et le mot « production » dans un commentaire. Faits, commandes et limites : `DESIGN.md` §10.2 (« Incident du harnais »), consignés définitivement à la clôture de UX-02. La règle n'est pas modifiée ; le porteur a confirmé le 2026-12-12 que la correction du faux positif reste reportée, et qu'une commande refusée n'est pas reformulée pour obtenir son exécution. Un refus du même ordre (règle du dossier des données réelles, sur un filtre de texte) a été rencontré pendant UX-03 : le filtre refusé n'a pas été soumis de nouveau, mais la même sonde de mesure a été relancée sans lui avant que le refus soit signalé ; le porteur a rappelé le 2026-12-12 qu'un faux positif n'autorise pas à contourner le garde. Faits et règle suivie depuis : `DESIGN.md` §10.3 (« Harnais »). |
| Alerte en cas d'échec d'une sauvegarde, purge des bases remplacées par une restauration | selon le besoin | À la charge de l'hôte et de l'administrateur du serveur (manuel administrateur §9, §10) ; aucun service n'est ajouté. |
| Essais sur une installation réelle et sur des relevés réels | phase ouverte par le porteur le 2026-12-04 | Objet de la phase d'installation et de validation utilisateur de la `1.0.0-rc.1`, ouverte après la fusion du LOT-08. Aucun résultat d'essai sur une installation réelle ou sur des relevés réels n'est consigné dans ce dépôt : la version reste candidate. |
| Import d'un échéancier de crédit : proposition du séparateur de milliers, espace fine | selon le besoin | Laissé inchangé par IMPORT-01, comme demandé — choix validé par le porteur le 2026-12-08 (AD-031, b) : le séparateur de milliers d'un échéancier n'est pas proposé d'après le fichier, et l'espace fine n'y est pas lue. Le défaut des relevés n'y a pas été reproduit. L'aligner modifierait R-31 et ses tests. |
| Autres séparateurs de milliers (apostrophe typographique, autres espaces) ; proposition des dates et des colonnes d'après le fichier entier | selon le besoin | Non demandés et non réalisés par IMPORT-01 — choix validés par le porteur le 2026-12-08 (AD-031, c et e) : aucun relevé d'essai ne les réclame. Une écriture non prise en charge rend la ligne invalide, annoncée avant la confirmation : rien n'est importé de travers. |
| Éléments montrés par les maquettes hors des neuf ajouts validés | à arbitrer par le porteur avant le lot concerné | Moyenne mensuelle et mois le plus dépensier, plus forte hausse et plus forte baisse, catégorie proposée à l'import, montant des opérations à catégoriser et ancienneté des remboursements sur l'accueil, nombre d'opérations à l'appui d'une suggestion, somme par libellé de la file, compteur « Santé » du menu : non validés, non réalisés sans arbitrage (`DESIGN.md` §6). Arbitrés par le porteur le 2026-12-12 pour UX-03 : la somme par groupe de la file est autorisée (Q2) ; le nombre d'opérations à l'appui d'une suggestion n'est pas affiché (Q3) ; « Classer les N » fait N choix manuels (Q1). Les autres éléments restent à arbitrer avant leur lot. |
| Tableau annuel des catégories, mois par mois | après UX-08, selon le besoin | Reporté par le porteur (AD-030, Q3, ajout 6) : un agrégat nouveau, douze fois plus large que la répartition actuelle, à présenter autrement sur téléphone ; aucun retour d'usage ne le demande encore. |
| Totaux du registre et de la sélection | selon le besoin | Reportés par le porteur (AD-030, Q3, ajout 9) : seul le nombre d'opérations trouvées remonte en tête de liste. Un total serait un chiffre nouveau, dont la définition reste à valider. |
| Thème sombre | après UX-08, selon le besoin | Reporté par le porteur (AD-030, Q4) : les jetons du design system le rendent possible ; il double la vérification de chaque écran. |
| Comparaison « à date égale » par défaut pour une période en cours | non retenue | Le porteur conserve R-21 (AD-030, Q8, option A) : périodes entières par défaut, « à date égale » à un geste. La proposer par défaut modifierait R-21, AD-020, une valeur par défaut, des tests et le manuel ; possible plus tard, sur retours d'usage. |
| Skill UI UX Pro Max dans le dépôt ou dans le harnais | non retenu | Employé hors dépôt, à une version épinglée (AD-030, Q7 ; `UPSTREAM.md` §12) : aucun skill n'est ajouté (`CLAUDE.md`, « pas de nouveau skill sans difficulté réelle »). |
| Contrôle des textes affirmés absents étendu aux autres formes d'affirmation | selon le besoin | Le contrôle autorisé pour UX-01 (AD-030, Q6) lit les `assertDontSee` ; il ne lit ni `assertStringNotContainsString` ni les fonctions d'appui du projet. Extension non proposée pour l'instant. |
| Renvoi vers `docs/DESIGN.md` dans la liste « Où trouver quoi » de `CLAUDE.md` | à autoriser par le porteur | Une ligne à ajouter aux instructions permanentes pour que chaque session trouve la référence des lots UX. Non faite dans la clôture documentaire de UX-00 : les instructions permanentes ne sont pas modifiées sans accord. |
| Ordre des verrous de la catégorisation (R-18) entre deux membres | traité dans UX-03 (AD-034) | Constaté pendant la vérification de concurrence de UX-02 (C06) ; correction autorisée par le porteur le 2026-12-12. Cause commune : le moteur touchait le compte entre deux séries d'écritures sur les lignes d'un libellé, quand les autres parcours prenaient les lignes puis le compte, ou l'inverse. Désormais tout ce qu'un classement peut écrire est tenu d'abord, dans un seul ordre : les lignes du libellé par identifiant, puis les comptes par identifiant. Mesures avant et après, coût et **limites résiduelles** (annulation d'un import, rapprochement d'un remboursement, deux lignes d'un virement, ligne arrivée après la prise des verrous) : `DESIGN.md` §10.3. L'absence d'interblocage pendant les essais n'est pas une garantie générale ; le garde-fou de 250 ms est conservé. |
| Avertissement avant validation pour une opération saisie sans catégorie qui apprend une catégorie de l'autre genre | arbitré par le porteur le 2026-12-12 : non retenu | Ni confirmation ni avertissement préalable pour une catégorie apprise (mandat de UX-03, 5). Le message d'après l'enregistrement nomme désormais la catégorie apprise, sa provenance et la nature réelle de l'opération (AD-034). Les avertissements des catégories explicitement choisies sont inchangés. |
| Message de résultat d'un choix rendu aux règles : ce que les règles donnent alors à l'opération elle-même | selon le besoin | Constaté pendant UX-03 : le message « Catégorie rendue aux règles automatiques » dit ce que deviennent les autres opérations du libellé, pas la catégorie que les règles redonnent aussitôt à l'opération rendue ; la ligne la montre, avec sa mention « auto ». |
| Dire comment compteront les opérations classées, depuis une ligne ou depuis la file, sous une catégorie de l'autre genre | arbitré par le porteur le 2026-12-12, traité dans UX-03 (AD-034, 12) | Question de la revue financière de UX-03 : la saisie avertissait avant la validation quand la catégorie choisie est de l'autre genre (R-19, Q2 de UX-02), pas le choix de la catégorie d'une ligne, de lignes cochées ou d'un groupe de la file. Arbitrage C01 : l'avertissement est étendu à ces trois parcours, avant la validation, un nombre par conséquence, vérifié par le serveur ; le résultat reprend les mêmes phrases (`DESIGN.md` §10.3, « Corrections finales »). |
| « Rendre aux règles » une opération classée automatiquement sous une catégorie depuis archivée | arbitré par le porteur le 2026-12-12, traité dans UX-03 (AD-034, 13) | Constat de la revue financière de UX-03, antérieur au lot : les règles ne donnent plus une catégorie archivée, et l'opération rendue perdait donc la sienne. Arbitrage C02 : elle la garde, sauf si les règles désignent une catégorie en service ; seul le retrait explicite d'un choix manuel retire la catégorie choisie, et l'annonce dit alors la catégorie archivée perdue (`FINANCE.md`, R-18, précision du 2026-12-12). |
| Test au nombre d'assertions variable : `LedgerOracleTest::test_a_random_register_adds_up_like_a_plain_reading_of_its_rows` | à étudier et stabiliser dans UX-08 (arbitrage du porteur du 2026-12-12, C06) | Constaté pendant UX-03 : sur un code identique (`a9749ed`), la suite entière a compté 270 971, 270 964, 270 965 et 270 959 assertions sur la machine de développement et 270 967 dans la CI, pour 1 275 tests chaque fois, tous réussis. Deux exécutions comparées test par test ne diffèrent que par ce test (1 117 contre 1 111 assertions), écrit au LOT-04 et non modifié depuis. **Hypothèse non démontrée** : il prend six lignes d'un compte joint dans l'ordre de leurs identifiants (des UUID), hors de sa graine fixe, et le nombre de ses vérifications dépendrait alors des lignes prises. Ni le test ni ses attendus ne sont modifiés dans UX-03. |
| Opération que les règles reclassent sous une catégorie de l'autre genre à la suite d'un choix (rendue aux règles, ou « classée autrement ») : dire sa nature dans le résultat | à arbitrer par le porteur, selon le besoin | Constats de la contre-revue financière des corrections finales de UX-03. Les avertissements de C01 portent sur la catégorie explicitement choisie ; une opération que les règles reclassent d'elles-mêmes — celle qu'on leur rend, ou une autre opération du libellé quand deux choix différents n'enseignent plus rien — peut devenir un remboursement ou un revenu négatif sans que le résultat le dise. C'est une catégorisation automatique, sans avertissement préalable par arbitrage (AD-034, 8) ; la ligne montre sa catégorie et sa mention « auto ». Rejoint la ligne « Message de résultat d'un choix rendu aux règles », ci-dessus. |
| Constats mineurs de la contre-revue des corrections finales de UX-03 | selon le besoin | Un choix manuel rendu aux règles puis reclassé par elles laisse deux versions pour un seul geste (antérieur au lot ; l'historique reste exact). « N opération(s) rendue(s) aux règles automatiques » est dit même quand aucune des lignes cochées n'était classée à la main et que rien n'est écrit. Une opération datée dans le futur est annoncée comme un remboursement alors qu'elle ne compte nulle part avant son jour. Les phrases d'avertissement de la saisie (UX-02) et celles de la catégorisation (UX-03) disent la même règle en des mots différents. Aucun essai à deux processus ne vise spécifiquement les nouveaux avertissements. |
| Accessibilité de la recherche de catégorie d'une ligne à vérifier avec un lecteur d'écran | selon le besoin | Constats de la revue qualité de UX-03, non vérifiables sans lecteur d'écran : la zone qui annonce ce que fera le choix — et, depuis les corrections finales, l'avertissement d'une catégorie de l'autre genre, relié au bouton par `aria-describedby` — est insérée déjà remplie, et peut ne pas être lue à sa première apparition. Le nom du champ de recherche reprend désormais la catégorie en cours (corrigé dans le lot). L'erreur d'un groupe de la file est le plus souvent le refus d'un choix (annonce changée, écriture en cours) et non une valeur invalide de sa liste : elle est annoncée comme une alerte, sans marquer la liste invalide. |
| Résultat des reclassements automatiques (catégorie et nature financière) | à améliorer plus tard (décision du porteur du 2026-12-12, mandat de UX-04, §12) | Dire, dans le résultat d'un choix, ce que les règles donnent alors aux opérations reclassées et leur nature financière. N'élargit pas UX-04. |
| Message de succès quand rien n'est modifié | à corriger plus tard (décision du porteur du 2026-12-12, mandat de UX-04, §12) | Un message de réussite s'affiche parfois alors qu'aucune opération n'a changé. N'élargit pas UX-04. |
| Façon dont les opérations futures comptent à partir de leur date | à préciser plus tard (décision du porteur du 2026-12-12, mandat de UX-04, §12) | R-28 et AD-022 restent la règle en vigueur ; la précision demandée porte sur le passage de l'opération future à l'opération effective. N'élargit pas UX-04. |
| Doubles versions d'historique pour un seul geste | à étudier dans UX-08 (décision du porteur du 2026-12-12) | Constat mineur de UX-03 (un choix rendu aux règles puis reclassé laisse deux versions). |
| Harmonisation des formulations R-19 | dans UX-08 (décision du porteur du 2026-12-12) | Les avertissements de la saisie et des trois parcours de catégorisation disent la même règle en des mots voisins. |
| Écarts hors des nombres entiers dans les colonnes mensuelles et les cellules « Écart » des analyses | traité dans UX-05 (AD-036, 4 et 5 ; limites résiduelles en `DESIGN.md` §10.5) — constat de la contre-revue des corrections finales de UX-04, 2026-12-13 | Défaut antérieur au lot (LOT-04) : deux mois dont la différence dépasse le plus grand entier (environ 92 millions de milliards d'euros, au moins 47 lignes au montant maximal de chaque côté) font échouer le graphique des colonnes, sur l'accueil comme dans les analyses, et les cellules « Écart » des analyses. L'écart et la variation de l'accueil sont protégés par `Analysis::gap()` (UX04-C02) ; étendre cette protection au graphique et aux analyses n'élargit pas UX-04. |
| Durée de la suite de tests | à étudier dans UX-08 (décision du porteur du 2026-12-12) | 13 à 14 minutes sur la CI ; la limite du job `checks` est portée à 30 minutes en attendant (PR nº 18). |
| Nix Flakes | non prévu | Aucun bénéfice concret identifié à ce stade. |
