# UX-00 — mesures de départ de l'interface

Point de départ chiffré des critères de réception de la refonte (`docs/DESIGN.md` §7). Ces mesures décrivent
l'interface de la version `1.0.0-rc.1` **avant** les lots UX-01 à UX-08. Elles sont refaites à la fin de chaque
lot pour ses écrans, et toutes au lot UX-08, de la même façon.

**Conditions de mesure** (audit UX-00, décembre 2026) :

- installation isolée, construite depuis le commit `935c44e` de `main`, avec sa propre base ; rien n'a été
  observé sur une installation de production ;
- **données entièrement synthétiques** : un foyer inventé de deux personnes, une personne seule, un compte
  neuf vide et un administrateur ; 7 comptes dont un archivé ; 3 571 opérations sur 35 mois, dont 263 sans
  catégorie ; 60 catégories initiales et quatre personnalisées ; 37 imports ; deux crédits, cinq actifs,
  64 remboursements de santé, 27 alertes ouvertes. Les libellés cités plus bas sont inventés ;
- navigateur Chromium sans écran, piloté par un script, à trois tailles de fenêtre : ordinateur 1440 × 900,
  tablette 820 × 1180, téléphone 390 × 844 (au toucher) ;
- les écrans sont nommés par leur numéro d'ordre dans la série de captures (`02-accueil`, `04-transactions`…).

**Limites** : un seul navigateur, aucun appareil réel ni lecteur d'écran ; les décomptes de gestes sont ceux du
chemin le plus court suivi par un script ; la hauteur défilée est un modèle (amener la cible au centre de la
fenêtre) qui sous-estime ; aucun temps humain n'est mesuré. Les scripts de mesure, le générateur du jeu
synthétique et les captures ne sont pas dans le dépôt (`docs/DESIGN.md` §8 et §9).

## 1. Écrans : longueur, densité, cibles, structure

### 1.1 Longueur, débordement, densité

Par écran et par format (O = ordinateur, T = tablette, P = téléphone). « Écrans » : hauteur de page ÷ hauteur de fenêtre.
« Déb. » : débordement horizontal de la page en px (0 = aucun). « Inter. » : éléments interactifs visibles. « Tabl. » : nombre de tableaux /
colonnes du plus large / lignes au total. « Form. » : formulaires ouverts d’emblée dans le contenu (celui de la déconnexion, dans l’en-tête, n’est pas compté) / champs visibles de la page. « Mots » : mots de texte dans la première fenêtre.

| Écran | Écrans O / T / P | Déb. O / T / P | Menu | Inter. O / T / P | Tabl. (O) | Form. (O) | Mots O / T / P | Chargement O (ms) |
|---|---|---|---|---|---|---|---|---|
| 01-connexion | 1,0 / 1,0 / 1,0 | 0 / 0 / 0 | 0 | 4 / 4 / 4 | 0 / 0 / 0 | 1 / 3 | 51 / 51 / 51 | 847 |
| 02-accueil | 3,1 / 2,9 / 7,0 | 0 / 0 / 0 | 15 | 51 / 51 / 51 | 2 / 4 / 11 | 0 / 5 | 202 / 198 / 97 | 1075 |
| 03-comptes | 1,5 / 1,2 / 2,7 | 0 / 0 / 0 | 15 | 42 / 42 / 42 | 1 / 5 / 4 | 1 / 6 | 155 / 183 / 60 | 869 |
| 04-transactions | 9,5 / 8,2 / 20,6 | 0 / 94 / 0 | 15 | 407 / 407 / 404 | 1 / 7 / 50 | 3 / 68 | 114 / 114 / 34 | 927 |
| 05-imports | 2,7 / 3,0 / 7,9 | 0 / 0 / 0 | 15 | 43 / 43 / 43 | 2 / 7 / 21 | 1 / 2 | 185 / 185 / 80 | 883 |
| 06-import-detail | 3,3 / 3,5 / 12,1 | 0 / 0 / 0 | 15 | 20 / 20 / 20 | 2 / 6 / 44 | 0 / 1 | 173 / 195 / 84 | 891 |
| 07-virements | 1,0 / 1,0 / 1,8 | 0 / 0 / 0 | 15 | 22 / 22 / 22 | 1 / 5 / 4 | 0 / 0 | 175 / 175 / 114 | 892 |
| 08-categories | 3,8 / 3,0 / 9,1 | 0 / 0 / 0 | 15 | 148 / 148 / 148 | 2 / 3 / 63 | 1 / 4 | 156 / 174 / 94 | 873 |
| 09-analyses | 5,2 / 3,9 / 13,6 | 0 / 4 / 0 | 15 | 148 / 148 / 148 | 4 / 6 / 54 | 0 / 9 | 170 / 239 / 62 | 959 |
| 10-charges | 4,2 / 3,8 / 11,0 | 0 / 255 / 0 | 15 | 115 / 115 / 115 | 2 / 8 / 24 | 0 / 1 | 262 / 238 / 120 | 1034 |
| 11-sante | 9,5 / 7,6 / 21,5 | 0 / 0 / 0 | 15 | 153 / 153 / 153 | 2 / 9 / 44 | 0 / 13 | 251 / 235 / 95 | 1006 |
| 12-credits | 1,2 / 1,1 / 3,0 | 0 / 0 / 0 | 15 | 22 / 22 / 22 | 1 / 10 / 2 | 0 / 0 | 472 / 488 / 163 | 929 |
| 13-patrimoine | 6,6 / 5,2 / 13,8 | 0 / 0 / 0 | 15 | 76 / 76 / 76 | 9 / 6 / 58 | 0 / 3 | 258 / 258 / 149 | 975 |
| 14-foyer | 2,2 / 2,0 / 4,1 | 0 / 0 / 0 | 15 | 19 / 19 / 19 | 2 / 5 / 6 | 0 / 1 | 218 / 258 / 138 | 954 |
| 15-exports | 1,0 / 1,0 / 1,9 | 0 / 0 / 0 | 15 | 19 / 19 / 19 | 0 / 0 / 0 | 1 / 0 | 188 / 188 / 113 | 851 |
| 16-alertes | 4,3 / 7,5 / 9,2 | 0 / 0 / 0 | 15 | 93 / 93 / 93 | 1 / 6 / 18 | 0 / 1 | 244 / 188 / 111 | 869 |
| 17-profil-securite | 1,3 / 1,1 / 2,1 | 0 / 0 / 0 | 15 | 22 / 22 / 22 | 1 / 4 / 2 | 2 / 3 | 135 / 175 / 49 | 845 |
| 18-administration-utilisateurs | 1,6 / 1,5 / 3,1 | 0 / 0 / 0 | 16 | 44 / 44 / 44 | 1 / 6 / 5 | 2 / 9 | 174 / 173 / 101 | 874 |
| 19-accueil-compte-neuf | 1,0 / 1,0 / 1,1 | 0 / 0 / 0 | 15 | 19 / 19 / 19 | 0 / 0 / 0 | 0 / 0 | 74 / 74 / 74 | 857 |
| 20-comptes-compte-neuf | 1,0 / 1,0 / 1,5 | 0 / 0 / 0 | 15 | 22 / 22 / 22 | 0 / 0 / 0 | 1 / 4 | 101 / 101 / 45 | 852 |
| 21-transactions-compte-neuf | 1,0 / 1,0 / 1,7 | 0 / 0 / 0 | 15 | 30 / 30 / 30 | 0 / 0 / 0 | 0 / 11 | 63 / 63 / 39 | 860 |
| 22-imports-compte-neuf | 1,0 / 1,0 / 1,0 | 0 / 0 / 0 | 15 | 18 / 18 / 18 | 0 / 0 / 0 | 0 / 0 | 41 / 41 / 41 | 857 |
| 23-analyses-compte-neuf | 1,0 / 1,0 / 1,0 | 0 / 0 / 0 | 15 | 18 / 18 / 18 | 0 / 0 / 0 | 0 / 0 | 34 / 34 / 34 | 925 |
| 24-alertes-compte-neuf | 1,0 / 1,0 / 1,0 | 0 / 0 / 0 | 15 | 18 / 18 / 18 | 0 / 0 / 0 | 0 / 1 | 74 / 74 / 74 | 881 |
| 25-accueil-carol | 2,2 / 2,1 / 4,7 | 0 / 0 / 0 | 15 | 37 / 37 / 37 | 1 / 4 / 1 | 0 / 2 | 176 / 169 / 80 | 918 |

### 1.2 Où commence le contenu

Hauteur de l’en-tête (menu compris) et sa part de la première fenêtre ; position de la première ligne du premier tableau de données et de la
première tuile chiffrée, en écrans depuis le haut de la page (1,0 = juste sous la première fenêtre) ; lignes de tableau entièrement visibles sans défiler.

