# Registre des décisions

## 1. Décisions validées par le porteur (normatives)

Aucune de ces 36 décisions ne peut être modifiée sans autorisation explicite du porteur.

| ID | Décision |
|---|---|
| DF-001 | Pas de ventilation d'une dépense entre plusieurs catégories. |
| DF-002 | Gestion des remboursements de santé dès la première version. |
| DF-003 | Gestion des emprunts et crédits dès la première version. |
| DF-004 | Gestion des comptes joints dès la première version. |
| DF-005 | Pas de gestion des espèces. |
| DF-006 | Suivi de l'épargne et du patrimoine dès la première version. |
| DF-007 | Pas de pièces justificatives associées aux transactions. |
| DF-008 | Détection des augmentations d'abonnements. |
| DF-009 | Détection des dépenses inhabituelles. |
| DF-010 | Pas de règles automatiques personnalisables. |
| DF-011 | Gestion de plusieurs utilisateurs. |
| DF-012 | Gestion des dépenses exceptionnelles. |
| DF-013 | Pas de migration spécifique depuis Firefly III. |
| DF-014 | Pas de multidevise. |
| DF-015 | Catégorisation automatique avec correction manuelle. |
| DF-016 | Comptes privés totalement invisibles aux autres utilisateurs. |
| DF-017 | Répartition configurable des dépenses communes. |
| DF-018 | Comptes, placements et immobilier avec valorisation manuelle. |
| DF-019 | Gestion des crédits avec tableau d'amortissement. |
| DF-020 | Rapprochement des remboursements de santé uniquement. |
| DF-021 | Affichage distinct du reste à vivre, du solde des flux et des liquidités disponibles. |
| DF-022 | Détection automatique des dépenses inhabituelles avec validation manuelle. |
| DF-023 | Alertes uniquement dans l'application. |
| DF-024 | Historique bancaire maximal, complétable par des fichiers. |
| DF-025 | Création des utilisateurs exclusivement par un administrateur. |
| DF-026 | Un seul foyer par utilisateur. |
| DF-027 | Répartition commune par défaut, modifiable par transaction. |
| DF-028 | Catégories prédéfinies et personnalisables. |
| DF-029 | Catégorisation par algorithmes locaux, sans IA externe. |
| DF-030 | Historique des valorisations manuelles du patrimoine. |
| DF-031 | Calcul, importation et correction des tableaux d'amortissement. |
| DF-032 | Synchronisation bancaire automatique configurable et manuelle. |
| DF-033 | Export CSV, JSON et sauvegarde complète restaurable. |
| DF-034 | Authentification par identifiant, mot de passe et double authentification facultative. |
| DT-035 | PostgreSQL. |
| DT-036 | Laravel. |

Devise initiale proposée : l'euro.

## 2. Orientations techniques proposées par le porteur (non normatives)

À ne pas confondre avec les décisions ci-dessus ; elles guident la conception et peuvent être ajustées avec justification.

| ID | Orientation |
|---|---|
| OT-01 | Actual Budget comme référence bancaire supplémentaire. |
| OT-02 | Priorité aux imports de fichiers. |
| OT-03 | Développement bancaire indépendant du chemin critique. |
| OT-04 | Analyse préalable des dysfonctionnements de Firefly III Data Importer. |
| OT-05 | Validation prioritaire de BoursoBank. |
| OT-06 | Moteur commun de normalisation et de rapprochement. |
| OT-07 | Profils d'importation mémorisables. |
| OT-08 | Annulation contrôlée des imports. |

## 3. Décisions d'architecture et de projet

