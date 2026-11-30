# Exigences

Registre compact du cahier des charges du porteur (version initiale). Chaque section reprend ses exigences sans
les réinterpréter ; les 36 décisions normatives sont dans `DECISIONS.md`, les invariants dans `FINANCE.md`.
Lire uniquement la section utile (`REQ-xx`).

## REQ-00 — Simplicité (transversale, normative)

KISS, YAGNI, DRY, Convention over Configuration. Pour chaque besoin : (1) solution existante dans les projets de
référence, (2) mécanisme Laravel natif, (3) approche la plus simple, (4) n'implémenter que le nécessaire,
(5) abstraction seulement sur besoin concret. À fonctionnalité, sécurité et fiabilité équivalentes : le moins de
code, fichiers, dépendances, configuration, abstractions, services, documentation, maintenance, tokens.
À éviter : microservices, architectures distribuées, couches superflues, interfaces et repositories sans
nécessité, moteurs génériques, systèmes événementiels complexes, DTO/factories/services injustifiés, réécriture
de mécanismes existants, multiplication des agents, documentation redondante, validation disproportionnée.
Algorithmes déterministes, explicables, testables. La simplicité ne prime jamais sur l'intégrité financière, la
sécurité, la confidentialité, la fiabilité des imports, la restauration des données, le respect des licences.

## REQ-01 — Vision du produit

Observer, comprendre et analyser les finances personnelles **réelles** ; ce n'est pas d'abord un logiciel de
budget prévisionnel. Questions auxquelles répondre : combien ai-je gagné, dépensé ; où va mon argent ; quels
postes augmentent ; charges fixes ; abonnements et leurs hausses ; dépenses inhabituelles ou exceptionnelles ;
reste à vivre ; liquidités disponibles ; reste à charge médical ; coût des crédits ; patrimoine net ; évolution
de la situation ; répartition des dépenses du foyer.
La consultation ligne par ligne des dépenses et revenus est centrale. Tout indicateur doit pouvoir être rapproché
des transactions ou données qui le composent. L'application reste utilisable sans synchronisation bancaire.

## REQ-02 — Architecture et technologies

Validé : PHP, Laravel, PostgreSQL, Claude Code. Proposé : versions stables compatibles, Blade, Livewire si
pertinent, JS/TS seulement si nécessaire, Apache ECharts ou équivalent, PHPUnit, PHPStan/Larastan, Playwright
(parcours critiques), Docker Compose, GitHub Actions, Nix Flakes si bénéfice concret.
Monolithe Laravel modulaire aux conventions natives ; Blade/Livewire évalués avant tout frontend séparé ; pas
d'API REST exhaustive si l'intégré suffit ; Redis non obligatoire au départ. Mécanismes natifs pour
authentification, autorisations, validation, persistance, migrations, planification, traitements asynchrones,
journalisation, tests. Calculs financiers isolés pour être testés hors interface. Dépendances verrouillées.

## REQ-03 — Déploiement

Auto-hébergeable : Linux x86_64, macOS ARM64 (développement), Docker Compose, Portainer, reverse proxy HTTPS.
Application + PostgreSQL ; worker et scheduler seulement si nécessaires ; image applicative commune si possible.
Volumes persistants, configuration documentée, healthchecks, sauvegarde, restauration, migrations, mises à jour.
Base non exposée publiquement. Aucun service cloud ni autre logiciel financier obligatoire hors connecteurs
bancaires explicitement configurés.

## REQ-10 — Comptes bancaires

Comptes courants, d'épargne, livrets ; privés, joints ; manuels, alimentés par fichiers, synchronisés ; soldes,
historique des soldes, date de dernière actualisation. Rapprochement entre soldes calculés et constatés.
Un compte alimenté par fichiers peut être associé plus tard à une connexion bancaire sans perte d'historique.
Un compte joint n'est jamais compté deux fois.

## REQ-11 — Transactions

