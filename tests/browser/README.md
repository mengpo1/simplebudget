# Essais en navigateur (AD-030 Q6, AD-039 Q7-B)

Mesures ergonomiques, parcours Playwright, contrôles axe-core et générateur de données synthétiques de la
refonte de l'interface (UX-00 à UX-08). **Ils se lancent à la main** : ni la CI, ni le harnais, ni les hooks ne
les exécutent. Ils ne servent qu'à reproduire les mesures de `docs/DESIGN.md` §7 et §10.8 et à préparer la
réception manuelle (`docs/design/ux-08-reception.md`).

**Données** : tout est inventé (personnes, comptes, libellés, montants). Aucune donnée bancaire réelle, aucun
identifiant réel. Le mot de passe des personnes synthétiques, `essai-ux08-mot-de-passe`, ne vaut que sur une
base d'essai. Le générateur **efface** la base qu'on lui donne : il refuse toute base dont le nom ne finit pas
par `_essai` et ne s'exécute qu'avec l'option `--erase`. Ne jamais le diriger vers une base qui contient des
données réelles.

## Contenu

| Fichier | Rôle |
|---|---|
| `seed.php` | Base synthétique : un foyer de deux personnes (alice, bob), une personne seule (carol), une personne sans compte (dora), un administrateur (admin) ; 7 comptes dont un archivé ; environ 3 470 lignes sur 36 mois, dont environ 230 sans catégorie (les nombres varient avec la date) ; 37 imports ; deux crédits ; cinq actifs, dont un jamais valorisé ; remboursements de santé ; alertes. Tirages fixes ; « aujourd'hui » donné par `--today` (par défaut, la date du jour). `--demo` ajoute les situations de la réception (ci-dessous). Écrit aussi deux relevés CSV du compte joint dans `out/files/`. |
| `base.sh` | Crée la base, la remplit (`seed`), en garde une copie (`save`) et la remet (`restore`), dans le conteneur PostgreSQL de Docker Compose. |
| `lib.js` | Réglages communs : adresse de l'application, mot de passe synthétique, dossier des résultats, axe-core. |
| `screens.js` | 25 écrans × trois tailles (1440 × 900, 820 × 1180, 390 × 844 au toucher) : longueur en écrans, cibles (WCAG 2.5.8 avec ses exceptions d'espacement et d'équivalent), axe-core, tabulation et anneau de focus, tableaux en pile, débordement à huit largeurs (320 à 1 440 px), texte agrandi à 200 % et espacement du texte (1.4.12). |
| `tasks.js` | Les douze tâches de l'audit UX-00 et les variantes 2b et 11b : gestes, champs, chargements, défilement. Chaque parcours remet la base sauvegardée. |
| `categorise.js` | Les deux mesures de catégorisation de §7.2 : la file « À catégoriser » (gestes par libellé) et la recherche d'une catégorie (rang après trois lettres, pour chaque catégorie, sur une sortie et sur une entrée d'argent). |
| `rare.js` | États rares : personne sans compte, refus, adresses inconnues, recherches vides, périodes futures, filtres illisibles. |
| `controls.js` | Hauteur de chaque champ, liste et bouton de 17 écrans, replis ouverts, et de 7 états ouverts d'un geste (formulaire « Nouvelle opération » avec sa date remplie puis vide, « Filtres » du registre et période de Santé avec leurs dates vides puis remplies, une dépense de Santé ouverte), aux trois tailles : écarts à la cible (40 px, 44 px sous 1 024 px) et lignes de formulaire dont les contrôles n'ont pas la même hauteur ou le même bord inférieur (réception d'UX-08, REC-006). Chromium seul. |
| `menus.js` | Menus « Autres actions » de quatre écrans à 320, 390, 820 et 1 440 px, puis à 390 et 1 280 px au texte seul agrandi à 200 % : liste entière dans la fenêtre, aucun libellé coupé, page non élargie, et au clavier Entrée, Tab vers la première entrée, Échap qui ferme et rend le focus au bouton (réception d'UX-08, REC-007). Chromium seul. |
| `infos.js` | Chaque ⓘ de onze écrans à 1 440, 820 et 390 px, puis à 390 px au texte seul agrandi à 200 % : bouton non masqué, ouverture au clic (au toucher sous 1 024 px), bulle entière dans la fenêtre et texte non coupé, fermeture par un clic ailleurs et par un second clic, Entrée puis Échap au clavier avec le focus rendu au bouton (réception d'UX-08, J3). Seuls les ⓘ visibles sans rien ouvrir sont mesurés (23 des 28) : pas ceux du détail d'une dépense de Santé ou d'un crédit, ni « Vos crédits » (la personne de l'essai n'a aucun crédit). Chromium seul. |
| `amounts.js` | Tous les montants de seize écrans, comparés entre deux versions de l'application sur deux copies de la même base : aucun montant ne doit disparaître. |
| `fixtures/releve-essai-lignes-invalides.csv` | Relevé synthétique pour le compte courant d'Alice : trois lignes valides et cinq invalides (date impossible, montant illisible, débit et crédit à la fois, aucun montant, débit de signe contraire). |

Les résultats sont écrits dans `out/` (non versionné) : un fichier JSON par script, et des captures d'écran
pour les parcours.

## Versions exactes

| Outil | Version | Licence | Rôle |
|---|---|---|---|
| Node.js | 20 ou plus récent (essais faits avec 22.23.5) | MIT | exécution des scripts |
| `playwright` (npm) | 1.63.0, verrouillé dans `package-lock.json` | Apache-2.0 | pilotage du navigateur |
| `playwright-core` (npm) | 1.63.0, dépendance du précédent | Apache-2.0 | |
| `axe-core` (npm) | 4.14.1, verrouillé | MPL-2.0 | contrôles automatiques d'accessibilité, injectés dans la page testée |
| Chromium | celui de Playwright 1.63.0 (build 1243) | BSD | seul navigateur des mesures |
| PHP, Composer, Docker Compose, PostgreSQL 16 | ceux du dépôt (`README.md`, `compose.yaml`) | | application et base |

Ce sont des dépendances de développement limitées à ces essais : rien n'est ajouté à l'application, aucun
JavaScript applicatif. `npm audit` : 0 vulnérabilité connue au 2026-12-14. Les mesures n'ont été faites que dans
Chromium : WebKit de Playwright n'est pas Safari, et Firefox comme WebKit n'étaient pas installés dans
l'environnement des lots UX.

## Préparer

Depuis la racine du dépôt, l'application installée (`make bootstrap`) et la base démarrée
(`docker compose up -d db`) :

```sh
cd tests/browser
npm ci                          # versions exactes du package-lock.json
npx playwright install chromium # le navigateur de Playwright 1.63.0 (à faire une fois par machine)
cd ../..
sh tests/browser/base.sh seed --today=2026-12-14   # la base des mesures d'UX-08 ; sans --today : la date du jour
DB_DATABASE=simplebudget_essai APP_DEBUG=false php artisan serve --host=127.0.0.1 --port=8090 --no-reload
```

Les mesures dépendent aussi de la date réelle du jour où elles sont faites (mois en cours, périodes) : pour
retrouver les chiffres d'UX-08 au plus près, générer la base avec la date du jour de l'essai, ou le
2026-12-14 pour comparer avec les relevés de ce jour-là.

## Lancer

Dans un autre terminal, depuis `tests/browser` (l'application doit répondre à `SB_BASE_URL`) :

```sh
node screens.js            # environ 25 minutes ; ONLY=04-transactions,11-sante pour quelques écrans
node tasks.js              # environ 15 minutes ; ONLY=t1,t9 SIZES=O,P pour une partie
node categorise.js         # environ 10 minutes ; QUEUE=10 SIZES=O,T,P
node rare.js               # environ 5 minutes
node controls.js [libellé]  # environ 10 minutes ; ONLY=21-nouvelle-operation-date-vide pour un état
node menus.js [libellé]     # environ 2 minutes
node infos.js [libellé]     # environ 3 minutes
SB_REFERENCE_URL=http://127.0.0.1:8091 node amounts.js   # deux versions, sur deux copies de la même base
```

| Variable | Par défaut | Rôle |
|---|---|---|
| `SB_BASE_URL` | `http://127.0.0.1:8090` | adresse de l'application essayée |
| `SB_DB` | `simplebudget_essai` | base d'essai (nom finissant par `_essai`) |
| `SB_COMPOSE` | vide | arguments de `docker compose` pour une instance à part (`-p sb-essai --env-file .env.essai`) |
| `SB_SEED_IN` | `host` | `container` : générer la base dans le conteneur de l'application (instance Docker) |
| `SB_OUT` | `tests/browser/out` | dossier des résultats |
| `SB_PASSWORD` | `essai-ux08-mot-de-passe` | mot de passe des personnes synthétiques |
| `SB_REFERENCE_URL` | — | `amounts.js` : la version de référence |

La connexion est limitée à cinq essais par minute et par personne : `tasks.js` et `categorise.js` remettent la
base avant chaque parcours, ce qui efface aussi ce compteur ; après une série d'erreurs de connexion, attendre
une minute.

**Limites.** Ces scripts mesurent ce que voit Chromium : ils ne remplacent ni Safari, ni un vrai téléphone,
ni un lecteur d'écran, ni des utilisateurs. axe-core et les heuristiques des scripts ne prouvent pas la
conformité WCAG 2.2 AA. Les sélecteurs suivent l'interface d'UX-08 : un écran modifié peut demander d'adapter un
script, ce qui se voit à un parcours en échec (capture dans `out/captures/`). La procédure ci-dessous a été
vérifiée le 2026-12-14 depuis un clone propre, dans un conteneur Linux, pas sur un Mac ; l'image y a été
construite avec une copie du `Dockerfile` adaptée au mandataire réseau de cet environnement (le `Dockerfile` du
dépôt est construit tel quel par la CI).

## Instance de réception isolée, sur Mac

Pour les essais manuels de la fiche `docs/design/ux-08-reception.md`, sur le MacBook du porteur : une instance
**à part** (son propre dossier, son propre projet Docker, sa propre base et ses propres ports), avec des données
exclusivement synthétiques. Il faut **Docker Desktop** (Apple Silicon ou Intel) et `git` ; ni PHP ni Node ne
sont nécessaires pour l'instance elle-même.

**1. Récupérer la branche** de la PR (après sa fusion : `main`, sans `--branch`), dans un dossier neuf qui ne
touche à aucune autre copie :

```sh
git clone --branch claude/ux-08-finitions https://github.com/mengpo1/simplebudget.git ~/simplebudget-essai
cd ~/simplebudget-essai
```

**2. Régler l'instance**, dans un fichier qui lui est propre (`.env.essai`, ignoré par Git) :

```sh
cat > .env.essai <<EOF
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=http://localhost:8090
APP_PORT=8090
APP_BIND=127.0.0.1
DB_DATABASE=simplebudget_essai
DB_USERNAME=simplebudget
DB_PASSWORD=$(openssl rand -hex 16)
DB_PORT=55432
EOF
export SB_COMPOSE="-p sb-essai --env-file .env.essai" SB_SEED_IN=container SB_DB=simplebudget_essai
```

L'`export` vaut pour le terminal ouvert : le refaire dans chaque nouveau terminal, depuis `~/simplebudget-essai`.

**3. Installer et démarrer** (la première construction prend quelques minutes et demande un accès à Internet :
images Docker, paquets Debian, dépendances PHP) :

```sh
docker compose $SB_COMPOSE up -d --build --wait
```

**4. Initialiser les données de démonstration**, avec la date du jour et les situations de la réception :

```sh
sh tests/browser/base.sh seed --demo --today=$(date +%F)
```

`--demo` ajoute : deux actions de l'administrateur concernant Alice (avis « Actions récentes vous concernant »
de l'accueil) ; un remboursement de santé rattaché puis supprimé (dépense dite « 1 remboursement(s) non
compté(s) » dans Santé). Le reste est dans toute base : mois en cours partiel dans les graphiques (« mois non
terminé »), environ 230 opérations sans catégorie (le nombre varie avec la date) et la file « À catégoriser », comptes privés et joints, solde
d'ouverture inconnu (compte de Bob), compte titres jamais valorisé (patrimoine incomplet), compte archivé. Les
relevés du compte joint sont écrits dans `tests/browser/out/files/`, et le relevé à lignes invalides est
`tests/browser/fixtures/releve-essai-lignes-invalides.csv` (à importer sur « Compte courant Alice » : le profil
enregistré d'Alice le lit directement).

**5. Se connecter** sur http://localhost:8090, mot de passe `essai-ux08-mot-de-passe` pour tous :

| Identifiant | Profil |
|---|---|
| `alice` | membre du foyer Martin, titulaire de ses comptes privés, du compte joint et de l'épargne commune ; avis DF-023 et Santé « non pris en compte » avec `--demo` |
| `bob` | membre du même foyer ; son compte privé (solde d'ouverture inconnu), le compte joint |
| `carol` | personne seule, un compte privé : ne voit rien du foyer Martin |
| `dora` | personne sans aucun compte : écrans vides |
| `admin` | administrateur, sans compte : gestion des personnes |

**6. Réinitialiser les données**, à tout moment (retour à l'état juste après l'étape 4) :

```sh
sh tests/browser/base.sh restore
```

Pour repartir d'une base neuve (autre date, sans `--demo`…) : refaire l'étape 4.

**7. Arrêter l'instance** :

```sh
docker compose $SB_COMPOSE down        # arrête ; les données restent pour la prochaine fois
docker compose $SB_COMPOSE down -v     # arrête et efface la base d'essai
```

### Depuis un téléphone ou une tablette du réseau local

L'instance n'écoute d'abord que sur le Mac (`APP_BIND=127.0.0.1`). Le mot de passe des personnes synthétiques,
compte `admin` compris, est public (il est écrit ici) : ouvrir l'instance au réseau, c'est la donner à tout
appareil de ce réseau. Le faire seulement sur le réseau Wi-Fi de la maison, jamais sur un réseau public, et
seulement le temps des essais :

1. Trouver l'adresse du Mac : `ipconfig getifaddr en0` (par exemple `192.168.1.20`).
2. Dans `.env.essai`, mettre `APP_BIND=192.168.1.20` (cette adresse seulement) et
   `APP_URL=http://192.168.1.20:8090`, puis relancer : `docker compose $SB_COMPOSE up -d`. Si Docker refuse cette
   adresse, `APP_BIND=0.0.0.0` ouvre l'instance sur toutes les interfaces du Mac (VPN et autres réseaux
   compris). Si macOS demande d'autoriser les connexions entrantes de Docker, accepter : cette autorisation
   reste ensuite, elle se retire dans Réglages Système, Réseau, Coupe-feu.
3. Sur le téléphone ou la tablette, ouvrir `http://192.168.1.20:8090`.

La base PostgreSQL reste sur le Mac seul (`127.0.0.1:55432`), quel que soit `APP_BIND`. Ne rien ouvrir sur la box
ou le routeur (aucune redirection de port) : l'instance n'est pas faite pour être exposée sur Internet. La
connexion est en HTTP simple, ce qui suffit à des données synthétiques sur un réseau domestique, jamais à des
données réelles. **Les essais finis**, remettre `APP_BIND=127.0.0.1` et `APP_URL=http://localhost:8090` dans
`.env.essai`, puis arrêter l'instance (`docker compose $SB_COMPOSE down`) : elle redémarre sinon d'elle-même
avec Docker Desktop (`restart: unless-stopped`), avec les réglages qu'elle avait.

### Lancer les essais automatiques contre cette instance (facultatif)

Avec Node 20 ou plus récent sur le Mac :

```sh
cd tests/browser && npm ci && npx playwright install chromium
SB_BASE_URL=http://127.0.0.1:8090 node rare.js
```

`tasks.js` et `categorise.js` remettent la base entre deux parcours (`base.sh restore`) : ils fonctionnent
aussi contre cette instance, avec les variables de l'étape 2.
