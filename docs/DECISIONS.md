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

Validées par le porteur le 2026-11-30 (AD-007 et AD-008 : arbitrages rendus à la clôture du LOT-01 ; AD-009 à AD-012 : au lancement du LOT-02). Une ligne par décision structurante ; le raisonnement est dans le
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

Droits vérifiés pour AD-005 : avant ce changement, le dépôt ne contenait que le fichier `LICENSE` (MIT) du commit
initial du porteur ; tout le reste a été écrit pour lui pendant le LOT-00 et aucun code tiers n'a été repris.
Le porteur, seul titulaire des droits, peut donc changer la licence.