| Écran | En-tête O / T / P (px) | Part de la fenêtre O / T / P | 1re ligne de tableau O / T / P (écrans) | Lignes visibles d’emblée O / T / P | 1re tuile chiffrée O / T / P (écrans) |
|---|---|---|---|---|---|
| accueil | 92 / 161 / 338 | 10 % / 14 % / 40 % | 2,15 / 2,22 / 4,80 | 0 / 0 / 0 | 0,80 / 0,76 / 1,59 |
| comptes | 92 / 161 / 338 | 10 % / 14 % / 40 % | 0,24 / 0,24 / 0,50 | 4 / 4 / 2 | — / — / — |
| transactions | 92 / 161 / 338 | 10 % / 14 % / 40 % | 1,14 / 1,05 / 2,79 | 0 / 0 / 0 | — / — / — |
| imports | 92 / 161 / 338 | 10 % / 14 % / 40 % | 0,55 / 0,49 / 1,11 | 3 / 4 / 0 | — / — / — |
| virements | 92 / 161 / 338 | 10 % / 14 % / 40 % | 0,41 / 0,37 / 0,81 | 4 / 4 / 0 | — / — / — |
| categories | 92 / 161 / 338 | 10 % / 14 % / 40 % | 0,58 / 0,57 / 1,18 | 8 / 11 / 0 | — / — / — |
| analyses | 92 / 161 / 338 | 10 % / 14 % / 40 % | 0,71 / 0,62 / 1,37 | 5 / 8 / 0 | — / — / — |
| charges | 92 / 161 / 338 | 10 % / 14 % / 40 % | 0,44 / 0,41 / 0,86 | 5 / 4 / 0 | — / — / — |
| sante | 92 / 161 / 338 | 10 % / 14 % / 40 % | 0,97 / 1 / 2,27 | 0 / 0 / 0 | 0,63 / 0,58 / 1,22 |
| credits | 92 / 161 / 338 | 10 % / 14 % / 40 % | 0,59 / 0,54 / 1,18 | 2 / 2 / 0 | — / — / — |
| patrimoine | 92 / 161 / 338 | 10 % / 14 % / 40 % | 0,88 / 0,89 / 1,82 | 2 / 2 / 0 | 0,61 / 0,56 / 1,20 |
| foyer | 92 / 161 / 338 | 10 % / 14 % / 40 % | 1,36 / 1,26 / 2,59 | 0 / 0 / 0 | 0,90 / 0,78 / 1,49 |
| exports | 92 / 161 / 338 | 10 % / 14 % / 40 % | — / — / — | 0 / 0 / 0 | — / — / — |
| alertes | 92 / 161 / 338 | 10 % / 14 % / 40 % | 0,42 / 0,39 / 0,77 | 2 / 1 / 0 | — / — / — |
| profil-securite | 92 / 161 / 338 | 10 % / 14 % / 40 % | 1,05 / 0,90 / 1,63 | 0 / 1 / 0 | — / — / — |

### 1.3 Débordement horizontal selon la largeur de la fenêtre

Navigateur d’ordinateur redimensionné, hauteur 900 px ; débordement de la page en px à chaque largeur (0 = aucun). La feuille de style n’a qu’un seuil,
640 px (40rem) : en dessous, les tableaux passent en blocs empilés.

| Écran | 360 | 390 | 480 | 600 | 640 | 641 | 700 | 768 | 820 | 900 | 1000 | 1024 | 1100 | 1200 | 1280 | 1366 | 1440 |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| accueil | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| comptes | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| transactions | · | · | · | · | · | 273 | 214 | 146 | 94 | 14 | · | · | · | · | · | · | · |
| imports | · | · | · | · | · | 35 | · | · | · | · | · | · | · | · | · | · | · |
| virements | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| categories | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| analyses | · | · | · | · | · | 183 | 124 | 56 | 4 | · | · | · | · | · | · | · | · |
| charges | · | · | · | · | · | 434 | 375 | 307 | 255 | 175 | 75 | 51 | · | · | · | · | · |
| sante | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| credits | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| patrimoine | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| foyer | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| exports | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| alertes | · | · | · | · | · | 176 | 117 | 49 | · | · | · | · | · | · | · | · | · |
| profil-securite | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |

Conteneurs à défilement horizontal (`.scroll`) dont le contenu dépasse :

- `desktop/11-sante` : 2 conteneur(s) à défilement horizontal sur 2 débordent — div « Date Libellé Compte Payé Remboursé Attendu Reste à » : 1128 px dans 1014 px ; div « Date Libellé Compte Organisme Reçu Non imputé Prop » : 1125 px dans 1014 px
- `desktop/12-credits` : 1 conteneur(s) à défilement horizontal sur 1 débordent — div « Crédit Compte Capital restant dû retenu Capital re » : 2504 px dans 1014 px
- `tablet/11-sante` : 2 conteneur(s) à défilement horizontal sur 2 débordent — div « Date Libellé Compte Payé Remboursé Attendu Reste à » : 1128 px dans 746 px ; div « Date Libellé Compte Organisme Reçu Non imputé Prop » : 1125 px dans 746 px
- `tablet/12-credits` : 1 conteneur(s) à défilement horizontal sur 1 débordent — div « Crédit Compte Capital restant dû retenu Capital re » : 2504 px dans 746 px
- `tablet/13-patrimoine` : 3 conteneur(s) à défilement horizontal sur 9 débordent — div « Actif Nature Appartenance Suivi Valeur au 06/12/20 » : 886 px dans 746 px ; div « Compte d'épargne Versements Retraits Intérêts réel » : 828 px dans 746 px ; div « Compte d'épargne Versements Retraits Intérêts réel » : 871 px dans 746 px
- `phone/11-sante` : 1 conteneur(s) à défilement horizontal sur 2 débordent — div « 21/11/2026 VIR SEPA MUTUELLE HARMONIE EXEMPLE REMB » : 410 px dans 316 px
- `phone/12-credits` : 1 conteneur(s) à défilement horizontal sur 1 débordent — div « Prêt auto Banque Exemple Compte courant Alice 12 9 » : 1012 px dans 316 px

Pages qui débordent dans les trois formats capturés :

- `tablet/04-transactions` : la page fait 914 px pour une fenêtre de 820 px (+94 px) ; élément le plus large : table « Date ▼ Libellé Compte Catégorie Nature Montant Act » → 914 px
- `tablet/09-analyses` : la page fait 824 px pour une fenêtre de 820 px (+4 px) ; élément le plus large : table « Catégorie Novembre 2026 Décembre 2026 (incomplète) » → 824 px
- `tablet/10-charges` : la page fait 1075 px pour une fenêtre de 820 px (+255 px) ; élément le plus large : table « Nom Catégorie et compte Fréquence Dernier montant  » → 1075 px

### 1.4 Texte et cibles tactiles

« Plus petit » : plus petite taille de police affichée (px) et son exemple. « < 12 px » et « < 14 px » : nombre de caractères affichés sous ces tailles (ordinateur).
Cibles tactiles (téléphone) : éléments interactifs visibles, dont ceux de moins de 24×24 px et de moins de 44×44 px (la case à cocher est mesurée avec son libellé quand il l’enveloppe).

| Écran | Plus petit (O) | Exemple | < 12 px | < 14 px | Cibles (P) | < 24×24 | < 44×44 | Exemples < 24×24 |
|---|---|---|---|---|---|---|---|---|
| 01-connexion | 14,4 | p.hint « Sans effet pour un compte protégé | 0 | 0 | 4 | 0 | 3 |  |
| 02-accueil | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 90 | 51 | 25 | 50 | a 127×17; a 137×20; a 27×17 |
| 03-comptes | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 64 | 42 | 4 | 40 | a 100×20; a 142×20; a 164×20; a 96×20 |
| 04-transactions | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 71 | 404 | 94 | 397 | a 48×20; input[type=checkbox] 13×13 |
| 05-imports | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 79 | 43 | 21 | 43 | a 43×20; a 74×20 |
| 06-import-detail | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 371 | 20 | 1 | 20 | a 112×17 |
| 07-virements | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 47 | 22 | 1 | 22 | a 84×17 |
| 08-categories | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 69 | 148 | 92 | 148 | button[type=button] 58×22; button[type=button] 75×22 |
| 09-analyses | 11,0 | text « 0 € » | 159 | 539 | 148 | 121 | 148 | a 46×18; a 50×20; a 84×20 |
| 10-charges | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 169 | 115 | 8 | 115 | a 182×20; a 196×20; a 210×20; a 242×20; a 88×20 |
| 11-sante | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 136 | 153 | 44 | 153 | a 115×20 |
| 12-credits | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 180 | 22 | 0 | 22 |  |
| 13-patrimoine | 11,0 | text « 0 € » | 191 | 884 | 76 | 46 | 74 | a 22×75; a 250×18; a 49×17; a 63×18 |
| 14-foyer | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 147 | 19 | 0 | 19 |  |
| 15-exports | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 23 | 19 | 1 | 18 | a 93×20 |
| 16-alertes | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 62 | 93 | 36 | 85 | a 235×20; button[type=button] 21×24 |
| 17-profil-securite | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 49 | 22 | 0 | 22 |  |
| 18-administration-utilisateurs | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 57 | 44 | 0 | 43 |  |
| 19-accueil-compte-neuf | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 23 | 19 | 1 | 18 | a 137×20 |
| 20-comptes-compte-neuf | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 23 | 22 | 0 | 21 |  |
| 21-transactions-compte-neuf | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 23 | 30 | 0 | 27 |  |
| 22-imports-compte-neuf | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 23 | 18 | 0 | 17 |  |
| 23-analyses-compte-neuf | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 23 | 18 | 0 | 17 |  |
| 24-alertes-compte-neuf | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 23 | 18 | 0 | 18 |  |
| 25-accueil-carol | 12,8 | footer.version « SimpleBudget 1.0.0-rc.1 » | 0 | 57 | 37 | 15 | 36 | a 127×17; a 137×20; a 27×17 |