Validées par le porteur le 2026-11-30 (AD-007 et AD-008 : arbitrages rendus à la clôture du LOT-01 ; AD-009 à AD-012 : au lancement du LOT-02) et le 2026-12-01 (AD-013 à AD-015 : validation du LOT-02 et lancement du LOT-03 ; AD-016 et AD-017 : clôture du LOT-03 ; AD-018 : arbitrages du LOT-04) et le 2026-12-02 (AD-019 : clôture du LOT-04 ; AD-020 : arbitrages du LOT-05). AD-021 est proposée : elle attend la validation du porteur à la clôture du LOT-05. Une ligne par décision structurante ; le raisonnement est dans le
document cité. Toute nouvelle décision structurante entre ici avec le statut `proposée` jusqu'à sa validation.

| ID | Décision | Statut | Référence |
|---|---|---|---|
| AD-001 | Stratégie C : nouvelle application Laravel réutilisant sélectivement le code upstream (ni fork de Firefly III, ni surcouche à son API). | validée | ARCHITECTURE.md §1 |
| AD-002 | Registre financier fondé sur des transactions signées en centimes entiers : une ligne bancaire = une transaction. La partie double de Firefly III est abandonnée ; aucun moteur comptable parallèle. | validée | ARCHITECTURE.md §3, FINANCE.md §1 |
| AD-003 | Virements internes représentés par deux transactions liées. | validée | ARCHITECTURE.md §3 |
| AD-004 | Interface Blade + Livewire, sans frontend indépendant ni API REST exhaustive. | validée | ARCHITECTURE.md §2 |
| AD-005 | Licence AGPL-3.0-or-later, en remplacement de la licence MIT du commit initial. | validée, appliquée | UPSTREAM.md §1 |
| AD-006 | Synchronisation bancaire : étude prioritaire d'Enable Banking, avec Actual Budget comme référence technique. Reste hors du chemin critique ; la priorité est l'import de fichiers. | validée | UPSTREAM.md §4 |
| AD-007 | Administration : les actions sensibles (réinitialisation d'un mot de passe, retrait de la double authentification, changement de foyer, de rôle d'administrateur, désactivation, réactivation) sont consignées dans un journal — auteur, personne concernée, nature, date, précision strictement nécessaire ; ni secret, ni montant — que seule la personne concernée consulte, dont elle est alertée dans l'application, et qu'aucun administrateur ne peut effacer depuis l'application. Un administrateur ne modifie pas son propre foyer depuis l'administration. Ni plateforme générique d'audit, ni plateforme de notification. | validée, appliquée | SECURITY.md §1 bis, §3 |
| AD-008 | Un virement confirmé est interne à un périmètre financier seulement lorsque ses deux lignes lui appartiennent ; sinon sa ligne visible est une entrée ou une sortie de fonds, distincte d'un revenu ou d'une dépense ordinaire. Un virement supposé reste une opération ordinaire tant qu'il n'est pas confirmé. Rien — identifiant, nombre de lignes, état, libellé, message, permission, possibilité de modifier, agrégat — ne révèle une contrepartie privée. L'intégrité d'un virement confirmé et de ses deux lignes est préservée. | validée, appliquée | FINANCE.md §2 (R-05 à R-10) |

| AD-009 | Identifiants UUID v4 aléatoires pour les ressources financières exposées aux utilisateurs : comptes, transactions, virements. Les tables techniques gardent leurs identifiants. Un UUID n'est pas un secret et ne remplace aucun contrôle d'autorisation. Migrations modifiées en place, aucune installation contenant des données réelles n'existant : une base de développement antérieure au LOT-02 doit être recréée. | validée, appliquée | SECURITY.md §1 bis, README.md |
| AD-010 | Comptes : création, modification, archivage et réactivation réservés au titulaire. Le caractère privé ou joint est défini à la création et ne change plus. Un compte archivé conserve tout son historique. | validée, appliquée | FINANCE.md §2 (R-11) |
| AD-011 | Transactions : suppression logique et réversible ; historique consultable des créations, modifications, suppressions et restaurations ; permissions existantes respectées ; soldes exacts après chaque opération. Ni moteur générique d'audit, ni Event Sourcing. | validée, appliquée | FINANCE.md §2 (R-13) |
| AD-012 | Virements : création, correction et suppression selon les règles et permissions du LOT-01, réservées à leur auteur, atomiques sur les deux lignes. Rattachement de transactions existantes et gestion des virements supposés : écrans reportés au LOT-03. | validée, appliquée | FINANCE.md §2 (R-05, R-06) |

