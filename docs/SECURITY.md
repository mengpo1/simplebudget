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
| Dépendance compromise ou sous licence incompatible | Dépendances verrouillées, `composer audit` en CI, licences vérifiées en revue | LOT-01 |
| Données réelles dans les tests, les prompts ou le dépôt | Données synthétiques uniquement ; `real-data/` ignoré par Git et interdit aux agents ; détection des IBAN | LOT-00 |
| Erreur d'un agent de développement (push forcé, fusion, base de production, accès bancaire) | Protections du harnais ci-dessous | LOT-00 |

Limite assumée : l'administrateur **du serveur** (accès à la base, aux fichiers, à la clé applicative) peut
techniquement lire toutes les données. La confidentialité entre membres est garantie par l'application, pas
contre l'hébergeur. À détailler dans la documentation de déploiement (LOT-08).

## 1 bis. Mesures en place dans l'application (LOT-01)

| Mesure | Mise en œuvre | Tests |
|---|---|---|
| Aucune inscription publique ; pas de réinitialisation en libre-service | Fonctions Fortify non activées : les routes n'existent pas | `SignInTest` |
| Utilisateurs créés, désactivés, réinitialisés par un administrateur | Composant `Admin\Users` ; chaque action vérifie le rôle côté serveur ; mot de passe provisoire affiché une fois, à remplacer à la première connexion | `UserAdministrationTest` |
| Aucun privilège financier **direct** pour l'administrateur | Le rôle n'apparaît dans aucune règle d'accès aux comptes. Deux accès indirects subsistent : voir §3 | `AccountVisibilityTest`, `HomePageTest`, `UserAdministrationTest` |
| Isolation des comptes privés, agrégats compris | Filtre unique `VisibleToCurrentUser` sur comptes, transactions et virements ; rien n'est visible sans utilisateur authentifié ; un compte inaccessible répond comme un compte inexistant | `AccountVisibilityTest`, `TransferTest` |
| Limitation des tentatives | 5 par minute pour un identifiant depuis une adresse, et pour le code de double authentification | `SignInTest` |
| Compte désactivé | Refusé comme un mot de passe faux ; tout échec dure une seconde, quel qu'en soit le motif ; sessions supprimées et session courante fermée à la requête suivante | `SignInTest`, `UserAdministrationTest` |
| Sessions | En base, cookie `HttpOnly` et `SameSite=Lax`, identifiant régénéré à la connexion ; un changement de mot de passe ferme toutes les autres sessions ; `SESSION_SECURE_COOKIE=true` à régler derrière HTTPS | `SignInTest` |
| Double authentification facultative | TOTP et codes de secours (Fortify), activation après nouvelle saisie du mot de passe ; secrets chiffrés en base | `TwoFactorTest` |
| Base de test dédiée | Avant toute remise à zéro, `tests/TestCase.php` refuse une base dont le nom ne finit pas par `_test`, un autre moteur que PostgreSQL et une configuration mise en cache | `TestDatabaseGuardTest` |
| Conteneur | Toujours en mode production sans page de débogage ; n'écoute que sur la machine (`127.0.0.1`) sauf réglage explicite ; refuse de démarrer sans clé d'application | job `docker` de la CI |
| Dépendances | Versions verrouillées ; `composer audit` en CI ; licences vérifiées en revue (MIT, BSD, Apache-2.0) | job `checks` de la CI |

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
  sécurité, et il n'interprète pas le shell. Lui échappent notamment :
  - un script intermédiaire ou un interpréteur (fichier écrit puis exécuté, `python3 -c`, `php -r`, `artisan tinker`) ;
  - les commandes Git qui réécrivent des fichiers suivis (`git checkout <réf> -- harness`, `git restore`,
    `git stash`, `git apply`, `git reset --hard`) ;
  - une suppression ou une écriture indirecte (`find … -delete`, `… | xargs rm`, boucle sur une variable, motif
    comme `rm .claude/*.json` ou `cat */*`) ;
  - les programmes hors de la liste surveillée (`truncate`, `ln`, `dd`, `unlink`, `install`, `rsync`, `tar`) et
    un programme précédé d'un autre mot que `sudo` (`env`, `command`, `time`, `nohup`, `sudo -u …`) ;
  - un changement de répertoire qu'il ne suit pas (`pushd`, `cd` dans `{ … }` ou dans une condition, chemin
    contenant une variable, commande placée dans une substitution après un `cd`) ;
  - les alias Git ou `gh`, et un heredoc entre apostrophes qui alimente un shell non nommé sur sa ligne d'ouverture ;
  - `.github/workflows/` et le `Makefile`, sans protection côté shell.