### 1.5 Structure et noms accessibles

Titres visibles (h1 / h2 / h3) et sauts de niveau ; repères présents (E = `header`, N = `nav`, M = `main`, P = `footer`) ; lien d’évitement ;
champs sans nom accessible ; boutons ou liens sans texte ; tableaux sans aucune cellule d’en-tête / sans `caption` / total ; cellules `th` portant `scope` ;
SVG sans alternative / total ; libellés de lien identiques menant à des cibles différentes (dans le contenu). Mesuré en ordinateur ; les mêmes gabarits servent aux trois formats.

| Écran | Titre de page | h1 / h2 / h3 | Sauts | Repères | Évitement | Champs sans nom | Sans texte | Tableaux sans en-tête / sans caption / total | th scope | SVG sans alt. / total | Liens homonymes |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 01-connexion | Connexion — SimpleBudget | 1 / 0 / 0 | 0 | M | non | 0 | 0 | 0 / 0 / 0 | 0 | 0 / 0 | — |
| 02-accueil | Tableau de bord — SimpleBudget | 1 / 4 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 2 / 2 | 0 | 0 / 0 | voir les opérations (2 cibles); voir (3 cibles) |
| 03-comptes | Comptes — SimpleBudget | 1 / 2 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 1 / 1 | 0 | 0 / 0 | — |
| 04-transactions | Transactions — SimpleBudget | 1 / 2 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 1 / 1 | 0 | 0 / 0 | suivre (43 cibles) |
| 05-imports | SimpleBudget — SimpleBudget | 1 / 3 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 2 / 2 | 0 | 0 / 0 | détail (20 cibles) |
| 06-import-detail | SimpleBudget — SimpleBudget | 1 / 1 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 2 / 2 | 0 | 0 / 0 | — |
| 07-virements | SimpleBudget — SimpleBudget | 1 / 1 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 1 / 1 | 0 | 0 / 0 | — |
| 08-categories | Catégories — SimpleBudget | 1 / 3 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 2 / 2 | 0 | 0 / 0 | — |
| 09-analyses | Analyses — SimpleBudget | 1 / 7 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 4 / 4 | 0 | 0 / 2 | 0,00 € (36 cibles); 63,12 € (2 cibles); 60,00 € (3 cibles) |
| 10-charges | Charges et abonnements — SimpleBudget | 1 / 1 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 2 / 2 | 0 | 0 / 0 | — |
| 11-sante | Santé et remboursements — SimpleBudget | 1 / 3 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 2 / 2 | 0 | 0 / 0 | voir l'opération (43 cibles) |
| 12-credits | Crédits — SimpleBudget | 1 / 1 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 1 / 1 | 0 | 0 / 0 | — |
| 13-patrimoine | Patrimoine — SimpleBudget | 1 / 6 / 5 | 0 | ENMP | non | 0 | 0 | 0 / 9 / 9 | 0 | 0 / 2 |  (13 cibles) |
| 14-foyer | Foyer — SimpleBudget | 1 / 3 / 4 | 0 | ENMP | non | 0 | 0 | 0 / 2 / 2 | 0 | 0 / 0 | — |
| 15-exports | Exports — SimpleBudget | 1 / 3 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 0 / 0 | 0 | 0 / 0 | — |
| 16-alertes | Alertes — SimpleBudget | 1 / 0 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 1 / 1 | 0 | 0 / 0 | voir les opérations concernées (18 cibles) |
| 17-profil-securite | Sécurité — SimpleBudget | 1 / 3 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 1 / 1 | 0 | 0 / 0 | — |
| 18-administration-utilisateurs | Utilisateurs — SimpleBudget | 1 / 2 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 1 / 1 | 0 | 0 / 0 | — |
| 19-accueil-compte-neuf | Tableau de bord — SimpleBudget | 1 / 1 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 0 / 0 | 0 | 0 / 0 | — |
| 20-comptes-compte-neuf | Comptes — SimpleBudget | 1 / 1 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 0 / 0 | 0 | 0 / 0 | — |
| 21-transactions-compte-neuf | Transactions — SimpleBudget | 1 / 0 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 0 / 0 | 0 | 0 / 0 | — |
| 22-imports-compte-neuf | SimpleBudget — SimpleBudget | 1 / 1 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 0 / 0 | 0 | 0 / 0 | — |
| 23-analyses-compte-neuf | Analyses — SimpleBudget | 1 / 0 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 0 / 0 | 0 | 0 / 0 | — |
| 24-alertes-compte-neuf | Alertes — SimpleBudget | 1 / 0 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 0 / 0 | 0 | 0 / 0 | — |
| 25-accueil-carol | Tableau de bord — SimpleBudget | 1 / 4 / 0 | 0 | ENMP | non | 0 | 0 | 0 / 1 / 1 | 0 | 0 / 0 | voir les opérations (2 cibles); voir (3 cibles) |

Le repère `nav` porte un nom accessible (`aria-label`) : non. Langue déclarée de la page : `fr`.

### 1.6 Lignes du registre

Liste par défaut de 50 opérations (écran `04-transactions`), pour trois périmètres. Hauteurs en px, ordinateur / tablette / téléphone.
« Par fenêtre » : hauteur de la fenêtre ÷ hauteur médiane d'une ligne ; ce n'est pas le nombre de lignes visibles d'emblée, qui est de zéro (§1.2).
« Éléments par ligne » : éléments actionnables d'une ligne, en moyenne.

| Périmètre | Hauteur médiane O / T / P | Hauteur, de la plus basse à la plus haute O / T / P | Par fenêtre O / T / P | Hauteur du tableau O / T / P | Éléments par ligne |
|---|---|---|---|---|---|
| Tous les comptes | 140 / 164 / 302 | 68–212 / 68–212 / 230–374 | 6,4 / 7,2 / 2,8 | 7147 / 8059 / 14483 | 5,1 |
| Un compte privé | 116 / 140 / 278 | 92–140 / 92–164 / 230–302 | 7,7 / 8,4 / 3 | 5899 / 7051 / 13715 | 4,6 |
| Un compte joint | 116 / 212 / 302 | 68–164 / 68–236 / 230–374 | 7,7 / 5,6 / 2,8 | 6163 / 10411 / 15443 | 5,7 |

Les 47 tableaux des vues de l'application (comptés dans le code, 20 fichiers) passent tous en blocs empilés sous 640 px, sans en-tête ni libellé
par cellule : c'est le « 47 » des critères de réception.

## 2. Douze tâches courantes : gestes et défilements

### 2.1 Décomptes

Par tâche, ordinateur (O) puis téléphone (P). Clics = clics ou touchers sur un lien, un bouton, une case ; Choix = valeur prise dans une liste (deux gestes chacune) ;
Gestes = clics + 2 × choix ; Champs = champs saisis (texte, montant, date, fichier) ; Charg. = chargements de page ; A-R = allers-retours serveur sans chargement (Livewire) ;
Défilé = hauteur défilée, en écrans.

