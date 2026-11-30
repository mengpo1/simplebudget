# Architecture

État : **validée par le porteur le 2026-11-30** (AD-001 à AD-006 dans `DECISIONS.md`).
Les constats upstream cités sont détaillés dans `UPSTREAM.md`.

## 1. Stratégie de réutilisation (AD-001)

| Stratégie | Ce qu'elle apporte | Ce qu'elle coûte | Avis |
|---|---|---|---|
| A. Fork de Firefly III | Application complète immédiatement ; comptabilité, rapports, API, 2FA | Retirer la multidevise (≈ 160 fichiers) et les ventilations (≈ 150) sans tests financiers pour se protéger ; greffer la confidentialité par compte dans chaque requête écrite à la main (une seule omission = fuite de données privées) ; ajouter tout ce qui manque (sous-catégories, amortissement, valorisations, santé, détections, alertes, imports) ; base PHP ≥ 8.5 de ≈ 98 000 lignes à maintenir seul, les fusions upstream devenant impossibles | Écartée |
| B. Nouvelle interface sur le moteur Firefly III (API) | Moteur éprouvé conservé tel quel | Comptes privés impossibles à garantir dans un même utilisateur Firefly ; base annexe nécessaire pour sous-catégories, crédits, valorisations (deux sources de vérité) ; deux applications à exploiter ; chaque écriture passe par HTTP | Écartée |
| C. Nouvelle application Laravel, reprise sélective | Modèle conçu pour les 36 décisions ; confidentialité et tests dès le premier jour ; périmètre réduit au nécessaire | Écrans et rapports à écrire ; la reprise de code Firefly III est modeste (utilitaires, références de modélisation) ; l'apport de code le plus important vient d'Actual (rapprochement, parseurs, connecteur), transposé en PHP | **Recommandée** |

Raison principale : l'écart entre Firefly III et les exigences porte sur ses fondations (ventilations,
multidevise, absence d'accès par compte), pas sur des fonctions à ajouter en surface. Ce choix n'est pas une
réécriture de principe : tout composant upstream utile est repris (tableau `UPSTREAM.md` §3).

Ce à quoi la stratégie C renonce : l'interface, les rapports, l'API REST et le moteur de règles de Firefly III
(ce dernier étant de toute façon exclu par DF-010), ainsi que tout suivi automatique des évolutions upstream.

## 2. Pile technique (AD-004)

Compatibilité vérifiée le 2026-11-30 par une installation jetable : squelette Laravel, migrations et tests
PHPUnit sur PostgreSQL (colonne `bigint` relue comme entier PHP, composant Livewire, calcul décimal exact).

| Élément | Choix | Justification |
|---|---|---|
| Langage, cadre | PHP ≥ 8.3 (8.3.6 vérifié), Laravel 13 (13.44.1 vérifié) | DT-036 ; Laravel 13 exige PHP ^8.3 |
| Base | PostgreSQL 16+ (16.15 vérifié) | DT-035 |
| Interface | Blade + Livewire 4 (4.4.10 vérifié) ; JavaScript limité aux graphiques | Pas de frontend séparé ni d'API REST à maintenir ; Firefly III n'offre pas de composants réutilisables tels quels |
| Graphiques | Apache ECharts | Proposition du porteur ; à confirmer au LOT-04 |
| Authentification | Laravel Fortify 1.44 (identifiant, mot de passe, TOTP, codes de secours), inscription désactivée | Natif ; s'installe avec Laravel 13 ; à confirmer au LOT-01 face au code 2FA de Firefly III |
| Calcul exact | Entiers en centimes ; `brick/math` 1.0 (déjà dépendance de Laravel, sans extension PHP) pour les taux | AD-002 ; bcmath non requis. L'API 1.0 nomme les arrondis `RoundingMode::HalfUp` (et non plus `HALF_UP`) |
| Fichiers CSV | `league/csv` 9.30 | Bibliothèque utilisée par Firefly III et Data Importer |
| Files d'attente, cache, sessions | Pilote base de données | Redis non requis |
| Tests | PHPUnit 12 sur PostgreSQL ; Playwright pour les parcours critiques | REQ-33 |
| Qualité | Pint 1.32, Larastan 3.15 / PHPStan 2.3 | Ajoutés au LOT-01. PHPStan n'est distribué que par une archive GitHub que le proxy de l'environnement cloud actuel refuse : il s'installera en CI et sur un poste ordinaire, pas dans cet environnement sans ouverture réseau |

## 3. Modèle financier (AD-002, AD-003) — à formaliser au LOT-01

- Une transaction = une ligne d'un compte bancaire, avec un montant signé en centimes, une catégorie au plus,
  ses dates, son libellé bancaire original conservé et ses corrections utilisateur séparées.
- Un virement interne = deux lignes (une par compte) liées entre elles ; elles sont exclues des revenus et des
  dépenses. C'est le reflet exact des relevés, ce qui rend les imports et le rapprochement des soldes directs.
- La partie double de Firefly III a été étudiée : elle impose un compte de contrepartie pour chaque opération
  (tiers et catégories de flux modélisés comme des comptes) et sert surtout la multidevise et les ventilations,
  toutes deux exclues. Elle n'est donc pas la solution la plus simple ici ; aucun second moteur comptable n'est
  créé : le registre des lignes bancaires est l'unique source des soldes et des indicateurs.
- Crédits : un échéancier (capital, intérêts, assurance par échéance) rattaché au crédit ; la mensualité payée
  reste une seule transaction, rapprochée de son échéance. Patrimoine : actifs et dettes avec valorisations datées.
- Accès : chaque compte porte son propriétaire et sa visibilité (privé ou joint au foyer). Le filtrage est
  appliqué en un point unique (scope Eloquent global + policies) et vérifié par des tests négatifs systématiques.

## 4. Imports

Moteur commun unique : adaptateur de source (fichier CSV/OFX, plus tard API bancaire) → lignes normalisées →
validation → rapprochement (certain / probable / ambigu) → persistance atomique → catégorisation → traçabilité
(lot d'import, ligne source, données brutes conservées). Le rapprochement transpose l'algorithme d'Actual.
Les imports de fichiers sont sur le chemin critique ; la synchronisation bancaire ne l'est pas.

## 5. Déploiement

Docker Compose : une image applicative (web, et worker/scheduler par la même image si nécessaires) et
PostgreSQL non exposé ; volumes persistants ; healthchecks ; reverse proxy HTTPS fourni par l'hébergeur.
Défini au LOT-01 (développement) et finalisé au LOT-08.

## 6. Index des modules

À compléter à partir du LOT-01 : un module par ligne (rôle, répertoire, tests), pour éviter toute relecture
intégrale du projet.