- Faux positifs connus et parades : citer `.git/config` ou `.git/hooks`, même en lecture (utiliser
  `git config --get`) ; écrire ou supprimer, après un `cd`, un chemin relatif homonyme d'un chemin protégé
  (chemin absolu) ; `git commit` ou `git push` après un `cd` vers un autre dépôt quand le répertoire de départ
  est sur `main` (`git -C`) ; `chmod` numérique sur `harness/` (`chmod +x`) ; texte citant une commande
  interdite ou comptant plus de 200 substitutions ou accents graves (le passer par un heredoc entre apostrophes,
  `<<'EOF'`, sur une ligne qui ne nomme pas de shell : son corps n'est pas analysé, alors qu'un heredoc sans
  apostrophes est lu comme des commandes).
- Le plus sûr reste de conserver les relevés réels hors du dépôt ; `real-data/` n'est qu'une commodité.
- **Administrateur applicatif** : son rôle n'ouvre aucun compte, mais il gère les accès. Il peut (a) se
  rattacher lui-même à un foyer, et voir alors ses comptes joints ; (b) réinitialiser le mot de passe d'une
  personne, retirer sa double authentification, puis se connecter à sa place. Le second point est inhérent à
  une récupération d'accès sans courriel (DF-025). Aucune de ces actions n'est encore tracée ni signalée à
  l'intéressé : décision du porteur attendue (journal visible, alerte, ou limite acceptée).
- **Virement dont une ligne est invisible** : refuser à un membre de défaire un virement dont l'autre ligne est
  sur le compte privé d'un autre lui apprend qu'une telle ligne existe. Aucun écran n'y donne accès au LOT-01 ;
  la règle doit être tranchée avant le LOT-02 (FINANCE.md §5).
- Déploiement : images Docker référencées par étiquette et non par empreinte ; sauvegarde, restauration et
  réglages fins du reverse proxy au LOT-08.
- `main` local : `git rebase`, `reset`, `pull` et `branch -f` ne sont pas filtrés ; seul le push l'est.
- Le garde-fou refuse toute fusion par un agent et n'a pas de mécanisme d'autorisation ponctuelle : une fusion
  explicitement demandée par le porteur passe par un script que le garde-fou n'inspecte pas (cas de la PR du
  LOT-00), ou est faite par le porteur lui-même.
- Les hooks Git sont locaux : ils exigent `make bootstrap` et peuvent être désactivés par quiconque contrôle le
  poste. La protection réelle de `main` passe par les règles de branche GitHub, **non configurées** (à activer
  par le porteur : PR obligatoire, force-push et suppression interdits, contrôle `ci` requis).
- La détection de secrets repose sur des motifs et ne lit que l'arbre courant, pas l'historique Git : un
  secret sans forme reconnaissable passe. Un outil dédié (gitleaks) pourra s'y ajouter en CI.
- `check_tests.py` ne voit pas un test réécrit avec autant de cas et d'assertions mais moins exigeants, ni un
  test désactivé par une condition (`if (false)`), un `return null;`, un `return` placé sur la ligne de
  l'accolade, un bloc `/** … */` détourné, une méthode rendue `private` ou, en Python, des triples guillemets.
  À l'inverse, un `/* … */` d'une ligne ou un `return;` nu ajouté dans un fichier de test est signalé et demande
  une dérogation. La revue indépendante reste nécessaire.
- Les agents de revue conservent l'outil Bash pour exécuter les tests ; leur lecture seule porte sur les outils
  d'édition.
- Réseau pendant les tests applicatifs : le client HTTP de Laravel refuse toute requête non simulée
  (`Http::preventStrayRequests()` dans `tests/TestCase.php`) ; cURL et Guzzle sont dirigés vers un port local
  fermé par `phpunit.xml`. Non couvert : un code qui ouvrirait lui-même une socket ou un flux PHP ; il n'en
  existe pas, et la revue y veille (`NetworkIsolationTest`).