Champs : date d'opération, de comptabilisation, de valeur (si disponible) ; montant exact ; compte ; libellé
bancaire original ; libellé personnalisé ; type ; catégorie ; sous-catégorie ; tiers ; commentaire ; statut ;
source ; référence bancaire (si disponible) ; récurrence ; caractère exceptionnel ; répartition commune ;
historique des corrections significatives.
Actions : ajouter, consulter, modifier, supprimer ou annuler (selon des règles définies), rechercher, trier,
filtrer, catégoriser individuellement ou en masse, exporter, examiner les rapprochements.
Types distingués : revenus, dépenses, virements internes, remboursements de santé, opérations de crédit,
ajustements justifiés.
Les données bancaires originales sont conservées et distinguées des corrections utilisateur. Une seule catégorie
analytique finale par transaction. Le comportement des transactions supprimées lors des imports suivants doit
être défini.

## REQ-12 — Catégorisation automatique

Catégories et sous-catégories prédéfinies et personnalisables. Mécanismes simples : informations bancaires
disponibles, identification des commerçants, normalisation des libellés, dictionnaires locaux, correspondances
déterministes. Correction manuelle possible, jamais remplacée silencieusement. Pas d'éditeur de règles, pas d'IA
externe, pas de moteur d'apprentissage complexe sans besoin validé.

## REQ-13 — Import de fichiers

Prioritaires : CSV, OFX. À étudier : QFX, QIF, XLSX. Parseurs éprouvés réutilisés si possible.
Fonctions : plusieurs fichiers, sélection du compte, détection de l'encodage et du séparateur, correspondance
des colonnes, formats de dates, décimales françaises, colonnes débit/crédit, montants signés, prévisualisation,
validation, profils mémorisables, détection des doublons, périodes chevauchantes, rapport d'erreurs, historique
des imports, annulation contrôlée.
La prévisualisation indique les transactions nouvelles, invalides, potentiellement dupliquées et les totaux des
entrées et sorties. Profils adaptés aux formats réels des banques prioritaires. Une annulation ne supprime pas
une transaction encore justifiée par une autre source.
Tests : principaux formats, erreurs de parsing, imports répétés, chevauchements, interruptions, fichiers malformés.

## REQ-14 — Moteur commun d'importation

Fichiers et banques partagent : normalisation, validation, détection des doublons, rapprochement, persistance,
catégorisation, traçabilité. Adaptateurs simples par source ; pas de framework générique de connecteurs.
Une opération importée par fichier puis reçue par API n'est pas comptée deux fois quand la correspondance est
établie. Deux opérations identiques en date, montant et libellé ne sont **pas** automatiquement des doublons.
Correspondances certaines, probables, ambiguës distinguées ; les ambiguës sont examinables manuellement.
Cohérence des imports concurrents et des reprises après interruption.

## REQ-15 — Synchronisation bancaire

Priorité : 1. BoursoBank, 2. Crédit Mutuel, 3. Crédit Municipal, 4. Caisse d'Épargne (établissements à préciser
si nécessaire).
Comparer Actual Budget et Firefly III Data Importer : fournisseur, authentification, consentement, sessions,
sélection des comptes, paramètres des requêtes, dates, pagination, historique, délais, erreurs, reprise,
identifiants des transactions, normalisation, particularités BoursoBank. Étudier Enable Banking si pertinent ;
vérifier conditions d'accès, coûts, restrictions, établissements. Transposer en PHP les mécanismes éprouvés
d'Actual quand c'est le plus simple ; Actual n'est pas rendu obligatoire en production sans autorisation.
Fonctions : connexion, consentement, renouvellement, import historique maximal, synchronisation incrémentale,
automatique configurable, déclenchement manuel, gestion des erreurs, historique des synchronisations, reprise,
doublons.
Erreurs à reproduire dans les tests : HTTP 422 quand `date_to` est fourni sans `date_from`, HTTP 500, HTTP 504,
pagination interrompue, import partiel, relance après échec, consentement expiré, chevauchement de périodes.
La cause du dysfonctionnement BoursoBank n'est pas supposée connue. BoursoBank validée avant généralisation.
Tests simulés, compatibilité annoncée et compatibilité réellement vérifiée sont distingués. Aucun accès bancaire
réel sans accord explicite du porteur. En cas de blocage bancaire : documenter et poursuivre les autres lots.

## REQ-16 — Tableau de bord et analyses

