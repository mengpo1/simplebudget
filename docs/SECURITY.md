# Sécurité

## 1. Modèle de menaces compact

Biens à protéger : données financières et de santé des utilisateurs, secrets bancaires (jetons, clés
d'agrégateur), comptes utilisateurs, sauvegardes, intégrité des montants.

| Menace | Mesure prévue | Lot |
|---|---|---|
| Un membre du foyer voit un compte privé d'un autre (liste, agrégat, recherche, export, alerte, cache, tâche asynchrone, code HTTP révélateur) | Filtrage d'accès en un point unique (scope global + policies), réponses identiques pour « inexistant » et « interdit », tests négatifs pour chaque lecture | LOT-01, puis chaque lot |
| L'administrateur applicatif consulte des finances privées | Le rôle d'administration gère les utilisateurs, sans accès aux données financières | LOT-01 |
| Prise de contrôle d'un compte | Hachage natif des mots de passe, limitation des tentatives, 2FA facultative, sessions sécurisées, pas d'inscription publique | LOT-01 |
| Injection, XSS, CSRF | Eloquent et requêtes préparées, échappement Blade, jeton CSRF, validation côté serveur | chaque lot |
| Fichier importé malveillant (taille, encodage, XML à entités externes, contenu piégé) | Taille limitée, analyse sans entités externes, stockage privé, aucun contenu exécuté | LOT-03 |
| Injection de formules dans un export CSV | Échappement des cellules (`league/csv`) | LOT-08 |
| Fuite de secrets bancaires | Chiffrement en base (clé applicative), jamais dans les journaux ni le dépôt, callbacks vérifiés | BANK-02 |
| Fuite par les journaux ou les rapports | Aucun montant, libellé ni identifiant bancaire réel dans les journaux partagés | chaque lot |
| Sauvegarde volée ou inutilisable | Sauvegardes protégées, clé de restauration séparée, restauration testée | LOT-08 |
| Dépendance compromise ou sous licence incompatible | Dépendances verrouillées, audit Composer/npm en CI, contrôle des licences | LOT-01 |
| Données réelles dans les tests, les prompts ou le dépôt | Données synthétiques uniquement ; `real-data/` ignoré par Git et interdit aux agents ; détection des IBAN | LOT-00 |
| Erreur d'un agent de développement (push forcé, fusion, base de production, accès bancaire) | Protections du harnais ci-dessous | LOT-00 |

Limite assumée : l'administrateur **du serveur** (accès à la base, aux fichiers, à la clé applicative) peut
techniquement lire toutes les données. La confidentialité entre membres est garantie par l'application, pas
contre l'hébergeur. À détailler dans la documentation de déploiement (LOT-08).

## 2. Protections du harnais

Trois niveaux : garde-fou Claude Code (`harness/scripts/guard.py`, hook `PreToolUse`), hooks Git
(`harness/hooks/`, utilisables sans Claude Code), contrôles `make check` rejoués en CI.

| Protection | Mécanisme | Autotest |
|---|---|---|
| Pas de push ni de commit direct sur `main` | garde-fou + `pre-commit` + `pre-push` | `test_guard`, `test_git_hooks` |
| Pas de force-push | garde-fou + `pre-push` (historique distant non inclus) | `test_guard`, `test_git_hooks` |
| Pas de fusion par un agent (`gh pr merge` avec ou sans options, API REST et GraphQL, y compris dans une substitution de commande) | garde-fou (seul filet local : la protection de branche GitHub reste à activer) | `test_guard` |
| Push, création de PR et modification des contrôles (`harness/`, `.claude/settings*.json`, `.github/workflows/`) soumis à confirmation humaine | règles `ask` de `.claude/settings.json` | vérifié à la main au LOT-00 (refus en mode non interactif) ; pas d'autotest. En mode de permission `auto` (sessions cloud), aucune invite n'est apparue : la décision y revient au classifieur de Claude Code |
| Pas de contournement des hooks (`--no-verify` et abréviations, `core.hooksPath`, `git config --edit`, accès direct à `.git/config` et `.git/hooks`) | garde-fou | `test_guard` |
| Contrôles non modifiables par les formes courantes du shell : redirection, `rm`, `mv`, `cp`, `tee`, `chmod` (sauf `+x`), `sed -i`, `perl -i` visant `harness/`, `.git/`, `.claude/settings*.json` ou `.claude` | garde-fou | `test_guard` |
| Détection des secrets et des IBAN réels | `scan_secrets.py` (`pre-commit` et `make check`) | `test_scan_secrets`, `test_git_hooks` |
| Données bancaires réelles et `.env` hors de portée | `real-data/` et `.env` ignorés par Git ; lecture, écriture, recherche et commandes shell les visant refusées par le garde-fou | `test_guard`, `test_scan_secrets` |
| Pas d'accès bancaire réel | garde-fou : hôtes d'API des agrégateurs refusés sans `SIMPLEBUDGET_ALLOW_REAL_BANK=1` posé par le porteur au lancement | `test_guard` |
| Bases de production | garde-fou : `dropdb`, `DROP DATABASE`, `pg_restore --clean` limités aux bases `*_test` ; `artisan migrate`/`db:` forcés ou visant la production refusés. Aucun agent ne reçoit d'identifiants de production | `test_guard` |
| Modifications hors périmètre | garde-fou : écriture hors du projet refusée (dépôts upstream, configuration globale de Claude Code, `.git/`) ; `make upstream` désactive le push | `test_guard` |
| Tests désactivés ou affaiblis | `check_tests.py` (fichier supprimé, marqueur de désactivation, cas ou assertions en moins, test commenté ou neutralisé par un `return`) ; dérogation par fichier, visible dans le commit : `Tests-Weakened: <chemin> <raison>` | `test_check_tests` |
| Contrôles du harnais | les autotests échouent si une protection est affaiblie (vérifié par des mutations manuelles à chaque modification du harnais ; ces mutations ne sont pas automatisées) ; affaiblir les autotests est signalé par `check_tests.py` | `test_exit_codes`, ensemble des autotests |
| Agents de revue en lecture seule | liste `tools` restreinte dans leur définition | `check_harness.py` |

## 3. Limites connues

- Le garde-fou analyse le texte des commandes : c'est un filet contre les erreurs, pas une frontière de
  sécurité. Une commande obscurcie (script intermédiaire ou interpréteur, alias, variable, motif très large
  comme `cat */*`, programme précédé d'options comme `sudo -u root rm`) peut lui échapper. Les substitutions de
  commande sont analysées sans interpréter les guillemets : un message citant une commande interdite entre
  accents graves peut être refusé à tort (le passer par heredoc). Le plus sûr reste de conserver les relevés
  réels hors du dépôt ; `real-data/` n'est qu'une commodité.
- `main` local : `git rebase`, `reset`, `pull` et `branch -f` ne sont pas filtrés ; seul le push l'est.
- Les hooks Git sont locaux : ils exigent `make bootstrap` et peuvent être désactivés par quiconque contrôle le
  poste. La protection réelle de `main` passe par les règles de branche GitHub, **non configurées** (à activer
  par le porteur : PR obligatoire, force-push et suppression interdits, contrôle `ci` requis).
- La détection de secrets repose sur des motifs et ne lit que l'arbre courant, pas l'historique Git : un
  secret sans forme reconnaissable passe. Un outil dédié (gitleaks) pourra s'y ajouter en CI.
- `check_tests.py` ne voit pas un test réécrit avec autant de cas et d'assertions mais moins exigeants, ni un
  test désactivé par une condition (`if (false)`) : la revue indépendante reste nécessaire.
- Les agents de revue conservent l'outil Bash pour exécuter les tests ; leur lecture seule porte sur les outils
  d'édition.
- L'absence d'accès bancaire dans les tests applicatifs sera garantie au LOT-01 par
  `Http::preventStrayRequests()` ; au LOT-00, seul le garde-fou du harnais existe.
- Sans `shellcheck`, le lint shell se limite à la syntaxe et l'indique ; les scripts passent `shellcheck` 0.11
  (vérifié hors CI le 2026-11-30).

## 4. Constats de la revue indépendante du LOT-00

Trois passes de `qa-security-reviewer` (jamais l'auteur du code). La première (« non prêt ») et les constats
importants de la deuxième (N1 à N3, sur autorisation du porteur) ont été corrigés avec leurs tests de régression.

| ID | Constat | Gravité | Traitement |
|---|---|---|---|
| N1 | Fusion ou push non vus sous trois formes : option entre `pr` et `merge`, commande entre accents graves, `$(…)` contenant une parenthèse | important | **Corrigé** : la sous-commande de `gh pr` est cherchée après ses options ; le contenu des substitutions de commande est analysé où qu'il se trouve ; un corps de heredoc n'est ignoré que s'il n'alimente pas un shell |
| N2 | Test mis en commentaire ou neutralisé par un `return` non signalé | important | **Corrigé** : les lignes commentées ne comptent plus ; un commentaire de bloc ou un `return` nu ajouté dans un test est signalé |
| N3 | Hooks ou garde-fou désactivables par le shell | important | **Corrigé** : règle `core.hooksPath` évaluée commande par commande ; `git config --edit` et `--remove-section` refusés ; écriture ou suppression par le shell (redirection, `rm`, `mv`, `cp`, `tee`, `ln`, `dd`, `sed -i`) refusée dans `harness/`, `.git/` et `.claude/settings*.json` |
| N4 | Faux positifs du garde-fou | mineur | Réduits par N1 et N3 (lecture de `.git/`, texte de PR ou de commit passé par heredoc). Acceptés pour le reste : un agent ne touche jamais `.env` (sa création sera faite par `make bootstrap` au LOT-01) ; supprimer une branche distante revient au porteur ; une commande dont le texte cite `real-data` est refusée même si elle n'y accède pas |
| N5 | Formes d'IBAN non détectées (précédé d'un mot de type « AB12 », séparé par des points ou tabulations, pays hors table) | mineur | Accepté ; à réévaluer au LOT-03 avec les formats réels d'export |
| N6 | Autres contournements : alias Git ou `gh`, refspec à caractère générique, approbation de PR, appel direct de l'API par `curl` | mineur | Accepté (limite « commande obscurcie ») ; la parade est la protection de branche GitHub, à activer par le porteur |
| N7 | `check_tests.py --base <réf inexistante>` répond « NON EXÉCUTÉ » avec le code 0 | mineur | Ouvert : correctif d'une ligne, hors du périmètre autorisé (N1 à N3). Sans effet en CI, qui utilise la base par défaut |
| N8 | Le `Makefile` n'est pas soumis à confirmation | mineur | Ouvert : demande de modifier `.claude/settings.json`, hors du périmètre autorisé. Atténuation : la CI lance `make ci` et toute PR touchant le `Makefile` est visible en revue |