| Tâche | Clics O / P | Choix O / P | Gestes O / P | Champs O / P | Charg. O / P | A-R O / P | Défilé O / P (écrans) | Issue |
|---|---|---|---|---|---|---|---|---|
| 1. Retrouver une opération par un mot de son libellé et changer sa catégorie | 2 / 2 | 1 / 1 | 4 / 4 | 1 / 1 | 1 / 1 | 3 / 3 | 0,7 / 2,4 | faite |
| 2. Catégoriser dix opérations non catégorisées, ligne à ligne (dix libellés différents) | 11 / 11 | 11 / 11 | 33 / 33 | 0 / 0 | 1 / 1 | 21 / 21 | 3,0 / 8,2 | faite |
| 2b. Catégoriser dix opérations non catégorisées d’un coup (dix lignes cochées, une seule catégorie) | 12 / 12 | 3 / 3 | 18 / 18 | 0 / 0 | 1 / 1 | 3 / 3 | 2,2 / 8,3 | faite |
| 3. Importer un relevé CSV de bout en bout, profil non encore mémorisé | 5 / 5 | 3 / 3 | 11 / 11 | 2 / 2 | 2 / 2 | 6 / 6 | 1,9 / 8,6 | faite |
| 4. Réimporter le mois suivant avec le profil mémorisé | 4 / 4 | 2 / 2 | 8 / 8 | 1 / 1 | 2 / 2 | 6 / 6 | 1,6 / 8,5 | faite |
| 5. Saisir une dépense à la main | 2 / 2 | 1 / 1 | 4 / 4 | 2 / 2 | 1 / 1 | 1 / 1 | 0,8 / 2,5 | faite |
| 6. Filtrer le registre (compte, période, catégorie), puis changer un critère | 1 / 1 | 2 / 2 | 5 / 5 | 4 / 4 | 1 / 1 | 6 / 6 | 2,1 / 5,7 | faite |
| 7. Comparer les dépenses du mois (mois précédent, même mois un an avant, année), trouver la catégorie qui a le plus augmenté, ouvrir ses opérations | 2 / 2 | 3 / 3 | 8 / 8 | 0 / 0 | 2 / 2 | 3 / 3 | 4,7 / 15,7 | faite |
| 8. Savoir ce qu’il reste à vivre ce mois-ci et de quoi il se compose | 3 / 3 | 1 / 1 | 5 / 5 | 0 / 0 | 3 / 3 | 1 / 1 | 3,1 / 11,0 | faite |
| 9. Traiter une alerte (la comprendre, y répondre) | 4 / 4 | 0 / 0 | 4 / 4 | 0 / 0 | 3 / 3 | 1 / 1 | 3,1 / 8,4 | faite |
| 10. Créer une catégorie, la renommer, puis reclasser les opérations d’une catégorie vers une autre | 9 / 9 | 3 / 3 | 15 / 15 | 2 / 2 | 2 / 2 | 8 / 8 | 0,0 / 4,2 | faite |
| 11. Rattacher un remboursement de santé à sa dépense (proposition de l’application) | 2 / 2 | 0 / 0 | 2 / 2 | 0 / 0 | 1 / 1 | 1 / 1 | 7,0 / 18,8 | faite |
| 11b. Rattacher un remboursement de santé depuis la ligne de la dépense (sans proposition) | 3 / 3 | 1 / 1 | 5 / 5 | 0 / 0 | 1 / 1 | 3 / 3 | 0,5 / 2,5 | faite |
| 12. Passer d’un compte à l’autre et lire le solde de chacun | 3 / 3 | 1 / 1 | 5 / 5 | 0 / 0 | 2 / 2 | 2 / 2 | 1,0 / 4,4 | faite |

### 2.2 Étapes

#### Tâche 1 — Retrouver une opération par un mot de son libellé et changer sa catégorie

Résultat (ordinateur) : Faite. Catégorie de « CARTE 15/09 IKEA PARIS NORD » : « Logement › Travaux, entretien et équipement auto » → « Shopping › Cadeaux ». Message : « Opération classée en « Shopping › Cadeaux ». 3 autre(s) opération(s) de même libellé ont suivi. »

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Transactions » | 0 | 0 |
| 2 | saisie | champ « Recherche dans le libellé » : « ikea » | 0 | 974 |
| 3 | clic / toucher | nom de la catégorie dans la ligne (« Logement › Travaux, entretien et équipement auto ») : il ouvre une liste | 623 | 2057 |
| 4 | choix dans une liste | catégorie choisie dans la liste (63 entrées) : « Shopping › Cadeaux » | 623 | 2057 |

- La recherche se lance seule pendant la frappe ; 4 ligne(s) trouvée(s) : 4 opération(s) · page 1 sur 1

#### Tâche 2 — Catégoriser dix opérations non catégorisées, ligne à ligne (dix libellés différents)

Résultat (ordinateur) : Faite. 10 ligne(s) classée(s) à la main. Non catégorisées : 216 → 120 (classer une ligne classe aussi les lignes de même libellé).

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Transactions » | 0 | 0 |
| 2 | choix dans une liste | filtre Catégorie = « Non catégorisées » | 0 | 643 |
| 3 | clic / toucher | ligne 4 de la page, « CB RELAY 331245 FACT 201126 » : « Non catégorisée » | 935 | 2926 |
| 4 | choix dans une liste | catégorie « Loisirs et vacances › Sorties et culture » | 935 | 2926 |
| 5 | clic / toucher | ligne 6 de la page, « CB PAYPAL *VINTED FACT 161126 » : « Non catégorisée » | 935 | 3458 |
| 6 | choix dans une liste | catégorie « Shopping › Habillement » | 1452 | 3458 |
| 7 | clic / toucher | ligne 6 de la page, « CARTE 04/11 CORDONNERIE MINUTE » : « Non catégorisée » | 1452 | 3458 |
| 8 | choix dans une liste | catégorie « Shopping › Habillement » | 1452 | 3458 |
| 9 | clic / toucher | ligne 9 de la page, « CARTE 21/10 ACTION 0412 » : « Non catégorisée » | 1452 | 4218 |
| 10 | choix dans une liste | catégorie « Logement › Travaux, entretien et équipement » | 1452 | 4218 |
| 11 | clic / toucher | ligne 11 de la page, « CB FLYING TIGER 044 FACT 051026 » : « Non catégorisée » | 1452 | 4798 |
| 12 | choix dans une liste | catégorie « Shopping › Cadeaux » | 2105 | 4798 |
| 13 | clic / toucher | ligne 14 de la page, « AVOIR CARTE 22/09 LEROY MERLIN 088 » : « Non catégorisée » | 2105 | 5559 |
| 14 | choix dans une liste | catégorie « Logement › Travaux, entretien et équipement » | 2105 | 5559 |
| 15 | clic / toucher | ligne 14 de la page, « CB AMAZON PAYMENTS FACT 170926 » : « Non catégorisée » | 2105 | 5559 |
| 16 | choix dans une liste | catégorie « Shopping › High-tech et équipement » | 2105 | 5559 |
| 17 | clic / toucher | ligne 16 de la page, « CARTE 04/09 FLEURS ET NATURE » : « Non catégorisée » | 2105 | 6090 |
| 18 | choix dans une liste | catégorie « Logement › Jardinage » | 2686 | 6090 |
| 19 | clic / toucher | ligne 19 de la page, « CARTE 28/08 ZETTLE *FERME DES TROIS CHENES » : « Non catégorisée » | 2686 | 6875 |
| 20 | choix dans une liste | catégorie « Alimentation › Courses » | 2686 | 6875 |
| 21 | clic / toucher | ligne 19 de la page, « CB MERCERIE DES ARTS FACT 250826 » : « Non catégorisée » | 2686 | 6875 |
| 22 | choix dans une liste | catégorie « Loisirs et vacances › Sorties et culture » | 2686 | 6875 |

- Liste de départ : 216 opération(s) · page 1 sur 5 Page suivante
- Compte des non catégorisées après chaque classement : 192, 185, 178, 171, 162, 161, 145, 140, 133, 120

#### Tâche 2b — Catégoriser dix opérations non catégorisées d’un coup (dix lignes cochées, une seule catégorie)

Résultat (ordinateur) : Faite. 10 ligne(s) cochée(s). Non catégorisées (dépenses) : 95 → 75. Message : « 10 opération(s) classée(s) en « Divers › Autres dépenses ». 56 autre(s) de même libellé ont suivi. »

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Transactions » | 0 | 0 |
| 2 | choix dans une liste | filtre Catégorie = « Non catégorisées » | 0 | 643 |
| 3 | choix dans une liste | filtre Type = « Dépenses » (une seule catégorie de dépenses pour le lot) | 0 | 643 |
| 4 | clic / toucher | case de la ligne 1 | 598 | 1954 |
| 5 | clic / toucher | case de la ligne 2 | 598 | 1954 |
| 6 | clic / toucher | case de la ligne 3 | 598 | 2533 |
| 7 | clic / toucher | case de la ligne 4 | 598 | 2533 |
| 8 | clic / toucher | case de la ligne 5 | 598 | 3112 |
| 9 | clic / toucher | case de la ligne 6 | 1131 | 3112 |
| 10 | clic / toucher | case de la ligne 7 | 1131 | 3643 |
| 11 | clic / toucher | case de la ligne 8 | 1131 | 3643 |
| 12 | clic / toucher | case de la ligne 9 | 1131 | 4223 |
| 13 | clic / toucher | case de la ligne 10 | 1131 | 4223 |
| 14 | choix dans une liste | liste « Catégorie des opérations cochées » = « Divers › Autres dépenses » | 1971 | 7034 |
| 15 | clic / toucher | « Appliquer aux cochées » | 1971 | 7034 |