| AD-013 | Règles complémentaires du LOT-02 : une transaction ne se déplace qu'entre des comptes ayant le même périmètre de visibilité ; un ajustement ne se modifie pas, il se supprime puis se recalcule ; les deux lignes d'un virement gardent leurs dates d'origine tant qu'elles ne sont pas explicitement modifiées. | validée, appliquée | FINANCE.md §2 (R-05, R-12, R-13) |
| AD-014 | À partir du LOT-03, les migrations préservent les données existantes : migrations incrémentales, plus de recréation de la base ; les commandes destructives sont réservées aux environnements de test ou de développement jetables. | validée, appliquée | README.md, `MigrationsPreserveDataTest` |
| AD-015 | Import de relevés (CSV et OFX) par un moteur commun, réutilisable par la future synchronisation bancaire. Quatre étapes : compte et fichier, profil ou colonnes, prévisualisation, confirmation et rapport ; rien n'est créé avant confirmation. Doublons : seule une référence bancaire fiable fait un doublon certain ; une égalité de date, de montant et de libellé reste une correspondance probable, validée dans la prévisualisation ; la multiplicité des opérations identiques est préservée et une transaction existante n'est rapprochée qu'une fois par import ; une correspondance ambiguë est tranchée par l'utilisateur ; un réimport ne recrée pas en silence une transaction supprimée. Aucune date ni aucun montant ambigu n'est deviné. Annulation contrôlée d'un import, conséquences présentées avant confirmation. Aucun ajustement automatique ; le solde initial n'est jamais remplacé en silence. | validée, appliquée | FINANCE.md §2 (R-14 à R-16) |