Afficher : revenus encaissés, dépenses constatées, charges fixes, dépenses variables, dépenses exceptionnelles,
soldes bancaires, principaux postes, évolution des dépenses et revenus, abonnements, alertes, patrimoine.
Trois indicateurs distincts : (1) reste à vivre après charges fixes = revenus encaissés − charges fixes payées ;
(2) solde des flux = entrées − sorties financières pertinentes ; (3) liquidités disponibles = soldes des comptes
retenus comme disponibles. Le traitement des virements, crédits, remboursements et mouvements d'épargne dans ces
indicateurs doit être formalisé précisément.
Comparaisons : mois précédent, même mois de l'année précédente, années, périodes personnalisées, catégories,
sous-catégories, commerçants, comptes, périmètres individuels et communs ; variations absolues et relatives.
Accès aux transactions composant chaque agrégat. Périodes complètes et incomplètes distinguées. Une absence de
données n'est pas une absence de dépenses. Date de dernière actualisation des comptes indiquée.

## REQ-17 — Charges fixes et abonnements

Récurrences détectées à partir des transactions réelles, par analyse simple : tiers, libellé normalisé, montant,
périodicité, tolérance sur les dates. Abonnements, charges fixes et dépenses simplement récurrentes distingués.
L'utilisateur confirme, corrige ou rejette une détection. Afficher : dernier montant payé, historique,
périodicité, coût mensuel observé, coût annuel constaté, coût annualisé estimé. Détection des augmentations
tarifaires. Les estimations sont identifiées explicitement.

## REQ-18 — Dépenses inhabituelles et exceptionnelles

Méthodes statistiques simples et explicables pour détecter : montants atypiques, fréquences inhabituelles,
nouveaux commerçants, hausses inhabituelles d'une catégorie. L'utilisateur confirme, rejette ou examine.
Une anomalie statistique n'est jamais présentée comme une fraude avérée.
Une dépense exceptionnelle est identifiée manuellement par l'utilisateur ; elle reste incluse dans les dépenses
réelles. Comparaison possible des dépenses totales, ordinaires et exceptionnelles.

## REQ-19 — Remboursements de santé

Associer les dépenses médicales aux remboursements : sécurité sociale, mutuelle, autres organismes ;
remboursements partiels, multiples, différés ; rapprochement manuel ; proposition de rapprochement automatique ;
reste à charge réel. Un remboursement peut couvrir plusieurs dépenses si nécessaire.
Flux bancaires constatés et coût médical net sont distingués. Les transactions ne sont pas déplacées
artificiellement entre périodes. Pas de module de rapprochement des remboursements hors santé.
Données de santé particulièrement protégées.

## REQ-20 — Emprunts et crédits

Crédits immobiliers et à la consommation : capital initial, taux, durée, mensualités, intérêts, assurance,
capital restant dû, capital remboursé, coût du crédit. Tableau d'amortissement calculé, importé, corrigé
manuellement ; rapprochement avec les transactions bancaires. Échéances théoriques et paiements constatés
distingués.
Le remboursement du capital diminue la dette ; intérêts et assurances sont des coûts ; la mensualité complète est
une sortie de liquidités. Cette décomposition n'est pas une ventilation générale entre catégories.
Règles d'arrondi et de traitement des écarts à définir. Un échéancier calculé n'est pas présenté comme
contractuellement exact sans vérification.

## REQ-21 — Épargne et patrimoine

Comptes bancaires, livrets, placements financiers, biens immobiliers, dettes, emprunts. Valorisations des
placements et biens manuelles, avec historique daté. Afficher : actifs, dettes, patrimoine brut, patrimoine net,
évolution historique, épargne disponible. Distinguer les variations dues aux flux, aux valorisations et à la
diminution des dettes. Ne pas compter deux fois un actif. Un transfert vers l'épargne n'est ni une dépense
externe ni une perte patrimoniale. Valorisations manquantes et leurs dates indiquées.

## REQ-22 — Utilisateurs et foyers