- Le message de résultat est écrit en haut de la page ; au moment où il paraît, il est hors de la fenêtre (au-dessus).

#### Tâche 3 — Importer un relevé CSV de bout en bout, profil non encore mémorisé

Résultat (ordinateur) : Faite. Étape 2 sur 4 — Lecture du fichier → rapport. Résultat : 39 transaction(s) créée(s), 1 déjà présente(s) dans le registre, 0 écartée(s). Import confirmé.

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Imports » | 0 | 0 |
| 2 | choix dans une liste | liste « Compte » = « Compte courant Alice » | 0 | 0 |
| 3 | fichier choisi | fichier choisi : releve-alice-2026-11.csv | 0 | 0 |
| 4 | clic / toucher | « Continuer » | 0 | 420 |
| 5 | choix dans une liste | liste #debit-sign : « Choisir… » → « Positifs » | 724 | 2751 |
| 6 | choix dans une liste | liste #thousands-separator : « Aucun (1234) » → « Espace » | 724 | 2751 |
| 7 | clic / toucher | case « Enregistrer ces réglages comme profil » | 724 | 2751 |
| 8 | saisie | nom du profil : « Banque Exemple — export détaillé » | 724 | 2751 |
| 9 | clic / toucher | « Prévisualiser » | 852 | 2899 |
| 10 | lecture | tableau de synthèse de la prévisualisation — « Lignes du fichier 40 Période couverte du 01/11/2026 au 29/11/2026 Nouvelles transactions 39 Total des entrées du fichier 2 964,25 € Doublons certains (identifiant d'opération) 0 Total | 1701 | 4677 |
| 11 | clic / toucher | « Confirmer l’import » | 1701 | 5739 |
| 12 | lecture | rapport — « Étape 4 sur 4 — Rapport » | 1701 | 7296 |

- Après « Continuer » : Étape 2 sur 4 — Lecture du fichier
- Réglages proposés à l’arrivée : profile = « Aucun (réglages ci-dessous) » ; delimiter = « Point-virgule » ; encoding = « UTF-8 » ; has-header = « Noms des colonnes » ; date-column = « Date opération » ; date-format = « JJ/MM/AAAA » ; label-column = « Libellé » ; amounts = « Deux colonnes : débit et crédit » ; debit-column = « Débit » ; credit-column = « Crédit » ; debit-sign = « Choisir… » ; decimal-separator = « Virgule (12,50) » ; thousands-separator = « Aucun (1234) »
- Prévisualisation : En confirmant : 39 transaction(s) à créer, 1 déjà présente(s) dans le registre, 0 écartée(s).

#### Tâche 4 — Réimporter le mois suivant avec le profil mémorisé

Résultat (ordinateur) : Faite. Étape 2 sur 4 — Lecture du fichier → rapport. Résultat : 6 transaction(s) créée(s), 3 déjà présente(s) dans le registre, 0 écartée(s). Import confirmé.

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Imports » | 0 | 0 |
| 2 | choix dans une liste | liste « Compte » = « Compte courant Alice » | 0 | 0 |
| 3 | fichier choisi | fichier choisi : releve-alice-2026-12.csv | 0 | 0 |
| 4 | clic / toucher | « Continuer » | 0 | 420 |
| 5 | choix dans une liste | liste « Profil enregistré » = « Banque Exemple — export détaillé » | 0 | 420 |
| 6 | clic / toucher | « Prévisualiser » | 724 | 2853 |
| 7 | lecture | tableau de synthèse de la prévisualisation — « Lignes du fichier 9 Période couverte du 28/11/2026 au 04/12/2026 Nouvelles transactions 6 Total des entrées du fichier 0,00 € Doublons certains (identifiant d'opération) 0 Total des s | 1445 | 4585 |
| 8 | clic / toucher | « Confirmer l’import » | 1445 | 5647 |
| 9 | lecture | rapport — « Étape 4 sur 4 — Rapport » | 1445 | 7204 |

- Après « Continuer » : Étape 2 sur 4 — Lecture du fichier
- Réglages proposés à l’arrivée : profile = « Aucun (réglages ci-dessous) » ; delimiter = « Point-virgule » ; encoding = « UTF-8 » ; has-header = « Noms des colonnes » ; date-column = « Date opération » ; date-format = « JJ/MM/AAAA » ; label-column = « Libellé » ; amounts = « Deux colonnes : débit et crédit » ; debit-column = « Débit » ; credit-column = « Crédit » ; debit-sign = « Choisir… » ; decimal-separator = « Virgule (12,50) » ; thousands-separator = « Aucun (1234) »
- Le profil mémorisé n’est pas appliqué d’office (liste sur « Aucun (réglages ci-dessous) ») : il faut le choisir.
- Prévisualisation : En confirmant : 6 transaction(s) à créer, 3 déjà présente(s) dans le registre, 0 écartée(s).

#### Tâche 5 — Saisir une dépense à la main

Résultat (ordinateur) : Faite. Message : « Dépense enregistrée sur « Compte joint ». ». Première ligne du registre : « 06/12/2026 Fleuriste du marché Compte joint Non catégorisée Dépense · répartie : Alice Martin -9,30 €, Bob Martin -9,30 € (clé du 01/01/2026) -18,60 € Modifier  »

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Transactions » | 0 | 0 |
| 2 | choix dans une liste | liste « Compte » = « Compte joint » | 0 | 0 |
| 3 | saisie | champ « Montant » : 18,60 | 0 | 0 |
| 4 | saisie | champ « Libellé » | 0 | 0 |
| 5 | clic / toucher | « Ajouter » | 0 | 424 |
| 6 | lecture | la ligne créée, en tête du registre — « 06/12/2026 Fleuriste du marché Compte joint Non catégorisée Dépense · répartie : Alice Martin -9,30 €, Bob Martin -9,30 € (clé du 01/01/2026) -18,60 € Modifier Charge fixe Suivre Exceptionne | 720 | 2082 |

- Valeurs à l’arrivée : type « Dépense », date 2026-12-06, compte « Choisir… ». Le formulaire n’a pas de champ Catégorie.

#### Tâche 6 — Filtrer le registre (compte, période, catégorie), puis changer un critère

Résultat (ordinateur) : Faite. Novembre : 16 opération(s) · page 1 sur 1 ; octobre : 16 opération(s) · page 1 sur 1. Chaque critère relance la liste sans bouton de validation.

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Transactions » | 0 | 0 |
| 2 | choix dans une liste | filtre Compte = « Compte joint » | 0 | 563 |
| 3 | saisie | filtre « Du » : 01/11/2026 | 0 | 563 |
| 4 | saisie | filtre « Au » : 30/11/2026 | 0 | 563 |
| 5 | choix dans une liste | filtre Catégorie = « Alimentation › Courses » | 0 | 563 |
| 6 | lecture | première ligne du résultat — « 30/11/2026 CARTE 28/11 CARREFOUR MARKET 4521 Compte joint Alimentation › Courses auto Dépense · répartie : Alice Martin -49,06 €, Bob Martin -49,06 € (clé du 01/01/2026) -98,12 € Modifier Charge fixe | 635 | 2082 |
| 7 | saisie | changer la période — « Du » : 01/10/2026 | 1270 | 3439 |
| 8 | saisie | changer la période — « Au » : 31/10/2026 | 1270 | 3439 |
| 9 | lecture | première ligne du résultat — « 31/10/2026 CARTE 29/10 LIDL 0937 Compte joint Alimentation › Courses auto Dépense · répartie : Alice Martin -23,72 €, Bob Martin -23,72 € (clé du 01/01/2026) -47,44 € Modifier Charge fixe Suivre Exce | 1905 | 4796 |

- Le nombre d’opérations trouvées n’est écrit qu’en bas de la liste (à 2902 px du haut de la page, soit 3.2 écran(s)) ; aucun total des montants n’est affiché.
- Poser les trois critères : 1 clic(s), 2 choix, 2 champ(s). Changer la période : 2 champs (aucun raccourci « mois précédent ») ; changer le compte ou la catégorie : 1 choix.
- Adresse de la page après filtrage : /transactions?compte=c4e27a0e-3d50-4708-97c7-cd763553052d&du=2026-10-01&au=2026-10-31&categorie=3a2b08f3-58e8-4e16-b07e-3677c5f7b1d5
- (téléphone) Le nombre d’opérations trouvées n’est écrit qu’en bas de la liste (à 7316 px du haut de la page, soit 8.7 écran(s)) ; aucun total des montants n’est affiché.

#### Tâche 7 — Comparer les dépenses du mois (mois précédent, même mois un an avant, année), trouver la catégorie qui a le plus augmenté, ouvrir ses opérations

Résultat (ordinateur) : Faite. Catégorie en plus forte hausse sur l’année : Transports (+1305.9 €). Registre ouvert : 78 opération(s) · page 1 sur 2 Page suivante ; adresse /transactions?du=2026-01-01&au=2026-12-05&type=expense&categorie=25ecf0e6-1582-4815-81a1-7a30e795cbc5

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Analyses » | 0 | 0 |
| 2 | lecture | mois en cours / mois précédent, périodes entières (état par défaut) — totaux — « Novembre 2026 Décembre 2026 (incomplète) Écart Variation Revenus encaissés 6 490,00 € 0,00 € -6 490,00 € -100,0 % Dépenses effectuées 6 029,92 € 2 38 | 344 | 1155 |
| 3 | choix dans une liste | liste « Période en cours » = « comparer à date égale » (sans quoi cinq jours de décembre sont comparés à novembre entier) | 688 | 2149 |
| 4 | lecture | mois en cours / mois précédent, à date égale — totaux — « Du 01/11/2026 au 05/11/2026 Du 01/12/2026 au 05/12/2026 Écart Variation Revenus encaissés 3 700,00 € 0,00 € -3 700,00 € -100,0 % Dépenses effectuées 3 632,08 € 2 380,89 € - | 1053 | 3189 |
| 5 | choix dans une liste | liste « Comparé à » = « Le même mois, un an avant » | 1418 | 4229 |
| 6 | lecture | mois en cours / même mois un an avant, à date égale — totaux — « Du 01/12/2025 au 05/12/2025 Du 01/12/2026 au 05/12/2026 Écart Variation Revenus encaissés 0,00 € 0,00 € 0,00 € — Dépenses effectuées 1 508,16 € 2 380,89 € 872,73 € + | 1783 | 5269 |
| 7 | choix dans une liste | liste « Comparer » = « deux années » | 2148 | 6389 |
| 8 | lecture | année en cours / année précédente — totaux — « Du 01/01/2025 au 05/12/2025 Du 01/01/2026 au 05/12/2026 Écart Variation Revenus encaissés 30 298,90 € 45 880,69 € 15 581,79 € +51,4 % Dépenses effectuées 51 538,23 € 57 288,16 € 5 749 | 2513 | 7509 |
| 9 | lecture | la catégorie qui a le plus augmenté (trouvée en lisant la colonne « Écart » de 13 catégories) — « Transports 7 068,04 € 8 373,94 € 1 305,90 € +18,5 % » | 3595 | 11130 |
| 10 | clic / toucher | montant de la seconde période de « Transports » : lien vers les opérations | 3595 | 11130 |
| 11 | lecture | première des opérations qui expliquent le montant — « 02/12/2026 Station Service E Leclerc Compte joint Transports › Carburant auto Dépense · répartie : Alice Martin -31,56 €, Bob Martin -31,56 € (clé du 01/01/2026) -63,12 € Modif | 4230 | 13212 |

- mois en cours / mois précédent, périodes entières (état par défaut) : « Décembre 2026 comparé à novembre 2026 » ; Dépenses effectuées 6 029,92 € 2 380,89 € -3 649,03 € -60,5 % ; plus forte hausse : Shopping (écart 58.85 €) ; 12 catégories de premier niveau, 36 lignes à parcourir (le tableau ne se trie pas).
- mois en cours / mois précédent, à date égale : « Du 01/12/2026 au 05/12/2026 comparé à la période du 01/11/2026 au 05/11/2026 » ; Dépenses effectuées 3 632,08 € 2 380,89 € -1 251,19 € -34,4 % ; plus forte hausse : Alimentation (écart 149.89 €) ; 8 catégories de premier niveau, 21 lignes à parcourir (le tableau ne se trie pas).
- mois en cours / même mois un an avant, à date égale : « Du 01/12/2026 au 05/12/2026 comparé à la période du 01/12/2025 au 05/12/2025 » ; Dépenses effectuées 1 508,16 € 2 380,89 € 872,73 € +57,9 % ; plus forte hausse : Non catégorisé (écart 1900 €) ; 9 catégories de premier niveau, 22 lignes à parcourir (le tableau ne se trie pas).
- année en cours / année précédente : « Du 01/01/2026 au 05/12/2026 comparé à la période du 01/01/2025 au 05/12/2025 » ; Dépenses effectuées 51 538,23 € 57 288,16 € 5 749,93 € +11,2 % ; plus forte hausse : Non catégorisé (écart 7979.53 €) ; 13 catégories de premier niveau, 47 lignes à parcourir (le tableau ne se trie pas).
- En passant à l’année : « à date égale » est conservé ; « Comparé à » vaut «  ».
- Le plus fort écart du tableau est celui de « Non catégorisé » (+7979.53 €), qui n’est pas une catégorie : la première vraie catégorie est « Transports » (+1305.9 €). C’est elle qui est ouverte.
- Ordre des lignes du tableau « Dépenses par catégorie » : Logement, Alimentation, Non catégorisé, Transports, Loisirs et vacances… (pas de tri par écart).
- Registre ouvert sur 78 opération(s) · page 1 sur 2 Page suivante ; les lignes sont triées par date, sans total ni tri par montant appliqué d’office.

#### Tâche 8 — Savoir ce qu’il reste à vivre ce mois-ci et de quoi il se compose

Résultat (ordinateur) : Faite. Reste à vivre de décembre (mois en cours, au 6) : -11,50 € ; revenus encaissés du mois : 0,00 € ; composition ouverte : 1 opération(s) · page 1 sur 1. Novembre : 4 529,17 € — Revenus encaissés − 12 charge(s) fixe(s) payée(s) (1 960,83 €). Seules les charges confirmées ou marquées comptent : s'i ; composition ouverte : 12 opération(s) · page 1 sur 1

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | lecture | valeur du reste à vivre — « -11,50 € » | 512 | 2034 |
| 2 | lecture | explication sous la valeur — « Revenus encaissés − 1 charge(s) fixe(s) payée(s) (11,50 €). Seules les charges confirmées ou marquées comptent : s'il en manque, ce reste est surestimé. » | 512 | 2034 |
| 3 | clic / toucher | lien « 1 charge(s) fixe(s) payée(s) » : la liste des charges comptées | 512 | 2034 |
| 4 | lecture | les charges fixes payées sur la période — « 02/12/2026 COTISATION CARTE VISA PREMIER Compte courant Alice Banque et assurances › Frais bancaires auto Dépense · charge fixe -11,50 € Modifier N'est plus une charge fixe Suivre Except | 1147 | 4104 |
| 5 | retour arrière du navigateur | revenir au tableau de bord | 1147 | 4104 |
| 6 | choix dans une liste | liste « Période » = « Mois précédent » (le mois en cours n’a que cinq jours de données) | 1659 | 5716 |
| 7 | lecture | valeur du reste à vivre de novembre — « 4 529,17 € » | 1659 | 7169 |
| 8 | lecture | explication sous la valeur — « Revenus encaissés − 12 charge(s) fixe(s) payée(s) (1 960,83 €). Seules les charges confirmées ou marquées comptent : s'il en manque, ce reste est surestimé. » | 2149 | 7169 |
| 9 | clic / toucher | lien « N charge(s) fixe(s) payée(s) » | 2149 | 7169 |
| 10 | lecture | les charges fixes payées en novembre — « 16/11/2026 PRLV SEPA VEOLIA EAU Compte joint Logement › Eau auto Dépense · charge fixe · répartie : Alice Martin -53,65 €, Bob Martin -53,65 € (clé du 01/01/2026) -107,30 € Modifier N'est p | 2808 | 9263 |

- Rang de la tuile parmi les 15 tuiles du tableau de bord : 8e. Elle est à 905 px du haut de la page.
- Le registre liste les charges sans total : la somme n’est donnée que dans la tuile.
- Reste à vivre de décembre (mois en cours, au 6) : -11,50 € ; revenus encaissés du mois : 0,00 € ; composition ouverte : 1 opération(s) · page 1 sur 1
- Jusqu’ici (mois en cours) : 1 clic(s), 1 chargement(s), 1.27 écran(s) défilés.
- (téléphone) Rang de la tuile parmi les 15 tuiles du tableau de bord : 8e. Elle est à 2399 px du haut de la page.
- (téléphone) Jusqu’ici (mois en cours) : 1 clic(s), 1 chargement(s), 4.86 écran(s) défilés.

#### Tâche 9 — Traiter une alerte (la comprendre, y répondre)

Résultat (ordinateur) : Faite. Alerte : « 19/10/2026 Hausse de tarif potentielle Compte courant Alice « Spotify » : 12,99 € le 19/10/2026 au lieu de 11,99 €, soit 1,00 € de plus (+8,3 %) ; en équivalent, 1,00 € de plus par mois et 12,00 € par ». Après réponse — message : « Alerte confirmée. » ; menu : « Alertes (18) »

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Alertes » | 0 | 0 |
| 2 | lecture | la première alerte « Hausse de tarif potentielle » — « 19/10/2026 Hausse de tarif potentielle Compte courant Alice « Spotify » : 12,99 € le 19/10/2026 au lieu de 11,99 €, soit 1,00 € de plus (+8,3 %) ; en équivalent, 1,00 € de plu | 2126 | 4736 |
| 3 | clic / toucher | lien « Voir les opérations concernées » | 2126 | 4736 |
| 4 | lecture | les opérations de ce libellé — « 1 opération(s) · page 1 sur 1 » | 2826 | 7070 |
| 5 | retour arrière du navigateur | revenir aux alertes (aucun lien de retour dans le registre) | 2826 | 7070 |
| 6 | clic / toucher | « C’est une hausse » | 2826 | 7070 |

- Menu : « Alertes (18) ». Alertes à traiter par nature : {"Abonnement potentiel":6,"Hausse inhabituelle d’une catégorie":5,"Dépense inhabituelle":3,"Hausse de tarif potentielle":2,"Nouvelle récurrence détectée":2}

#### Tâche 10 — Créer une catégorie, la renommer, puis reclasser les opérations d’une catégorie vers une autre

Résultat (ordinateur) : Faite. Catégorie créée puis renommée ; 103 opération(s) · page 1 sur 3 Page suivante reclassée(s) en 2 passe(s) de 50 lignes au plus.

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Catégories » | 0 | 0 |
| 2 | saisie | champ « Nom » : Boulangerie | 0 | 0 |
| 3 | choix dans une liste | liste « Sous-catégorie de » = « Alimentation » | 0 | 0 |
| 4 | clic / toucher | « Créer » | 0 | 469 |
| 5 | clic / toucher | « Renommer » dans la ligne de la catégorie (à retrouver dans la liste) | 0 | 1075 |
| 6 | saisie | champ « Nouveau nom » | 0 | 1075 |
| 7 | clic / toucher | « Renommer » (valider) | 0 | 1075 |
| 8 | clic / toucher | menu « Transactions » | 0 | 2235 |
| 9 | choix dans une liste | filtre Catégorie = « Alimentation › Pauses café » (catégorie de départ) | 0 | 2878 |
| 10 | clic / toucher | « Tout cocher / décocher sur cette page » (passe 1) | 0 | 3566 |
| 11 | choix dans une liste | catégorie du lot = « Alimentation › Restaurants et cafés » | 0 | 3566 |
| 12 | clic / toucher | « Appliquer aux cochées » (Catégorie des opérations cochées (50)) | 0 | 3566 |
| 13 | clic / toucher | « Tout cocher / décocher sur cette page » (passe 2) | 0 | 3566 |
| 14 | clic / toucher | « Appliquer aux cochées » (Catégorie des opérations cochées (1)) | 0 | 3566 |

- Création — message : « Catégorie commune « Boulangerie » créée. »
- Renommage — message : « Catégorie renommée : les opérations qui la portent la suivent. »
- Reclassement : l’écran Catégories n’a ni fusion ni reclassement ; il passe par le registre (filtre sur la catégorie de départ, cases, catégorie du lot).
- Opérations à reclasser : 103 opération(s) · page 1 sur 3 Page suivante
- Passes de reclassement : Catégorie des opérations cochées (50) → 103 opération(s) · page 1 sur 3 Page suivante ; « 50 opération(s) classée(s) en « Alimentation › Restaurants et cafés ». 52 autre(s) de même libellé ont suivi. » | Catégorie des opérations cochées (1) → liste vide ; « 1 opération(s) classée(s) en « Alimentation › Restaurants et cafés ». 52 autre(s) de même libellé ont suivi. »
- Décompte par partie — créer : 2 clic(s), 1 choix, 1 champ(s) ; renommer : 2 clic(s), 1 champ(s) ; reclasser : 5 clic(s), 2 choix.

#### Tâche 11 — Rattacher un remboursement de santé à sa dépense (proposition de l’application)

Résultat (ordinateur) : Faite. Proposition : « 16/11/2026 VIR SEPA CPAM PARIS Voir l'opération Compte courant Alice Non précisé — sans doute : Assurance maladie Assurance maladie Mutuelle Autre organisme 21,00 € 21,00 € « CB DR MARTINEAU GENERALISTE FACT 250726 » du  ». Message : « 21,00 € de « VIR SEPA CPAM PARIS » imputés à « CB DR MARTINEAU GENERALISTE FACT 250726 ». Aucune opération n’est créée, et chacune garde son montant et sa date. Ce rapprochement vaut choix de catégorie fait à la main, gardé dans l’historique des opérations concernées. »

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Santé » | 0 | 0 |
| 2 | lecture | le remboursement et la dépense proposée — « 16/11/2026 VIR SEPA CPAM PARIS Voir l'opération Compte courant Alice Non précisé — sans doute : Assurance maladie Assurance maladie Mutuelle Autre organisme 21,00 € 21,00 € « CB DR MARTI | 6345 | 15885 |
| 3 | clic / toucher | bouton « Rattacher … » de la proposition | 6345 | 15885 |

- « Remboursements à rattacher » : 7 ligne(s), dont 5 avec une proposition. La section est à 6092 px du haut d’une page de 8586 px.
- (téléphone) « Remboursements à rattacher » : 7 ligne(s), dont 5 avec une proposition. La section est à 15263 px du haut d’une page de 18129 px.

#### Tâche 11b — Rattacher un remboursement de santé depuis la ligne de la dépense (sans proposition)

Résultat (ordinateur) : Faite. Dépense : « 03/12/2026 Dr Lefebvre Pediatre Santé › Médecins et soins Compte joint 30,00 € 0,00 € — 30,00 € non remboursée Remboursements Terminer le suivi Voir l'opération ». Message : « 30,00 € de « VIR SEPA MUTUELLE HARMONIE EXEMPLE REMB SOINS » imputés à « Dr Lefebvre Pediatre ». Aucune opération n’est créée, et chacune garde son montant et sa date. Ce rapprochement vaut choix de catégorie fait à la main, gardé dans l’historique des opérations concernées. »

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Santé » | 0 | 0 |
| 2 | lecture | la première dépense « non remboursée » — « 03/12/2026 Dr Lefebvre Pediatre Santé › Médecins et soins Compte joint 30,00 € 0,00 € — 30,00 € non remboursée Remboursements Terminer le suivi Voir l'opération » | 480 | 1665 |
| 3 | clic / toucher | « Remboursements » dans la ligne de la dépense | 480 | 1665 |
| 4 | choix dans une liste | liste « Rattacher un remboursement » : 21/11/2026 — VIR SEPA MUTUELLE HARMONIE EXEMPLE REMB SOINS (Compte courant Alice | 480 | 2070 |
| 5 | clic / toucher | « Rattacher » | 480 | 2070 |

- Liste « Rattacher un remboursement » : 6 somme(s) proposée(s). 21/11/2026 — VIR SEPA MUTUELLE HARMONIE EXEMPLE REMB SOINS (Compte courant Alice) — au plus 30,00 € | 16/11/2026 — VIR SEPA CPAM PARIS (Compte courant Alice) — au plus 30,00 € | 15/11/2026 — VIR SEPA MUTUELLE HARMONIE EXEMPLE REMB SOINS (Compte courant Alice) — au plus 9,00 €
- Montant imputé proposé après le choix : « 30,00 »

#### Tâche 12 — Passer d’un compte à l’autre et lire le solde de chacun

Résultat (ordinateur) : Faite. Soldes lus sur un seul écran : Compte courant Alice : 3 698,61 € ; Compte joint : -219,67 € ; Épargne commune : 13 800,00 € ; Livret A Alice : 8 800,00 € ; archivé — Ancien compte chèques Compte courant Privé 0,00 € Remettre en service.

| Nº | Geste | Quoi | Défilé cumulé O (px) | Défilé cumulé P (px) |
|---|---|---|---|---|
| 1 | clic / toucher | menu « Comptes » | 0 | 0 |
| 2 | lecture | solde de « Compte courant Alice » — « 3 698,61 € » | 0 | 0 |
| 3 | lecture | solde de « Compte joint » — « -219,67 € » | 0 | 0 |
| 4 | lecture | solde de « Épargne commune » — « 13 800,00 € » | 0 | 477 |
| 5 | lecture | solde de « Livret A Alice » — « 8 800,00 € » | 0 | 477 |
| 6 | clic / toucher | case « Afficher les N compte(s) archivé(s) » (sous le formulaire « Nouveau compte ») | 430 | 1401 |
| 7 | lecture | compte archivé et son solde — « Ancien compte chèques Compte courant Privé 0,00 € Remettre en service » | 430 | 1572 |
| 8 | clic / toucher | nom du premier compte : ses opérations | 860 | 3120 |
| 9 | choix dans une liste | filtre Compte = « Compte joint » (passer à un autre compte) | 860 | 3683 |

- Lire les 4 soldes sur l’écran Comptes : 2 clic(s), 1 chargement(s), 430 px défilés.
- Dans le registre filtré sur un compte, le mot « solde » n’apparaît pas : le solde d’un compte ne se lit que sur l’écran Comptes (ou le tableau de bord, pour les comptes disponibles).
- (téléphone) Lire les 4 soldes sur l’écran Comptes : 2 clic(s), 1 chargement(s), 1572 px défilés.

## 3. Accessibilité : contrôle automatique, contrastes, clavier

### 3.1 axe-core

axe-core 4.14.1, toutes règles par défaut, sur les 75 captures d’écran par défaut (25 écrans × 3 formats), page telle que chargée.
Captures sans aucune violation : 67 sur 75.

| Règle | Gravité (axe) | Référence | Éléments | Où | Exemple |
|---|---|---|---|---|---|
| `empty-table-header` — Table header text should not be empty | minor | best-practice | 10 | desktop/05-imports ×2; desktop/07-virements ×1; desktop/09-analyses ×1; desktop/13-patrimoine ×1; tablet/05-imports ×2; tablet/07-virements ×1; tablet/09-analyses ×1; tablet/13-patrimoine ×1 | `<th></th>` (table:nth-child(4) > thead > tr > th:nth-child(5)) |
| `scrollable-region-focusable` — Scrollable region must have keyboard access | serious | wcag2a, wcag211, wcag213 | 2 | tablet/13-patrimoine ×2 | `<div class="scroll">` (.scroll:nth-child(5)) |

Vérifications qu’axe n’a pas pu trancher (« incomplete ») :

| Règle | Éléments | Où | Raison donnée |
|---|---|---|---|
| `color-contrast` — Elements must meet minimum color contrast ratio thresholds | 224 | desktop/09-analyses ×34; desktop/13-patrimoine ×39; tablet/09-analyses ×34; tablet/13-patrimoine ×39; phone/09-analyses ×34; phone/12-credits ×5; phone/13-patrimoine ×39 | Fix any of the following: Element's background color could not be determined because element contains an image node |
| `th-has-data-cells` — Table headers in a data table must refer to data cells | 3 | desktop/14-foyer ×1; tablet/14-foyer ×1; phone/14-foyer ×1 | Fix all of the following: Table data cells are missing or empty |

### 3.2 Contrastes calculés à la main

axe ne signale aucune violation de contraste sur le texte HTML et ne sait pas trancher pour le texte des graphiques SVG. Rapports calculés (formule WCAG 2) sur les
couleurs de la feuille de style, seule source de couleur de l’application :

| Paire | Texte ou trait | Fond | Rapport |
|---|---|---|---|
| texte courant (--ink) sur fond de page | `#1c2530` | `#f5f7f9` | 14,41 : 1 |
| texte courant sur carte | `#1c2530` | `#fff` | 15,48 : 1 |
| texte secondaire (--muted : aides, en-têtes de tableau, sous-lignes) sur carte | `#5d6b7a` | `#fff` | 5,46 : 1 |
| texte secondaire sur fond de page | `#5d6b7a` | `#f5f7f9` | 5,08 : 1 |
| texte secondaire sur bandeau d’information (.notice) | `#5d6b7a` | `#e8f1fb` | 4,78 : 1 |
| texte courant sur bandeau d’information | `#1c2530` | `#e8f1fb` | 13,57 : 1 |
| liens (--accent) sur carte | `#1f5fa8` | `#fff` | 6,44 : 1 |
| liens sur fond de page | `#1f5fa8` | `#f5f7f9` | 6,00 : 1 |
| liens sur bandeau d’information | `#1f5fa8` | `#e8f1fb` | 5,65 : 1 |
| bouton principal : blanc sur --accent | `#fff` | `#1f5fa8` | 6,44 : 1 |
| bouton secondaire : --ink sur #e7edf3 | `#1c2530` | `#e7edf3` | 13,12 : 1 |
| erreurs et liens de suppression (--danger) sur carte | `#b3261e` | `#fff` | 6,54 : 1 |
| erreurs sur fond de page | `#b3261e` | `#f5f7f9` | 6,09 : 1 |
| bouton danger : blanc sur --danger | `#fff` | `#b3261e` | 6,54 : 1 |
| texte des graphiques (11 px, --muted) sur carte | `#5d6b7a` | `#fff` | 5,46 : 1 |
| barres des graphiques (--series) sur carte — élément graphique, seuil 3:1 | `#257de0` | `#fff` | 4,13 : 1 |
| barres claires (--series-soft) sur carte — élément graphique, seuil 3:1 | `#84b9f3` | `#fff` | 2,06 : 1 |
| bordure des champs (--line) sur carte — contour de champ, seuil 3:1 | `#d9e0e7` | `#fff` | 1,33 : 1 |
| bordure des champs sur fond de page | `#d9e0e7` | `#f5f7f9` | 1,24 : 1 |
| grille des graphiques (--grid) sur carte | `#e7e7e7` | `#fff` | 1,24 : 1 |
| axe des graphiques (--axis) sur carte | `#c2c2c2` | `#fff` | 1,78 : 1 |

### 3.3 Clavier : quarante appuis sur Tab (ordinateur)

| Écran | 1er arrêt dans le contenu | Arrêts dans l’en-tête | Retours en arrière | Arrêts répétés sur le même champ | Arrêts sans anneau de focus calculé | Arrêts hors fenêtre | Style du focus |
|---|---|---|---|---|---|---|---|
| accueil | 18e | 17 | 4 | 0 | 0 | 0 | auto 1px rgb(16, 16, 16) |
| transactions | 18e | 17 | 2 | 9 | 3 | 0 | auto 1px rgb(16, 16, 16) ; none 3px rgb(0, 0, 0) |
| imports | 18e | 17 | 3 | 0 | 0 | 0 | auto 1px rgb(16, 16, 16) |

- **accueil** — ordre : 1. SimpleBudget → 2. Tableau de bord → 3. Comptes → 4. Transactions → 5. Imports → 6. Virements → 7. Catégories → 8. Analyses → 9. Charges et abonnements → 10. Santé → 11. Crédits → 12. Patrimoine → 13. Foyer → 14. Exports → 15. Alertes (18) → 16. Sécurité → 17. Se déconnecter → 18. Voir tout le journal → 19. Période (select) → 20. Compte courant Alice (input) → 21. Compte joint (joint) (input) → 22. Épargne commune (joint) (input) → 23. Livret A Alice (input) → 24. Voir les opérations → 25. Voir les opérations → 26. Voir → 27. Voir → 28. Voir → 29. 1 charge(s) fixe(s) payée( → 30. 8 dépense(s) récurrente(s) → 31. Abonnements suivis → 32. Voir les alertes → 33. Santé et remboursements → 34. Crédits → 35. Patrimoine → 36. Foyer → 37. Non catégorisé → 38. Alimentation → 39. Transports → 40. Santé
- **transactions** — ordre : 1. SimpleBudget → 2. Tableau de bord → 3. Comptes → 4. Transactions → 5. Imports → 6. Virements → 7. Catégories → 8. Analyses → 9. Charges et abonnements → 10. Santé → 11. Crédits → 12. Patrimoine → 13. Foyer → 14. Exports → 15. Alertes (18) → 16. Sécurité → 17. Se déconnecter → 18. Type (select) → 19. Date (input) → 20. Date (input) → 21. Date (input) → 22. Date (input) → 23. Compte (select) → 24. Montant (input) → 25. Libellé (input) → 26. Ajouter → 27. Compte (select) → 28. Type (select) → 29. Catégorie (select) → 30. Du (input) → 31. Du (input) → 32. Du (input) → 33. Du (input) → 34. Au (input) → 35. Au (input) → 36. Au (input) → 37. Au (input) → 38. Montant min. (input) → 39. Montant max. (input) → 40. Recherche dans le libellé (input)
- **imports** — ordre : 1. SimpleBudget → 2. Tableau de bord → 3. Comptes → 4. Transactions → 5. Imports → 6. Virements → 7. Catégories → 8. Analyses → 9. Charges et abonnements → 10. Santé → 11. Crédits → 12. Patrimoine → 13. Foyer → 14. Exports → 15. Alertes (18) → 16. Sécurité → 17. Se déconnecter → 18. Compte (select) → 19. Fichiers du relevé (input) → 20. Continuer → 21. Continuer → 22. Abandonner → 23. Détail → 24. Détail → 25. Détail → 26. Détail → 27. Détail → 28. Détail → 29. Détail → 30. Détail → 31. Détail → 32. Détail → 33. Détail → 34. Détail → 35. Détail → 36. Détail → 37. Détail → 38. Détail → 39. Détail → 40. Détail