- Sans `shellcheck`, le lint shell se limite à la syntaxe et l'indique ; les scripts passent `shellcheck` 0.11
  (vérifié hors CI le 2026-11-30).

## 4. Constats de la revue indépendante du LOT-00

Revues menées par `qa-security-reviewer` (jamais l'auteur du code) : une revue complète (« non prêt », corrigée),
une contre-vérification (« prêt » sous réserve de N1 à N8), puis des contre-vérifications ciblées des correctifs
de N1 à N3, autorisés par le porteur. La première a trouvé deux régressions introduites par ces correctifs
(R1, R2) et des équivalents ordinaires non couverts (R3) ; ils ont été corrigés et la suivante conclut « prêt »,
sans constat bloquant ni important. « Corrigé » signifie : sur les formes signalées, avec tests de régression ;
les formes qui échappent encore sont listées en §3.

| ID | Constat | Gravité | Traitement |
|---|---|---|---|
| N1 | Fusion ou push non vus sous trois formes : option entre `pr` et `merge`, commande entre accents graves, `$(…)` contenant une parenthèse | important | **Corrigé** : la sous-commande de `gh pr` est cherchée après ses options ; le contenu des substitutions de commande est analysé où qu'il se trouve |
| N2 | Test mis en commentaire ou neutralisé par un `return` non signalé | important | **Corrigé** : les lignes commentées ne comptent plus ; un commentaire de bloc ou un `return` nu (suivi ou non d'un commentaire) ajouté dans un test est signalé |
| N3 | Hooks ou garde-fou désactivables par le shell | important | **Corrigé** : règle `core.hooksPath` évaluée commande par commande ; `git config --edit` et `--remove-section` refusés ; écriture, suppression ou retrait de droits par les formes courantes du shell (redirection, `rm`, `mv`, `cp`, `tee`, `chmod`, `sed -i`, `perl -i`) refusés dans `harness/`, `.git/`, `.claude/settings*.json` et sur `.claude` |
| R1 | Régression de N1 : corps de heredoc écartés trop largement (heredoc sans apostrophes, shell nommé par son chemin) | important | **Corrigé** : seul le corps d'un heredoc entre apostrophes est écarté, sauf si sa ligne d'ouverture nomme un shell |
| R2 | Régression de N3 : après un `cd`, le répertoire de départ n'était plus contrôlé (sous-shell, `cd` raté) | important | **Corrigé** : un `cd` ajoute un répertoire candidat ; chaque règle est évaluée sur tous les candidats et la plus stricte l'emporte |
| R3 | Équivalents ordinaires de N3 non couverts (`chmod -x`, `sed -i ''`, suppression de `.claude`, accès à `.git/`) | important | **Corrigé** pour ces formes. Les programmes plus rares (`truncate`, `ln`, `dd`, `unlink`) et les préfixes autres que `sudo`, un temps couverts sans test, ont été retirés plutôt que testés : limite listée en §3, à rétablir sur décision du porteur |
| N4 | Faux positifs du garde-fou | mineur | Accepté. Un agent ne touche jamais `.env` (sa création sera faite par `make bootstrap` au LOT-01) ; supprimer une branche distante revient au porteur ; une commande dont le texte cite `real-data`, `.git/config` ou `.git/hooks` est refusée même si elle n'y accède pas. Parades en §3 |
| N5 | Formes d'IBAN non détectées (précédé d'un mot de type « AB12 », séparé par des points ou tabulations, pays hors table) | mineur | Accepté ; à réévaluer au LOT-03 avec les formats réels d'export |
| N6 | Autres contournements : alias Git ou `gh`, refspec à caractère générique, approbation de PR, appel direct de l'API par `curl` | mineur | Accepté (limite « commande obscurcie ») ; la parade est la protection de branche GitHub, à activer par le porteur |
| N7 | `check_tests.py --base <réf inexistante>` répondait « NON EXÉCUTÉ » avec le code 0 | mineur | **Corrigé** au LOT-01 : erreur avec le code 2 |
| N8 | Le `Makefile` n'était pas soumis à confirmation | mineur | **Corrigé** au LOT-01 : ajouté aux règles `ask` |