Utilisateurs créés exclusivement par un administrateur ; aucune inscription publique. Identifiant, mot de passe,
double authentification facultative, sessions sécurisées, gestion des utilisateurs, désactivation, récupération
sécurisée de l'accès. Un utilisateur appartient au maximum à un foyer.
Comptes privés, comptes joints, analyses individuelles, analyses communes, consolidations autorisées.
Les comptes privés sont totalement invisibles aux autres utilisateurs : transactions, soldes, existence des
comptes, statistiques, recherches, exports, alertes, imports, réponses HTTP, données en cache, traitements
asynchrones. Aucune information privée révélée indirectement par un agrégat. Le rôle d'administrateur applicatif
ne donne pas accès aux finances privées. Les limites liées aux privilèges techniques de l'administrateur du
serveur sont documentées.
Dépenses communes : répartition par défaut, modifiable par transaction ; les parts correspondent exactement au
montant réparti ; règle déterministe pour les centimes résiduels ; aucune transaction bancaire créée pour
représenter les parts analytiques. Comportement à définir à l'arrivée ou au départ d'un membre.

## REQ-23 — Alertes

Exclusivement internes à l'application : augmentations d'abonnements, dépenses inhabituelles, erreurs
d'importation, erreurs de synchronisation, consentements expirés, doublons probables, incohérences financières.
Implémentation simple, de préférence native Laravel. Lire, traiter, retrouver la cause d'une alerte.
Permissions utilisateur respectées. Aucun courriel, webhook ni notification externe.

## REQ-24 — Exports et sauvegardes

Export CSV, JSON, d'une sélection, par période ; sauvegarde complète ; restauration complète. Les exports
utilisateur respectent les autorisations et sont distincts des sauvegardes techniques. Secrets, sauvegardes et
clés de restauration protégés. Restauration réellement testée en environnement isolé. Mécanismes éprouvés de
PostgreSQL et Laravel plutôt qu'un système spécifique.

## REQ-25 — Interface utilisateur

Simple, responsive, rapide, utilisable sans connaissances comptables. Navigation proposée : tableau de bord,
comptes, transactions, analyses, charges et abonnements, santé, crédits, patrimoine, foyer, alertes, imports,
paramètres. Registre des transactions soigné : recherche, tri, filtres, pagination, actions groupées, accès
rapide aux détails. Tableaux lisibles, graphiques utiles, pas de surcharge. Composants de Firefly III évalués
avant réécriture. Pas d'architecture frontend séparée sans bénéfice démontré.

## REQ-27 — Sécurité

Dès le début, avec les mécanismes éprouvés de Laravel : authentification sécurisée, autorisations côté serveur,
isolation des utilisateurs, CSRF, XSS, injections, validation des entrées, sessions, limitation des tentatives
d'authentification, protection et chiffrement des secrets bancaires, gestion des clés, protection et limitation
de taille des fichiers importés, parseurs malveillants et entités XML externes, injection de formules dans les
exports CSV, sauvegardes, contrôle des dépendances, journaux, callbacks bancaires.
Modèle de menaces compact (`SECURITY.md`). Tests négatifs d'accès aux données privées. Aucune donnée bancaire
réelle dans les tests, fixtures, prompts, rapports ou journaux partagés. Identifiants bancaires jamais demandés
dans un prompt. Aucune télémétrie externe par défaut.

## REQ-33 — Tests et CI

Tests couvrant les risques réels, ajoutés progressivement : unitaires, intégration PostgreSQL, financiers,
permissions, importation, concurrence si nécessaire, migrations, restauration, navigateur (parcours critiques),
régression. Tests upstream compatibles réutilisés. Données synthétiques. Attendus financiers déterminés
indépendamment du code testé. Pas de tests redondants ni d'objectif arbitraire de couverture.
CI GitHub Actions simple et évolutive : installation, formatage, analyse statique, tests, invariants,
confidentialité, dépendances, secrets, licences, construction Docker. Tests ciblés pendant les itérations,
contrôles complets aux jalons. Les tests ordinaires ne déclenchent jamais d'accès bancaire réel.

## REQ-40 — Définition de terminé

Exigences respectées ; critères d'acceptation vérifiés ; tests pertinents exécutés ; invariants financiers
respectés ; permissions vérifiées ; régressions recherchées ; revue indépendante quand le risque le justifie ;
limites signalées ; documentation nécessaire à jour. Un test non exécuté n'est jamais présenté comme réussi.
Une CI verte ne démontre pas l'absence de défauts. Faits vérifiés, hypothèses, propositions et blocages sont
distingués.