| AD-016 | Précisions du LOT-03, validées à sa clôture. Une référence bancaire ne fait un doublon certain que si elle identifie chaque opération de façon unique — identifiant d'un relevé OFX, ou colonne CSV que le profil déclare expressément comme telle — et qu'elle est retrouvée avec le même jour et le même montant ; une référence répétée n'en est pas une ; toute autre référence est conservée et ne sert à aucune comparaison. Deux identifiants différents ne sont jamais fusionnés d'office. La façon dont une banque écrit ses débits est déclarée dans le profil, jamais déduite du fichier ; un débit de signe contraire n'est pas importé et la prévisualisation le signale. Un montant ou une devise ambigus sont refusés (trois chiffres après le séparateur dans un OFX, devise autre que l'euro). Une proposition automatique de virement ne prend pour autre moitié qu'une ligne d'un compte privé de la personne qui importe. Un import annulé ne garde rattaché que ce qu'il avait créé et que son annulation a conservé. Les identifiants des ressources financières sont tirés au hasard (AD-009) ; ceux créés avant restent tels quels. | validée, appliquée | FINANCE.md §2 (R-14 à R-16), SECURITY.md §3 |
| AD-017 | Décisions complémentaires du porteur à la clôture du LOT-03. (1) **Déterminisme** : ce qu'un import crée, rapproche ou ignore par défaut ne dépend ni de l'ordre des identifiants, tirés au hasard, ni de l'ordre des lignes du fichier. Quand un choix de rapprochement changerait ce résultat et que les données ne le tranchent pas, les lignes concernées sont ambiguës et l'utilisateur décide ; l'identifiant ne départage que des transactions qu'aucun relevé n'a rattachées et que rien ne distingue. (2) **Import annulé** : ses conséquences financières cessent, mais il garde sa valeur de preuve sur la fiabilité des références : une référence dont la répétition a été constatée — à la confirmation d'un import, sur plusieurs transactions — ne redevient pas un identifiant du fait de l'annulation. Seules ces références sont retenues, pour le compte concerné, sous les permissions existantes. (3) **Profil** : choisir une autre colonne de référence ramène sa nature à « référence quelconque » ; « identifiant unique par opération » se confirme expressément pour chaque colonne. (4) **Réutilisation** : examiner les composants upstream, puis les mécanismes natifs de Laravel, réutiliser lorsque c'est pertinent, ne développer que ce qui manque (`CLAUDE.md`, règle 1). (5) **Départage des transactions identiques** (arbitrage rendu après la fusion du LOT-03) : la règle fixe est retenue — la transaction que le plus de relevés ont rattachée, puis celle du relevé le plus ancien, puis celle que le relevé avait retrouvée avant celle qu'il a créée — plutôt que de laisser ces lignes « à trancher ». Le cas résiduel connu, où deux annulations successives laissent une ligne ou deux selon l'orthographe d'une référence, est accepté : dette technique à réexaminer lors des essais réels, qui ne justifie pas de nouveau cycle de correction. | validée, appliquée | FINANCE.md §2 (R-15) et §5, `CLAUDE.md` |
| AD-018 | Arbitrages du porteur au LOT-04. (1) **Remboursement** : une ligne positive classée dans une catégorie de dépense diminue les dépenses de cette catégorie et du total et n'est pas un revenu encaissé ; une ligne négative classée en revenu diminue de même les revenus ; sans catégorie, le signe décide. R-10 est précisée en ce sens, sans autre changement (AD-008 intacte). (2) **Solde des flux** = revenus + dépenses + entrées de fonds + sorties de fonds ; les ajustements restent à part, et la variation des soldes égale le solde des flux plus les ajustements. (3) **Catégories** : chaque foyer reçoit la nomenclature initiale en catégories communes, vues et modifiables par tous ses membres, seules utilisables sur les comptes joints ; chacun peut y ajouter des catégories privées, vues de lui seul et utilisables sur ses seuls comptes privés ; rien de privé n'est mis en commun d'office ; une personne sans foyer reçoit la nomenclature en privé. | validée, appliquée | FINANCE.md §2 (R-17, R-19, R-20) |
| AD-019 | Choix de conception du LOT-04, dans le cadre de son mandat. (1) **Catégorisation** par clé de libellé : choix manuels unanimes pour une même clé et un même sens de l'argent, puis dictionnaire local de mots-clés, lui aussi dans le sens de l'argent ; en cas de désaccord, non catégorisé ; un remboursement n'est jamais déduit sans qu'une personne l'ait dit. Les choix d'un compte privé n'enseignent rien aux comptes joints ni aux autres personnes. Aucune table d'apprentissage : tout se lit dans les lignes, sous les droits d'accès existants. (2) **Charges fixes** : une marque manuelle par ligne ; rien n'est déduit d'une catégorie. (3) **Comptes disponibles** : un choix du titulaire par compte, par défaut les comptes courants. (4) **Périodes** : incomplète si non finie ou antérieure aux premières données d'un compte ; variation en pourcentage non calculée quand la référence est nulle. (5) **Graphiques** dessinés par le serveur dans les vues Blade — barres en HTML et CSS, colonnes mensuelles en SVG —, sans bibliothèque, sans JavaScript propre ni frontend séparé (Apache ECharts, proposé en REQ-02 « ou équivalent », n'est pas nécessaire pour quatre graphiques en barres) ; chaque agrégat renvoie aux lignes du registre qui le composent, et chaque graphique est doublé de ses chiffres. (6) **Analyses** calculées par des requêtes PostgreSQL sur le registre, sans stockage parallèle.  **Clôture du LOT-04, validée par le porteur le 2026-12-02** : (a) les choix manuels n'enseignent que les lignes de même sens — un remboursement ne suit pas d'office l'achat classé ; (b) les graphiques restent en HTML, CSS et SVG, sans bibliothèque supplémentaire ; (c) une période postérieure aux dernières données connues n'est provisoirement pas signalée ; (d) la comparaison à date égale est reportée au LOT-05. Les règles R-17 à R-21 sont validées ; les limites résiduelles du lot (`FINANCE.md` §5, `SECURITY.md` §3) sont acceptées. | validée, appliquée | FINANCE.md §2 (R-18, R-20, R-21), UPSTREAM.md §7 |
| AD-020 | Arbitrages du porteur au LOT-05 (2026-12-02). (1) **Charge fixe confirmée** : quand une récurrence est confirmée comme charge fixe, **tous ses paiements comptent**, passés compris ; chaque paiement reste corrigeable à la main, et ce qu'une personne a dit d'une ligne prévaut toujours. (2) **Dépense exceptionnelle** : entièrement comptée dans les dépenses réelles et dans tous les totaux, elle est **exclue des références statistiques** — ni comparée, ni terme de comparaison dans les détections de dépenses inhabituelles. (3) **Hausse inhabituelle d'une catégorie** : détectée **compte par compte** ; l'alerte appartient au compte, et rien d'un compte privé n'entre dans une détection visible par d'autres. (4) **Comparaison à date égale** : jusqu'à **hier** — seuls les jours terminés comptent —, les dates comparées étant affichées. | validée, appliquée | FINANCE.md §2 (R-21, R-23, R-25) |
| AD-021 | Choix de conception du LOT-05, dans le cadre de son mandat. (1) **Une récurrence appartient à un compte** et ne stocke pas ses paiements : ils se lisent dans le registre (compte, clé de libellé, montant exact éventuel) ; un paiement relève d'une seule récurrence suivie ; réimports, annulations, suppressions et restaurations n'ont rien à synchroniser, et aucune ligne future n'est jamais créée. (2) **Détection** par écarts en jours entre paiements consécutifs d'un même libellé, dans des fenêtres fixes par fréquence, sur les derniers paiements ; seuils fixes, les mêmes pour tous, sans réglage ; résultat : une proposition qu'une personne confirme, refuse ou corrige — jamais une affirmation. Ni moteur de règles, ni planification d'échéances, ni modèle statistique au-delà d'une médiane. (3) **Charge fixe d'une ligne à trois états** : dite fixe, dite non fixe, ou rien — elle suit alors sa récurrence confirmée ; dire « charge fixe » d'une ligne l'enregistre toujours ; les marques manuelles antérieures sont conservées par la migration. (4) **Charge fixe et abonnement** : deux qualités indépendantes d'une même récurrence, décidées par une personne ; la détection ne suggère que « abonnement ». (5) **Alertes** : une table, une empreinte unique par fait signalé, quatre états, une réponse donnée une fois ; dans l'application seulement ; hausses, dépenses inhabituelles et catégories limitées aux 90 derniers jours ; pas de système de notification générique. (6) **Déclenchement** : le jour de la dernière détection de chaque compte, effacé par les écritures de son registre et par les décisions sur ses récurrences ; recalcul à l'ouverture de l'accueil, des charges et abonnements ou des alertes quand ce jour est effacé ou passé, et à la demande — ni file d'attente, ni tâche planifiée, ni Redis. (7) **Équivalents mensuel et annuel** : dernier montant payé × fréquence, affichés comme estimations, jamais ajoutés à un indicateur. (8) **Écrans** : une page « Charges et abonnements », une page « Alertes », cinq éléments de synthèse à l'accueil ; mêmes composants Blade et Livewire, aucune dépendance nouvelle. | proposée, appliquée | FINANCE.md §2 (R-22 à R-27), UPSTREAM.md §8, SECURITY.md |

Droits vérifiés pour AD-005 : avant ce changement, le dépôt ne contenait que le fichier `LICENSE` (MIT) du commit
initial du porteur ; tout le reste a été écrit pour lui pendant le LOT-00 et aucun code tiers n'a été repris.
Le porteur, seul titulaire des droits, peut donc changer la licence.
