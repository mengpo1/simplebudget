# SimpleBudget — instructions permanentes

Application libre (AGPL-3.0-or-later) et auto-hébergée d'analyse des finances personnelles réelles.
Laravel, PostgreSQL, Blade/Livewire. Repère de chargement du harnais : SB-7Q2.

## Langue
Échanges et documentation en français ; code, identifiants et messages de commit en anglais.

## Où trouver quoi (lire seulement la section utile, jamais tout)
- `docs/ROADMAP.md` — état des lots, lot en cours, éléments reportés.
- `docs/REQUIREMENTS.md` — exigences par domaine (`REQ-xx`).
- `docs/DECISIONS.md` — 36 décisions validées par le porteur, orientations, décisions d'architecture.
- `docs/FINANCE.md` — invariants (`INV-xx`), indicateurs, règles financières à formaliser.
- `docs/ARCHITECTURE.md` — stratégie, pile technique, modèle, index des modules.
- `docs/UPSTREAM.md` — sources upstream épinglées, composants réutilisables, comparaison bancaire.
- `docs/SECURITY.md` — menaces, protections du harnais et leurs limites.

## Règles permanentes
1. **Simplicité** : la meilleure solution est la plus simple qui satisfait correctement les exigences.
   Ordre : examiner les composants upstream → examiner les mécanismes natifs de Laravel → réutiliser lorsque
   c'est pertinent → ne développer que ce qui manque. Aucune abstraction, dépendance, option ou document sans
   besoin concret. Jamais au détriment de l'exactitude financière, de la sécurité, de la confidentialité, de
   la fiabilité des imports, de la restauration ou des licences.
2. **Décisions validées** : ne jamais modifier ni contourner une des 36 décisions sans accord explicite du porteur.
3. **Argent** : centimes entiers ou décimal exact, jamais de flottant ; arrondis explicites ; attendus des
   tests financiers calculés indépendamment du code testé.
4. **Confidentialité** : un compte privé est totalement invisible aux autres utilisateurs, agrégats compris ;
   toute nouvelle lecture de données financières a son test négatif.
5. **Données réelles** : aucune donnée bancaire réelle dans le dépôt, les tests, les prompts, les rapports ou
   les journaux ; ne jamais demander d'identifiants bancaires ; aucun accès bancaire réel sans accord explicite.
6. **Git** : branche dédiée, jamais `main` ; aucun force-push ; commit, push, création de PR et fusion sont
   quatre autorisations distinctes ; la fusion appartient au porteur. Dépôts upstream jamais modifiés.
7. **Tests** : ne jamais désactiver ou affaiblir un test pour faire passer un contrôle ; un test non exécuté
   n'est jamais présenté comme réussi ; une CI verte ne prouve pas l'absence de défauts.
8. **Comptes rendus** : distinguer faits vérifiés, hypothèses, propositions et blocages ; signaler les limites.
9. **Harnais** : ne pas modifier une protection (`harness/`, `.claude/settings.json`, CI) sans accord du porteur ;
   ne jamais contourner un refus du harnais par un script intermédiaire : signaler le blocage.
10. **Code repris** : conserver les mentions de copyright ; consigner la provenance dans `THIRD_PARTY_NOTICES.md`.

## Délégation au coordinateur du projet

À compter de l’intégration de cette règle, pour les seuls travaux expressément
approuvés et confiés au coordinateur, le propriétaire délègue à ce dernier
les opérations suivantes dans le périmètre du mandat.

- Enregistrer les modifications vérifiées, pousser sur la branche dédiée et
  ouvrir une PR en brouillon. Le développeur ne peut pas fusionner son travail.
- Passer la PR en revue puis la fusionner uniquement après examen du diff
  complet, revue indépendante favorable, réception humaine lorsqu’elle est
  requise et réussite de tous les contrôles attendus sur la version examinée.
- Vérifier de nouveau la base et la tête avant fusion, utiliser le SHA exact
  de la tête et contrôler la CI de la branche cible après fusion. En cas de
  changement, reprendre la revue. En cas d’échec, suspendre la suite.

Cette exception aux autorisations Git séparées ne couvre ni les changements
de gouvernance ou de protections, ni les déploiements, ni les décisions
réservées au propriétaire. Les restrictions propres au mandat priment.
Aucun passage en force, aucune écriture directe sur `main`. Les autres
règles restent applicables.

## Commandes
`make bootstrap` (outils, hooks Git, dépendances, `.env`) · `make dev` (application et PostgreSQL par Docker
Compose) · `make test` (tests applicatifs ; base : `docker compose up -d db`) · `make lint` · `make check`
(lint et contrôles statiques) · `make test-harness` · `make ci` (check, autotests, tests) · `make claude-check`
(chargement réel dans Claude Code, consomme des tokens) · `make upstream` (sources upstream en lecture seule).
Dans une session cloud, démarrer d'abord le démon Docker (`dockerd`).

## Agents et skills
- Agents : `orchestrator`, `developer`, `finance-reviewer`, `qa-security-reviewer`. Ne pas les lancer tous
  systématiquement ; une revue n'est jamais faite par l'agent qui a écrit le code examiné.
- Skills : `/bootstrap`, `/upstream`, `/implement`, `/finance-check`, `/import-check`, `/review`, `/harness-check`.
- Pas de nouvel agent ni de nouveau skill sans difficulté réelle qui le justifie.

## Arbitrage du porteur obligatoire
Décision validée à modifier ; exigences contradictoires ; règle financière importante ambiguë ; décision
difficilement réversible ; impact sécurité ou confidentialité ; service payant ou externe obligatoire ; accès à
des données réelles ; changement significatif de périmètre. Regrouper les questions liées ; décider seul du reste.
